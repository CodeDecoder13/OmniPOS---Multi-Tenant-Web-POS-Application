<?php

namespace App\Services\SociaMart;

use App\Models\SociamartLink;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Psr\Http\Message\RequestInterface;
use Throwable;

/**
 * Client for the private SociaMart API (docs/sociamart-api-client.md). HTTPS only, app login by client_credentials,
 * every request signed, every response checked for the right seller. Logs store, endpoint, status and duration only.
 */
class SociaMartApiClient
{
    public const PREFIX = '/api/pos/v1';

    private const TOKEN_KEY = 'sociamart:api:token';

    /** @var float|null unix time (with fraction) by which every call must be finished; null = no overall budget */
    private ?float $deadline = null;

    private float $budgetTimeout = 3.0;

    private int $budgetRetries = 1;

    /**
     * A copy of this client for a request a person is waiting on (sign-in): short timeout, one retry, and everything
     * together done within $seconds. Calls that find the time used up fail at once like any other API failure.
     */
    public function withBudget(float $seconds = 8.0, float $timeout = 3.0, int $retries = 1): static
    {
        $copy = clone $this;
        $copy->deadline = microtime(true) + $seconds;
        $copy->budgetTimeout = $timeout;
        $copy->budgetRetries = $retries;

        return $copy;
    }

    public function catalog(string $slug, int $page = 1): array
    {
        return $this->request('GET', $slug, "/sellers/{$slug}/catalog", 'seller.catalog', ['page' => $page], requireSlug: true);
    }

    public function sellerPlan(string $slug): array
    {
        return $this->request('GET', $slug, "/sellers/{$slug}/plan", 'seller.plan', requireSlug: true);
    }

    public function sellerStaff(string $slug): array
    {
        return $this->request('GET', $slug, "/sellers/{$slug}/staff", 'seller.staff', requireSlug: true);
    }

    public function orders(string $slug, ?string $cursor, int $limit = 50): array
    {
        return $this->request('GET', $slug, "/sellers/{$slug}/orders", 'orders.list',
            query: array_filter(['after' => $cursor, 'limit' => $limit], fn ($v) => $v !== null && $v !== ''), requireSlug: true);
    }

    public function reportStockResult(string $slug, string $orderNo, array $payload, ?string $idempotencyKey = null): array
    {
        return $this->request('POST', $slug, "/sellers/{$slug}/orders/".rawurlencode($orderNo).'/stock-result', 'orders.stock-result',
            json: $payload, idempotencyKey: $idempotencyKey ?? $orderNo);
    }

    /** @param array{mode: string, items: list<array{variant_id: string, quantity: int}>} $payload */
    public function pushStock(string $slug, array $payload): array
    {
        $body = json_encode($payload);

        return $this->request('PUT', $slug, "/sellers/{$slug}/stock", 'stock.push', json: $payload, idempotencyKey: 'push-'.hash('sha256', $body));
    }

    /**
     * Redeems a shared coupon code once. $redemptionId is the idempotency key: sending it again returns the same answer and never
     * redeems twice. $order is context only (subtotal, currency); no customer data. The code is never logged.
     *
     * @param  array{subtotal: float, currency?: string}  $order
     * @return array{redemption_id: string, type: 'amount'|'percent', value: float, max_amount: float|null, label: string}
     *
     * @throws SociaMartApiException ->reason holds SociaMart's short error code (invalid_code, expired, ...) when it refused the code
     */
    public function redeemCoupon(string $slug, string $code, array $order, string $redemptionId): array
    {
        $data = $this->request('POST', $slug, "/sellers/{$slug}/coupons/redeem", 'coupons.redeem',
            json: ['code' => $code, 'redemption_id' => $redemptionId, 'order' => $order], idempotencyKey: $redemptionId, requireSlug: true);

        $discount = is_array($data['discount'] ?? null) ? $data['discount'] : [];
        $type = $discount['type'] ?? null;
        $value = $discount['value'] ?? null;
        $max = $discount['max_amount'] ?? null;
        $valid = ($data['status'] ?? null) === 'redeemed' && ($data['redemption_id'] ?? null) === $redemptionId
            && in_array($type, ['amount', 'percent'], true)
            && is_numeric($value) && $value > 0 && $value < 1e8 && ($type === 'amount' || $value <= 100)
            && ($max === null || (is_numeric($max) && $max > 0 && $max < 1e8)); // < 1e8: fits the decimal(10,2) columns (also stops INF)
        if (! $valid) {
            throw new SociaMartApiException('SociaMart returned an unusable coupon answer.', 200);
        }

        return [
            'redemption_id' => $redemptionId, 'type' => $type, 'value' => round((float) $value, 2),
            'max_amount' => $max === null ? null : round((float) $max, 2),
            'label' => is_string($data['label'] ?? null) ? mb_substr(trim($data['label']), 0, 100) : '',
        ];
    }

