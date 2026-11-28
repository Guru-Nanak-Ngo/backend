<?php

namespace Tests\Feature\Services\Tags;

use App\Models\PatientTag;
use App\Services\Tags\TagResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TagResolverTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{string}>
     */
    public static function scannedValues(): array
    {
        return [
            'exact code' => ['GNH-TAG-000001'],
            'lowercase code' => ['gnh-tag-000001'],
            'code without padding' => ['GNH-TAG-1'],
            'code with spaces' => [' gnh tag 000001 '],
            'compact code' => ['GNHTAG000001'],
            'rfid with colons' => ['04:A1:B2:C3:D4:E5:F6'],
            'rfid lowercase' => ['04a1b2c3d4e5f6'],
            'rfid with dashes and spaces' => ['04-a1-b2 c3-d4-e5-f6'],
        ];
    }

    #[DataProvider('scannedValues')]
    public function test_resolves_every_scanner_format_to_the_same_tag(string $value): void
    {
        $tag = PatientTag::factory()->withRfid('04A1B2C3D4E5F6')->create(['id' => 1]);

        $this->assertTrue(app(TagResolver::class)->resolve($value)?->is($tag));
    }

    public function test_decimal_output_of_keyboard_wedge_readers_matches_hex_uid(): void
    {
        $tag = PatientTag::factory()->withRfid('A1B2C3D4')->create();

        $this->assertTrue(app(TagResolver::class)->resolve((string) hexdec('A1B2C3D4'))?->is($tag));
    }

    public function test_unknown_or_garbage_values_resolve_to_null(): void
    {
        PatientTag::factory()->create();

        $this->assertNull(app(TagResolver::class)->resolve('GNH-TAG-999999'));
        $this->assertNull(app(TagResolver::class)->resolve('hello world'));
        $this->assertNull(app(TagResolver::class)->resolve('ZZ'));
    }

    public function test_generated_code_contains_no_patient_data(): void
    {
        $tag = PatientTag::factory()->create()->refresh();

        $this->assertMatchesRegularExpression('/^GNH-TAG-\d{6}$/', $tag->code);
    }
}
