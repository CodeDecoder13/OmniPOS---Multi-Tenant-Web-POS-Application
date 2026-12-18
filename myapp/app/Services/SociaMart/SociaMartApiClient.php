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

    /** Task 5 (coupons) is a later job. */
    public function redeemCoupon(string $slug, array $payload): array
    {
        throw new SociaMartApiException('Coupon redeem is not built yet.');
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
                throw new SociaMartApiException("SociaMart API answered {$status}.", $status);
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
        $sellerId = SociamartLink::whereHas('tenant', fn ($q) => $q->where('slug', $slug))->value('sociamart_seller_id');
        $mismatch = $requireSlug && ($data['store_slug'] ?? null) !== $slug;

        array_walk_recursive($data, function ($value, $key) use ($slug, $sellerId, &$mismatch) {
            if (in_array($key, ['store_slug', 'seller_slug'], true) && $value !== $slug) {
                $mismatch = true;
            }
            if ($key === 'seller_id' && (string) $value !== (string) $sellerId) {
                $mismatch = true;
            }
        });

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
        $backoff = array_slice(array_pad((array) config('sociamart.api_backoff_ms'), (int) config('sociamart.api_retries'), 1000), 0, (int) config('sociamart.api_retries'));

        /** @var PendingRequest $pending */
        $pending = Http::baseUrl($this->base())
            ->timeout((int) config('sociamart.api_timeout'))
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
        return Cache::lock(self::TOKEN_KEY.':lock', 15)->block(10, function () use ($rejected) {
            $cached = $this->cachedToken();
            if ($cached && $cached !== $rejected) {
                return $cached;
            }
            Cache::forget(self::TOKEN_KEY);

            return $this->fetchToken();
        });
    }

    private function cachedToken(): ?string
    {
        $value = Cache::get(self::TOKEN_KEY);

        return $value ? Crypt::decryptString($value) : null;
    }

    private function fetchToken(): string
    {
        $response = $this->send('POST', '/oauth/token', [], http_build_query([
            'grant_type' => 'client_credentials',
            'client_id' => config('sociamart.client_id'),
            'client_secret' => config('sociamart.client_secret'),
            'scope' => implode(' ', (array) config('sociamart.api_scopes')),
        ]), 'application/x-www-form-urlencoded', null);

        $token = $response->json('access_token');
        if (! $response->successful() || ! is_string($token) || $token === '') {
            throw new SociaMartApiException('SociaMart refused the app login.', $response->status());
        }

        $expires = max(1, (int) $response->json('expires_in', 3600));
        $ttl = $expires > 600 ? $expires - 300 : intdiv($expires, 2); // renew 5 minutes before expiry
        Cache::put(self::TOKEN_KEY, Crypt::encryptString($token), max(1, $ttl));

        return $token;
    }
}
