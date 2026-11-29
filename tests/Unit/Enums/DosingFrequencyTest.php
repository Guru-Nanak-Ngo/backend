<?php

namespace Tests\Unit\Enums;

use App\Enums\DosingFrequency;
use App\Http\Controllers\Api\V1\PrescriptionController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DosingFrequencyTest extends TestCase
{
    /**
     * @return array<string, array{string, ?DosingFrequency}>
     */
    public static function phrases(): array
    {
        return [
            'code' => ['TDS', DosingFrequency::Tds],
            'dotted code' => ['b.d.', DosingFrequency::Bd],
            'words' => ['three times a day', DosingFrequency::Tds],
            'twice' => ['twice daily', DosingFrequency::Bd],
            'once' => ['once a day', DosingFrequency::Od],
            'hourly' => ['6 hourly', DosingFrequency::Qid],
            'kenyan shorthand' => ['1x3', DosingFrequency::Tds],
            'night' => ['at night', DosingFrequency::Nocte],
            'as needed' => ['as needed for pain', DosingFrequency::Prn],
            'weekly' => ['once a week', DosingFrequency::Weekly],
            'unknown' => ['with meals', null],
        ];
    }

    #[DataProvider('phrases')]
    public function test_parses_prescription_frequency(string $text, ?DosingFrequency $expected): void
    {
        $this->assertSame($expected, DosingFrequency::parse($text));
    }

    public function test_total_doses(): void
    {
        $this->assertSame(15.0, DosingFrequency::Tds->totalDoses(5));
        $this->assertSame(2.0, DosingFrequency::Weekly->totalDoses(14));
        $this->assertSame(1.0, DosingFrequency::Stat->totalDoses(null));
        $this->assertNull(DosingFrequency::Prn->totalDoses(5));
        $this->assertNull(DosingFrequency::Bd->totalDoses(null));
    }

    public function test_parses_durations(): void
    {
        $this->assertSame([5, 14, 14, 30, null], array_map(PrescriptionController::days(...), ['5 days', '2 weeks', '2/52', '1 month', null]));
    }
}