    /** The exact string the signature covers; see docs/sociamart-api-client.md. */
    public static function canonicalString(string $method, string $path, string $query, string $timestamp, string $nonce, string $body): string
    {
        parse_str($query, $params);
        ksort($params);
        $canonicalQuery = implode('&', array_map(fn ($k, $v) => rawurlencode((string) $k).'='.rawurlencode((string) $v), array_keys($params), $params));

        return implode("\n", ['SOCIAMART-HMAC-SHA256', strtoupper($method), $path, $canonicalQuery, $timestamp, $nonce, hash('sha256', $body)]);
    }

    private function request(string $method, string $slug, string $path, string $endpoint, array $query = [], ?array $json = null, ?string $idempotencyKey = null, bool $requireSlug = false): array
    {
        $started = microtime(true);
        $status = null;

        try {
            $this->assertUsable($slug);
            $token = $this->token();
            $response = $this->send($method, self::PREFIX.$path, $query, $json === null ? null : json_encode($json), 'application/json', $token, $idempotencyKey);

            if ($response->status() === 401) { // token expired early or was revoked: one fresh token, one retry
                $response = $this->send($method, self::PREFIX.$path, $query, $json === null ? null : json_encode($json), 'application/json', $this->token($token), $idempotencyKey);
            }

            $status = $response->status();
            if (! $response->successful()) {
                $reason = $response->json('error');
                throw new SociaMartApiException("SociaMart API answered {$status}.", $status, reason: is_string($reason) && preg_match('/^[a-z_]{1,40}$/', $reason) ? $reason : null);
            }

            $data = $response->body() === '' ? [] : $response->json();
            if (! is_array($data)) {
                throw new SociaMartApiException('SociaMart API returned an unreadable answer.', $status);
            }
            $this->assertSameSeller($slug, $data, $requireSlug);

            return $data;
        } catch (SociaMartApiException $e) {
            if ($e->sellerMismatch) {
                Log::warning('SociaMart response dropped: it named another seller.', ['store' => $slug, 'endpoint' => $endpoint]);
            }
            $status ??= $e->status;

            throw $e;
        } catch (Throwable $e) {
            throw new SociaMartApiException('SociaMart API call failed ('.class_basename($e).').');
        } finally {
            Log::info('sociamart.api', ['store' => $slug, 'endpoint' => $endpoint, 'status' => $status, 'duration_ms' => (int) round((microtime(true) - $started) * 1000)]);
        }
    }

    private function assertUsable(string $slug): void
    {
        if (! config('sociamart.api_enabled')) {
            throw new SociaMartApiException('The SociaMart API is switched off.');
        }
        if (! preg_match('/^[a-z0-9][a-z0-9-]*$/', $slug)
            || ! SociamartLink::whereHas('tenant', fn ($q) => $q->where('slug', $slug))->exists()) {
            throw new SociaMartApiException('That store is not linked to SociaMart.');
        }
        foreach (['client_id', 'client_secret', 'signing_secret'] as $key) {
            if (! config("sociamart.{$key}")) {
                throw new SociaMartApiException("SociaMart API setting {$key} is missing.");
            }
        }
    }

    /** @param bool $requireSlug the answer must name this store at the top level (all reads) */
    private function assertSameSeller(string $slug, array $data, bool $requireSlug): void
    {
        $sellerId = (string) SociamartLink::whereHas('tenant', fn ($q) => $q->where('slug', $slug))->value('sociamart_seller_id');
        $mismatch = $requireSlug && ($data['store_slug'] ?? null) !== $slug;

        // Strict at every depth: a slug or seller id that is not exactly ours (an array, a number, null) means another seller.
        $walk = function (array $node) use (&$walk, $slug, $sellerId, &$mismatch) {
            foreach ($node as $key => $value) {
                if (in_array($key, ['store_slug', 'seller_slug'], true) && $value !== $slug) {
                    $mismatch = true;
                } elseif ($key === 'seller_id' && (! is_scalar($value) || (string) $value !== $sellerId)) {
                    $mismatch = true;
                }
                if (is_array($value)) {
                    $walk($value);
                }
            }
        };
        $walk($data);

        if ($mismatch) {
            throw new SociaMartApiException('SociaMart answered for another seller.', null, sellerMismatch: true);
        }
    }

    private function base(): string
    {
        $url = rtrim((string) config('sociamart.api_url'), '/');
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        if ($scheme !== 'https' && ! ($scheme === 'http' && config('sociamart.api_allow_insecure_http'))) {
            throw new SociaMartApiException('The SociaMart API URL must use https.');
        }

        return $url;
    }

