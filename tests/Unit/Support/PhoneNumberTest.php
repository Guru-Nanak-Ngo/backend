<?php

namespace Tests\Unit\Support;

use App\Support\PhoneNumber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PhoneNumberTest extends TestCase
{
    /**
     * @return array<string, array{string, ?string}>
     */
    public static function numbers(): array
    {
        return [
            'local safaricom' => ['0712345678', '254712345678'],
            'local 01 prefix' => ['0110345678', '254110345678'],
            'international plus' => ['+254712345678', '254712345678'],
            'international no plus' => ['254712345678', '254712345678'],
            'without leading zero' => ['712345678', '254712345678'],
            'with spaces and dashes' => ['0712 345-678', '254712345678'],
            'with brackets' => ['(+254) 712 345 678', '254712345678'],
            'landline rejected' => ['0201234567', null],
            'too short' => ['071234567', null],
            'too long' => ['07123456789', null],
            'foreign number' => ['+14155552671', null],
            'letters' => ['07l2345678', null],
        ];
    }

    #[DataProvider('numbers')]
    public function test_normalizes_kenyan_mobile_numbers(string $input, ?string $expected): void
    {
        $this->assertSame($expected, PhoneNumber::normalize($input));
    }

    public function test_masks_middle_digits(): void
    {
        $this->assertSame('2547•••••678', PhoneNumber::mask('254712345678'));
    }
}
