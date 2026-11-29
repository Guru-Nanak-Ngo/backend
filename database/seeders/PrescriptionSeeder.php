<?php

namespace Database\Seeders;

use App\Models\Bill;
use App\Models\Prescription;
use App\Models\User;
use App\Models\Visit;
use App\Services\Payments\BillPayments;
use App\Services\Pharmacy\PrescriptionWorkflow;
use App\Services\Settings;
use Illuminate\Database\Seeder;

/**
 * Pharmacy test data for patients in the hospital: prescriptions waiting at the counter,
 * one charged and awaiting payment, dispensed ones (paid bill, and billing off) and a
 * partly dispensed one with a drug the pharmacy does not stock. Uses patients wearing a card, so the
 * dispensed ones can be scanned out at reception (POST /visits/checkout/scan).
 * Idempotent: skipped once any prescription exists. The admin's pharmacy billing setting is
 * switched on only while seeding and then put back as it was.
 */
class PrescriptionSeeder extends Seeder
{
    public function run(PrescriptionWorkflow $workflow, BillPayments $payments, Settings $settings): void
    {
        $doctor = User::query()->where('email', 'doctor@gurunanak.test')->first();
        $pharmacist = User::query()->where('email', 'pharmacist@gurunanak.test')->first();
        $visits = Visit::query()->active()->whereHas('activeTagAssignments')->orderByDesc('id')->limit(6)->get()->values();

        if ($doctor === null || $pharmacist === null || $visits->count() < 6 || Prescription::query()->exists()) {
            return;
        }

        $previous = ['billing_enabled' => $settings->get('pharmacy.billing_enabled'), 'payment_timing' => $settings->get('pharmacy.payment_timing')];

        try {
            $prescribe = fn (Visit $visit, array $items, string $notes) => $workflow->prescribe($visit, $items, $doctor, $notes);

            $prescribe($visits[0], [
                ['drug' => 'AMOX500', 'dose' => '500mg', 'frequency' => 'tds', 'duration_days' => 5, 'instructions' => 'Complete the full course'],
                ['drug' => 'PARA500', 'dose' => '1g', 'dose_units' => 2, 'frequency' => 'tds', 'duration_days' => 3, 'instructions' => 'After meals'],
            ], 'Acute tonsillitis');

            $prescribe($visits[1], [
                ['drug' => 'ORS', 'dose' => '1 sachet', 'frequency' => 'tds', 'duration_days' => 2, 'instructions' => 'Dissolve in 1 litre of clean water'],
                ['drug' => 'ZINC20', 'dose' => '20mg', 'frequency' => 'od', 'duration_days' => 10],
            ], 'Acute gastroenteritis, mild dehydration');

            $settings->set('pharmacy', ['billing_enabled' => true, 'payment_timing' => 'before_dispense']);

            $workflow->charge($prescribe($visits[2], [
                ['drug' => 'AL20120', 'dose' => '4 tablets', 'dose_units' => 4, 'frequency' => 'bd', 'duration_days' => 3],
                ['drug' => 'PARA500', 'dose' => '1g', 'dose_units' => 2, 'frequency' => 'tds', 'duration_days' => 3],
            ], 'Uncomplicated malaria (RDT positive)'), null, $pharmacist);

            $paid = $prescribe($visits[3], [
                ['drug' => 'MET500', 'dose' => '500mg', 'frequency' => 'bd', 'duration_days' => 30],
                ['drug' => 'AMLO5', 'dose' => '5mg', 'frequency' => 'od', 'duration_days' => 30],
            ], 'Type 2 diabetes and hypertension refill');
            $workflow->charge($paid, null, $pharmacist);
            $payments->recordCash(Bill::query()->where('visit_id', $paid->visit_id)->sole(), $pharmacist, 'DEMO-RCPT-1');
            $workflow->dispense($paid, null, $pharmacist);

            $settings->set('pharmacy', ['billing_enabled' => false]);

            $workflow->dispense($prescribe($visits[4], [
                ['drug' => 'CETIR10', 'dose' => '10mg', 'frequency' => 'nocte', 'duration_days' => 7],
            ], 'Allergic rhinitis'), null, $pharmacist);

            $workflow->dispense($prescribe($visits[5], [
                ['drug' => 'OMEP20', 'dose' => '20mg', 'frequency' => 'bd', 'duration_days' => 14],
                ['drug_name' => 'Esomeprazole 40mg', 'dose' => '40mg', 'frequency' => 'od', 'duration_days' => 14],
            ], 'Dyspepsia'), null, $pharmacist);
        } finally {
            $settings->set('pharmacy', $previous);
        }
    }
}
