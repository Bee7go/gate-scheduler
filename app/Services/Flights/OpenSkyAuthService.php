<?php

namespace App\Services\Flights;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class OpenSkyAuthService
{
    private const CACHE_KEY = 'opensky_token';

    /**
     * Cached slightly shorter than the token's own lifetime so an
     * about-to-expire token is never presented to the API.
     */
    private const EXPIRY_SAFETY_SECONDS = 60;

    /**
     * Fallback when the token response carries no expires_in. OpenSky
     * tokens live 30 minutes; staying under that keeps a stale cache
     * from outliving the token.
     */
    private const DEFAULT_TTL_SECONDS = 1500;

    /**
     * Retrieve and cache the OpenSky access token.
     *
     * @throws RuntimeException
     */
    public function getAccessToken(): string
    {
        $tokenUrl = config('services.opensky.token_url');
        $clientId = config('services.opensky.client_id');
        $clientSecret = config('services.opensky.client_secret');

        if (empty($tokenUrl) || empty($clientId) || empty($clientSecret)) {
            throw new RuntimeException(
                'OpenSky credentials are not configured. '.
                'Please set OPENSKY_TOKEN_URL, OPENSKY_CLIENT_ID, and OPENSKY_CLIENT_SECRET in your .env file.'
            );
        }

        $cached = Cache::get(self::CACHE_KEY);

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $response = Http::asForm()
            ->withOptions(['verify' => config('services.opensky.verify_ssl')])
            ->timeout(10)
            ->retry(2, 200)
            ->post($tokenUrl, [
                'grant_type' => 'client_credentials',
                'client_id' => $clientId,
                'client_secret' => $clientSecret,
            ]);

        if ($response->failed() || ! isset($response['access_token'])) {
            Log::error('OpenSky Auth Failed', [
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            throw new RuntimeException('Failed to retrieve OpenSky access token');
        }

        $token = $response['access_token'];

        $expiresIn = (int) ($response['expires_in'] ?? 0);
        $ttl = $expiresIn > 0
            ? max(self::EXPIRY_SAFETY_SECONDS, $expiresIn - self::EXPIRY_SAFETY_SECONDS)
            : self::DEFAULT_TTL_SECONDS;

        Cache::put(self::CACHE_KEY, $token, $ttl);

        return $token;
    }

    /**
     * Drop the cached token, e.g. after the API rejected it with a 401.
     */
    public function forgetToken(): void
    {
        Cache::forget(self::CACHE_KEY);
    }
}
