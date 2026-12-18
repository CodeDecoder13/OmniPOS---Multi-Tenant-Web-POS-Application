<?php

namespace App\Socialite;

use Illuminate\Support\Facades\Http;
use Laravel\Socialite\Two\AbstractProvider;
use Laravel\Socialite\Two\ProviderInterface;
use Laravel\Socialite\Two\User;

/**
 * Authorization code + PKCE against SociaMart, with a plain user-info endpoint (not OIDC).
 * HTTP goes through the Http facade so tests can fake it.
 * Assumed user-info JSON: { id, email, email_verified, name, pos_role } plus optional { seller_id, store_name, plan (tier: micro|small|medium|enterprise), plan_status (active|past_due|expired|cancelled) }.
 */
class SociaMartProvider extends AbstractProvider implements ProviderInterface
{
    protected $scopeSeparator = ' ';

    protected $usesPKCE = true;

    private function url(string $path): string
    {
        return rtrim((string) config('sociamart.base_url'), '/').$path;
    }

    protected function getAuthUrl($state): string
    {
        return $this->buildAuthUrlFromBase($this->url('/oauth/authorize'), $state);
    }

    protected function getTokenUrl(): string
    {
        return $this->url('/oauth/token');
    }

    public function getAccessTokenResponse($code): array
    {
        return Http::asForm()->acceptJson()->timeout(10)
            ->post($this->getTokenUrl(), $this->getTokenFields($code))
            ->throw()->json();
    }

    protected function getUserByToken($token): array
    {
        return Http::withToken($token)->acceptJson()->timeout(10)
            ->get($this->url('/api/oauth/userinfo'))
            ->throw()->json();
    }

    protected function mapUserToObject(array $user): User
    {
        return (new User)->setRaw($user)->map([
            'id' => isset($user['id']) ? (string) $user['id'] : null,
            'name' => $user['name'] ?? null,
            'email' => isset($user['email']) ? strtolower(trim($user['email'])) : null,
            'pos_role' => isset($user['pos_role']) ? strtolower(trim((string) $user['pos_role'])) : null,
            'seller_id' => isset($user['seller_id']) ? (string) $user['seller_id'] : null,
            'plan' => isset($user['plan']) ? strtolower(trim((string) $user['plan'])) : null,
            'plan_status' => isset($user['plan_status']) ? strtolower(trim((string) $user['plan_status'])) : null,
            'store_name' => isset($user['store_name']) ? trim((string) $user['store_name']) : null,
        ]);
    }
}
