<?php

namespace Tests\Feature\Services\Sha;

use App\Enums\IdentificationType;
use App\Services\Sha\ShaGateway;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class MockShaGatewayTest extends TestCase
{
    private function gateway(): ShaGateway
    {
        return app(ShaGateway::class);
    }

    private function assertShaError(callable $callback, int $status, string $message): void
    {
        try {
            $callback();
            $this->fail('Expected an SHA error.');
        } catch (HttpException $exception) {
            $this->assertSame($status, $exception->getStatusCode());
            $this->assertSame($message, $exception->getMessage());
        }
    }

    public function test_consent_then_otp_returns_active_member(): void
    {
        $consent = $this->gateway()->requestConsent(IdentificationType::NationalId, '12345678');

        $this->assertMatchesRegularExpression('/^2547•+\d{3}$/u', $consent->maskedPhone);
        $this->assertTrue($consent->expiresAt->isFuture());

        $member = $this->gateway()->verify($consent->requestId, '123456');

        $this->assertSame('12345678', $member->identificationNumber);
        $this->assertSame('active', $member->membershipStatus);
        $this->assertSame('SHIF', $member->scheme);
        $this->assertSame('principal', $member->memberType);
        $this->assertMatchesRegularExpression('/^CR\d{10}$/', $member->crNumber);
    }

    public function test_same_id_always_returns_the_same_member(): void
    {
        $first = $this->gateway()->verify($this->gateway()->requestConsent(IdentificationType::NationalId, '24681357')->requestId, '123456');
        $second = $this->gateway()->verify($this->gateway()->requestConsent(IdentificationType::NationalId, '24681357')->requestId, '123456');

        $this->assertEquals($first, $second);
    }

    public function test_id_ending_in_zero_is_not_on_sha(): void
    {
        $this->assertShaError(
            fn () => $this->gateway()->requestConsent(IdentificationType::NationalId, '12345670'),
            404,
            'No SHA member was found with this National ID. Register the patient manually.',
        );
    }

    public function test_id_ending_in_nine_has_inactive_coverage(): void
    {
        $member = $this->gateway()->verify($this->gateway()->requestConsent(IdentificationType::NationalId, '12345679')->requestId, '123456');

        $this->assertSame('inactive', $member->membershipStatus);
    }

    public function test_birth_certificate_returns_a_child_beneficiary(): void
    {
        $member = $this->gateway()->verify($this->gateway()->requestConsent(IdentificationType::BirthCertificate, 'BC778899')->requestId, '123456');

        $this->assertSame('beneficiary', $member->memberType);
        $this->assertLessThan(18, now()->diffInYears($member->dateOfBirth, true));
    }

    public function test_outage_id_returns_503(): void
    {
        $this->assertShaError(
            fn () => $this->gateway()->requestConsent(IdentificationType::NationalId, '00000000'),
            503,
            'SHA is unreachable right now. Register the patient manually and verify SHA later.',
        );
    }

    public function test_wrong_code_counts_down_then_locks(): void
    {
        $requestId = $this->gateway()->requestConsent(IdentificationType::NationalId, '12345678')->requestId;

        $this->assertShaError(fn () => $this->gateway()->verify($requestId, '000000'), 422, 'Incorrect code. 2 attempt(s) left.');
        $this->assertShaError(fn () => $this->gateway()->verify($requestId, '000000'), 422, 'Incorrect code. 1 attempt(s) left.');
        $this->assertShaError(fn () => $this->gateway()->verify($requestId, '000000'), 422, 'Too many incorrect codes. Start the lookup again.');
        $this->assertShaError(fn () => $this->gateway()->verify($requestId, '123456'), 422, 'This SHA verification has expired. Start the lookup again.');
    }

    public function test_consent_expires_after_five_minutes(): void
    {
        $requestId = $this->gateway()->requestConsent(IdentificationType::NationalId, '12345678')->requestId;
        $this->travel(6)->minutes();

        $this->assertShaError(fn () => $this->gateway()->verify($requestId, '123456'), 422, 'This SHA verification has expired. Start the lookup again.');
    }

    public function test_code_can_only_be_used_once(): void
    {
        $requestId = $this->gateway()->requestConsent(IdentificationType::NationalId, '12345678')->requestId;
        $this->gateway()->verify($requestId, '123456');

        $this->assertShaError(fn () => $this->gateway()->verify($requestId, '123456'), 422, 'This SHA verification has expired. Start the lookup again.');
    }

    public function test_unknown_driver_is_rejected(): void
    {
        config(['services.sha.driver' => 'carrier-pigeon']);

        $this->expectExceptionMessage('Unknown SHA driver [carrier-pigeon].');

        app(ShaGateway::class);
    }
}
