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

    public function isEnabled(): bool
    {
        return (bool) $this->settings->get('mpesa.enabled');
    }

    /**
     * Send a Lipa na M-Pesa Online (STK push) prompt to the customer's phone.
     *
     * @return array{merchant_request_id: string, checkout_request_id: string, customer_message: string}
     */
    public function stkPush(string $phone, float $amount, string $accountReference, string $description, string $callbackUrl): array
    {
        if (! $this->isEnabled()) {
            throw new MpesaException('M-Pesa payments are not enabled.');
        }

        $this->assertConfigured();
        $shortcode = (string) $this->settings->get('mpesa.shortcode');
        $timestamp = now()->setTimezone('Africa/Nairobi')->format('YmdHis');
        $isBuyGoods = $this->settings->get('mpesa.transaction_type') === 'CustomerBuyGoodsOnline';

        $response = $this->post('/mpesa/stkpush/v1/processrequest', [
            'BusinessShortCode' => $shortcode,
            'Password' => $this->password($shortcode, $timestamp),
            'Timestamp' => $timestamp,
            'TransactionType' => $this->settings->get('mpesa.transaction_type'),
            'Amount' => (int) max(1, ceil($amount)),
            'PartyA' => $phone,
            'PartyB' => $isBuyGoods ? ($this->settings->get('mpesa.party_b') ?: $shortcode) : $shortcode,
            'PhoneNumber' => $phone,
            'CallBackURL' => $callbackUrl,
            'AccountReference' => substr($accountReference, 0, 12),
            'TransactionDesc' => substr($description, 0, 13),
        ]);

        if ((string) ($response['ResponseCode'] ?? '') !== '0' || empty($response['CheckoutRequestID'])) {
            throw new MpesaException($response['errorMessage'] ?? $response['ResponseDescription'] ?? 'M-Pesa could not send the payment request.');
        }

        return [
            'merchant_request_id' => (string) $response['MerchantRequestID'],
            'checkout_request_id' => (string) $response['CheckoutRequestID'],
            'customer_message' => (string) ($response['CustomerMessage'] ?? 'Check your phone to complete the payment.'),
        ];
    }

    /**
     * Ask Daraja for the result of an STK push (when the callback did not arrive).
     *
     * @return array{result_code: ?string, result_desc: ?string}
     */
    public function stkQuery(string $checkoutRequestId): array
    {
        $this->assertConfigured();
        $shortcode = (string) $this->settings->get('mpesa.shortcode');
        $timestamp = now()->setTimezone('Africa/Nairobi')->format('YmdHis');

        $response = $this->post('/mpesa/stkpushquery/v1/query', [
            'BusinessShortCode' => $shortcode,
            'Password' => $this->password($shortcode, $timestamp),
            'Timestamp' => $timestamp,
            'CheckoutRequestID' => $checkoutRequestId,
        ]);

        return [
            'result_code' => isset($response['ResultCode']) ? (string) $response['ResultCode'] : null,
            'result_desc' => $response['ResultDesc'] ?? $response['errorMessage'] ?? null,
        ];
    }

    public function environment(): string
    {
        return (string) $this->settings->get('mpesa.environment');
    }

    private function password(string $shortcode, string $timestamp): string
    {
        return base64_encode($shortcode.$this->settings->get('mpesa.passkey').$timestamp);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function post(string $path, array $payload): array
    {
        try {
            $response = Http::withToken($this->accessToken())
                ->acceptJson()
                ->timeout(30)
                ->post($this->baseUrl().$path, $payload);
        } catch (ConnectionException) {
            throw new MpesaException('Could not reach Safaricom Daraja. Please try again.');
        }

        if ($response->status() === 401) {
            $this->accessToken(fresh: true);
        }

        return (array) $response->json();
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