    private function send(string $method, string $path, array $query, ?string $body, string $contentType, ?string $token, ?string $idempotencyKey = null): Response
    {
        $timeout = (float) config('sociamart.api_timeout');
        $retries = (int) config('sociamart.api_retries');
        if ($this->deadline !== null) {
            $left = $this->deadline - microtime(true);
            if ($left < 0.5) {
                throw new SociaMartApiException('The SociaMart API call ran out of time.');
            }
            $timeout = min($this->budgetTimeout, $left);
            $retries = $left >= 2 * $timeout + 0.5 ? $this->budgetRetries : 0; // a retry only when it still fits
        }
        $backoff = array_slice(array_pad((array) config('sociamart.api_backoff_ms'), $retries, 1000), 0, $retries);

        /** @var PendingRequest $pending */
        $pending = Http::baseUrl($this->base())
            ->timeout($timeout)
            ->withOptions(['verify' => true, 'allow_redirects' => false])
            ->acceptJson()
            ->withRequestMiddleware(fn (RequestInterface $r) => $this->sign($r)) // runs on every attempt: fresh timestamp and nonce
            ->retry($backoff, 0, fn ($e) => $e instanceof ConnectionException || ($e instanceof RequestException && $e->response->serverError()), throw: false);

        if ($token) {
            $pending = $pending->withToken($token);
        }
        if ($idempotencyKey) {
            $pending = $pending->withHeaders(['Idempotency-Key' => $idempotencyKey]);
        }
        if ($body !== null) {
            $pending = $pending->withBody($body, $contentType);
        }

        return $pending->send($method, $path, $query ? ['query' => $query] : []);
    }

    private function sign(RequestInterface $request): RequestInterface
    {
        $timestamp = (string) time();
        $nonce = bin2hex(random_bytes(16));
        $body = (string) $request->getBody();
        $request->getBody()->rewind();

        $signature = hash_hmac('sha256', self::canonicalString(
            $request->getMethod(), $request->getUri()->getPath(), $request->getUri()->getQuery(), $timestamp, $nonce, $body,
        ), (string) config('sociamart.signing_secret'));

        return $request->withHeader('X-SociaMart-Timestamp', $timestamp)
            ->withHeader('X-SociaMart-Nonce', $nonce)
            ->withHeader('X-SociaMart-Signature', $signature);
    }

    /** @param string|null $rejected a token SociaMart just refused; never hand it out again */
    private function token(?string $rejected = null): string
    {
        $cached = $this->cachedToken();
        if ($cached && $cached !== $rejected) {
            return $cached;
        }

        // One process fetches; the others wait and then find the new token in the cache (no stampede).
        // The lock outlives the slowest possible fetch (every attempt timing out, plus the backoffs), so it cannot expire mid-fetch.
        $retries = (int) config('sociamart.api_retries');
        $worst = ($retries + 1) * (float) config('sociamart.api_timeout') + array_sum(array_slice((array) config('sociamart.api_backoff_ms'), 0, $retries)) / 1000;
        $ttl = (int) ceil($worst) + 5;
        $wait = $this->deadline === null ? $ttl : max(1, (int) floor($this->deadline - microtime(true)));

        return Cache::lock($this->tokenKey().':lock', $ttl)->block($wait, function () use ($rejected) {
            $cached = $this->cachedToken();
            if ($cached && $cached !== $rejected) {
                return $cached;
            }
            Cache::forget($this->tokenKey());

            return $this->fetchToken();
        });
    }

    /** @param array<int,string> $scopes */
    private function requestToken(array $scopes): Response
    {
        return $this->send('POST', '/oauth/token', [], http_build_query([
            'grant_type' => 'client_credentials',
            'client_id' => config('sociamart.client_id'),
            'client_secret' => config('sociamart.client_secret'),
            'scope' => implode(' ', $scopes),
        ]), 'application/x-www-form-urlencoded', null);
    }

    /** A token belongs to one client at one API address: a changed client id or URL never reuses another's token. */
    private function tokenKey(): string
    {
        return self::TOKEN_KEY.':'.substr(hash('sha256', config('sociamart.client_id').'|'.rtrim((string) config('sociamart.api_url'), '/')), 0, 16);
    }

    private function cachedToken(): ?string
    {
        $value = Cache::get($this->tokenKey());

        return $value ? Crypt::decryptString($value) : null;
    }

    private function fetchToken(): string
    {
        $base = (array) config('sociamart.api_scopes');
        $optional = Cache::has('sociamart:optional-scopes-refused') ? [] : (array) config('sociamart.api_optional_scopes', []);

        $response = $this->requestToken([...$base, ...$optional]);
        if ($optional !== [] && ! $response->successful() && $response->json('error') === 'invalid_scope') {
            // An older SociaMart does not know the extra scopes: carry on without them, and ask again later.
            Log::warning('SociaMart refused an optional scope; continuing without it for an hour.', ['scopes' => $optional]);
            Cache::put('sociamart:optional-scopes-refused', true, now()->addHour());
            $response = $this->requestToken($base);
        }

        $token = $response->json('access_token');
        if (! $response->successful() || ! is_string($token) || $token === '') {
            throw new SociaMartApiException('SociaMart refused the app login.', $response->status());
        }

        $expires = max(1, (int) $response->json('expires_in', 3600));
        $ttl = $expires > 600 ? $expires - 300 : intdiv($expires, 2); // renew 5 minutes before expiry
        Cache::put($this->tokenKey(), Crypt::encryptString($token), max(1, $ttl));

        return $token;
    }
}
