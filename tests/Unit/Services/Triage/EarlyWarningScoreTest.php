<?php

namespace Tests\Unit\Services\Triage;

use App\Enums\TriagePriority;
use App\Enums\WarningLevel;
use App\Services\Triage\EarlyWarningScore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class EarlyWarningScoreTest extends TestCase
{
    private const NORMAL = [
        'respiratory_rate' => 16, 'spo2' => 98, 'temperature_c' => 36.8, 'systolic_bp' => 122,
        'diastolic_bp' => 78, 'pulse_bpm' => 76, 'consciousness' => 'alert',
    ];

    private function assess(array $overrides = [], ?int $age = 35): array
    {
        return (new EarlyWarningScore)->assess([...self::NORMAL, ...$overrides], $age);
    }

    public function test_normal_adult_scores_zero_standard_priority(): void
    {
        $result = $this->assess();

        $this->assertSame(0, $result['score']);
        $this->assertSame(WarningLevel::Low, $result['level']);
        $this->assertSame([], $result['flags']);
        $this->assertSame(TriagePriority::Standard, $result['suggested_priority']);
        $this->assertTrue($result['complete']);
    }

    /**
     * @return array<string, array{array<string, mixed>, int}>
     */
    public static function news2Bands(): array
    {
        return [
            'resp 8' => [['respiratory_rate' => 8], 3],
            'resp 10' => [['respiratory_rate' => 10], 1],
            'resp 22' => [['respiratory_rate' => 22], 2],
            'resp 25' => [['respiratory_rate' => 25], 3],
            'spo2 91' => [['spo2' => 91], 3],
            'spo2 93' => [['spo2' => 93], 2],
            'spo2 95' => [['spo2' => 95], 1],
            'oxygen' => [['on_supplemental_oxygen' => true], 2],
            'temp 35.0' => [['temperature_c' => 35.0], 3],
            'temp 35.9' => [['temperature_c' => 35.9], 1],
            'temp 38.5' => [['temperature_c' => 38.5], 1],
            'temp 39.5' => [['temperature_c' => 39.5], 2],
            'sbp 90' => [['systolic_bp' => 90], 3],
            'sbp 95' => [['systolic_bp' => 95], 2],
            'sbp 105' => [['systolic_bp' => 105], 1],
            'sbp 220' => [['systolic_bp' => 220], 3],
            'pulse 40' => [['pulse_bpm' => 40], 3],
            'pulse 45' => [['pulse_bpm' => 45], 1],
            'pulse 100' => [['pulse_bpm' => 100], 1],
            'pulse 120' => [['pulse_bpm' => 120], 2],
            'pulse 135' => [['pulse_bpm' => 135], 3],
            'confused' => [['consciousness' => 'new_confusion'], 3],
        ];
    }

    #[DataProvider('news2Bands')]
    public function test_news2_parameter_bands(array $overrides, int $expected): void
    {
        $this->assertSame($expected, $this->assess($overrides)['score']);
    }

    public function test_single_parameter_three_is_low_medium_and_urgent(): void
    {
        $result = $this->assess(['respiratory_rate' => 8]);

        $this->assertSame(WarningLevel::LowMedium, $result['level']);
        $this->assertSame(TriagePriority::Emergency, $result['suggested_priority']);
    }

    public function test_score_five_is_medium_urgent(): void
    {
        $result = $this->assess(['temperature_c' => 38.5, 'pulse_bpm' => 115, 'respiratory_rate' => 22]);

        $this->assertSame(5, $result['score']);
        $this->assertSame(WarningLevel::Medium, $result['level']);
        $this->assertSame(TriagePriority::Urgent, $result['suggested_priority']);
    }

    public function test_score_seven_is_high_emergency(): void
    {
        $result = $this->assess(['spo2' => 93, 'pulse_bpm' => 120, 'respiratory_rate' => 25]);

        $this->assertSame(7, $result['score']);
        $this->assertSame(WarningLevel::High, $result['level']);
        $this->assertSame(TriagePriority::Emergency, $result['suggested_priority']);
    }

    /**
     * @return array<string, array{array<string, mixed>, string, string, TriagePriority}>
     */
    public static function redFlags(): array
    {
        return [
            'fever' => [['temperature_c' => 38.4], 'temperature_c', 'Fever (≥ 38 °C)', TriagePriority::Urgent],
            'hyperpyrexia' => [['temperature_c' => 40.2], 'temperature_c', 'Hyperpyrexia (≥ 40 °C)', TriagePriority::Emergency],
            'hypertensive crisis' => [['systolic_bp' => 185, 'diastolic_bp' => 115], 'systolic_bp', 'Hypertensive crisis (≥ 180/120)', TriagePriority::Emergency],
            'high bp' => [['systolic_bp' => 150, 'diastolic_bp' => 95], 'systolic_bp', 'High blood pressure (≥ 140/90)', TriagePriority::Urgent],
            'hypoglycaemia' => [['blood_glucose_mmol' => 2.6], 'blood_glucose_mmol', 'Severe hypoglycaemia (< 3.0 mmol/L)', TriagePriority::Emergency],
            'severe pain' => [['pain_score' => 8], 'pain_score', 'Severe pain (≥ 7/10)', TriagePriority::Urgent],
        ];
    }

    #[DataProvider('redFlags')]
    public function test_red_flags_raise_priority(array $overrides, string $field, string $message, TriagePriority $priority): void
    {
        $result = $this->assess($overrides);

        $this->assertContains(['field' => $field, 'severity' => $priority === TriagePriority::Emergency ? 'critical' : 'warning', 'message' => $message], $result['flags']);
        $this->assertSame($priority, $result['suggested_priority']);
    }

    public function test_children_get_red_flags_but_no_news2_score(): void
    {
        $result = (new EarlyWarningScore)->assess(['temperature_c' => 38.6, 'pulse_bpm' => 130, 'respiratory_rate' => 34, 'muac_cm' => 11.0], 3);

        $this->assertNull($result['score']);
        $this->assertNull($result['level']);
        $this->assertSame(['temperature_c', 'muac_cm'], array_column($result['flags'], 'field'));
        $this->assertSame(TriagePriority::Emergency, $result['suggested_priority']);
    }

    public function test_partial_observations_are_marked_incomplete(): void
    {
        $result = (new EarlyWarningScore)->assess(['temperature_c' => 37.0, 'weight_kg' => 70], 40);

        $this->assertFalse($result['complete']);
        $this->assertSame(0, $result['score']);
    }
}
