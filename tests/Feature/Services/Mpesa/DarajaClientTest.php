<?php

namespace Tests\Feature\Services\Mpesa;

use App\Services\Mpesa\DarajaClient;
use App\Services\Mpesa\MpesaException;
use App\Services\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DarajaClientTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-29 12:05:09', 'Africa/Nairobi'));
    }

    public function test_stk_push_sends_signed_paybill_request(): void
    {
        $this->enableMpesaPayments(stkResponse: ['MerchantRequestID' => 'mr-9', 'CheckoutRequestID' => 'ws_CO_9', 'ResponseCode' => '0', 'CustomerMessage' => 'Success']);

        $result = app(DarajaClient::class)->stkPush('254712345678', 1499.5, 'GNH7K3QX9ABCDEF', 'Appointment fee', 'https://nanak-api.techlup.co.ke/cb');

        $this->assertSame(['merchant_request_id' => 'mr-9', 'checkout_request_id' => 'ws_CO_9', 'customer_message' => 'Success'], $result);
        Http::assertSent(function (Request $request): bool {
            if (! str_contains($request->url(), 'stkpush')) {
                return false;
            }

            return $request->hasHeader('Authorization', 'Bearer token-123')
                && $request['BusinessShortCode'] === '174379'
                && $request['Timestamp'] === '20261129120509'
                && $request['Password'] === base64_encode('174379test-passkey20261129120509')
                && $request['TransactionType'] === 'CustomerPayBillOnline'
                && $request['Amount'] === 1500
                && $request['PartyA'] === '254712345678'
                && $request['PartyB'] === '174379'
                && $request['AccountReference'] === 'GNH7K3QX9ABC'
                && $request['TransactionDesc'] === 'Appointment f'
                && $request['CallBackURL'] === 'https://nanak-api.techlup.co.ke/cb';
        });
    }

    public function test_buy_goods_sends_till_number_as_party_b(): void
    {
        $this->enableMpesaPayments();
        app(Settings::class)->set('mpesa', ['transaction_type' => 'CustomerBuyGoodsOnline', 'party_b' => '5551234']);

        app(DarajaClient::class)->stkPush('254712345678', 100, 'GNH1', 'Appointment', 'https://x.test/cb');

        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'stkpush')
            && $request['TransactionType'] === 'CustomerBuyGoodsOnline'
            && $request['PartyB'] === '5551234');
    }

    public function test_daraja_error_is_raised_as_friendly_exception(): void
    {
        $this->enableMpesaPayments(stkResponse: ['requestId' => 'x', 'errorCode' => '400.002.02', 'errorMessage' => 'Bad Request - Invalid PhoneNumber']);

        $this->expectException(MpesaException::class);
        $this->expectExceptionMessage('Bad Request - Invalid PhoneNumber');

        app(DarajaClient::class)->stkPush('254712345678', 100, 'GNH1', 'Appointment', 'https://x.test/cb');
    }

    public function test_disabled_mpesa_never_calls_safaricom(): void
    {
        $this->enableMpesaPayments();
        app(Settings::class)->set('mpesa', ['enabled' => false]);

        try {
            app(DarajaClient::class)->stkPush('254712345678', 100, 'GNH1', 'Appointment', 'https://x.test/cb');
            $this->fail('Expected MpesaException');
        } catch (MpesaException $exception) {
            $this->assertSame('M-Pesa payments are not enabled.', $exception->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_missing_credentials_are_listed(): void
    {
        app(Settings::class)->set('mpesa', ['enabled' => true, 'consumer_key' => 'k']);
        Http::fake();

        $this->expectExceptionMessage('M-Pesa is not fully configured. Missing: consumer_secret, passkey, shortcode.');

        app(DarajaClient::class)->stkPush('254712345678', 100, 'GNH1', 'Appointment', 'https://x.test/cb');
    }

    public function test_access_token_is_cached_between_requests(): void
    {
        $this->enableMpesaPayments();
        $client = app(DarajaClient::class);

        $client->stkPush('254712345678', 100, 'GNH1', 'Appointment', 'https://x.test/cb');
        $client->stkPush('254712345678', 100, 'GNH2', 'Appointment', 'https://x.test/cb');

        Http::assertSentCount(3);
    }

    public function test_stk_query_returns_result_code(): void
    {
        $this->enableMpesaPayments();
        Http::fake(['sandbox.safaricom.co.ke/mpesa/stkpushquery/*' => Http::response(['ResponseCode' => '0', 'ResultCode' => '1032', 'ResultDesc' => 'Request cancelled by user'])]);

        $this->assertSame(['result_code' => '1032', 'result_desc' => 'Request cancelled by user'], app(DarajaClient::class)->stkQuery('ws_CO_1'));
    }
}
