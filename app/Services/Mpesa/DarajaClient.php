<?php

namespace App\Services\Mpesa;

use App\Services\Settings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Safaricom Daraja API client. Credentials come from the admin "mpesa" settings group.
 */
class DarajaClient
{
    public const SANDBOX_URL = 'https://sandbox.safaricom.co.ke';

    public const PRODUCTION_URL = 'https://api.safaricom.co.ke';

    public function __construct(private Settings $settings) {}

    public function baseUrl(): string
    {
        return $this->settings->get('mpesa.environment') === 'production' ? self::PRODUCTION_URL : self::SANDBOX_URL;
    }

    /**
     * Throw if any credential needed for STK push is missing.
     */
    public function assertConfigured(): void
    {
        $missing = collect(['consumer_key', 'consumer_secret', 'passkey', 'shortcode'])
            ->filter(fn (string $key) => blank($this->settings->get("mpesa.{$key}")))
            ->values();

        if ($missing->isNotEmpty()) {
            throw new MpesaException('M-Pesa is not fully configured. Missing: '.$missing->implode(', ').'.');
        }
    }

    /**
     * OAuth access token, cached for slightly less than its 1 hour lifetime.
     */
    public function accessToken(bool $fresh = false): string
    {
        $key = $this->settings->get('mpesa.consumer_key');
        $secret = $this->settings->get('mpesa.consumer_secret');

        if (blank($key) || blank($secret)) {
            throw new MpesaException('M-Pesa consumer key and secret are not set.');
        }

        $cacheKey = 'mpesa.token.'.hash('sha256', $this->baseUrl().$key);

        if ($fresh) {
            Cache::forget($cacheKey);
        }

        return Cache::remember($cacheKey, now()->addMinutes(55), function () use ($key, $secret): string {
            try {
                $response = Http::withBasicAuth($key, $secret)
                    ->acceptJson()
                    ->timeout(15)
                    ->get($this->baseUrl().'/oauth/v1/generate', ['grant_type' => 'client_credentials']);
            } catch (ConnectionException) {
                throw new MpesaException('Could not reach Safaricom Daraja. Check the server internet connection.');
            }

            $token = $response->json('access_token');

            if (! $response->successful() || blank($token)) {
                throw new MpesaException('Safaricom rejected the consumer key/secret for the selected environment.');
            }

            return $token;
        });
    }
}
