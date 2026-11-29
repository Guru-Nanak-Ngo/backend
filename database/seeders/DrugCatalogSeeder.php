<?php

namespace Database\Seeders;

use App\Models\Drug;
use Illuminate\Database\Seeder;

/**
 * Demo pharmacy catalogue: common Kenyan OPD drugs with KES prices and stock.
 * firstOrCreate: re-seeding never overwrites prices or stock the pharmacy has since changed.
 */
class DrugCatalogSeeder extends Seeder
{
    /**
     * code => [name, generic, form, strength, unit, price, stock, reorder level]
     *
     * @var array<string, array{string, ?string, string, ?string, string, int, int, int}>
     */
    public const DRUGS = [
        'AMOX500' => ['Amoxicillin', null, 'capsule', '500mg', 'capsule', 15, 600, 100],
        'AMOXSYR' => ['Amoxicillin', null, 'suspension', '125mg/5ml', 'bottle', 180, 40, 10],
        'AUGM625' => ['Augmentin', 'Amoxicillin-clavulanate', 'tablet', '625mg', 'tablet', 60, 200, 50],
        'AL20120' => ['Artemether-lumefantrine', 'Coartem', 'tablet', '20/120mg', 'tablet', 25, 480, 96],
        'PARA500' => ['Paracetamol', null, 'tablet', '500mg', 'tablet', 2, 5000, 500],
        'PARASYR' => ['Paracetamol', null, 'syrup', '120mg/5ml', 'bottle', 120, 50, 10],
        'IBU400' => ['Ibuprofen', null, 'tablet', '400mg', 'tablet', 5, 2000, 300],
        'DICLO50' => ['Diclofenac', null, 'tablet', '50mg', 'tablet', 4, 1500, 200],
        'MET500' => ['Metformin', null, 'tablet', '500mg', 'tablet', 4, 3000, 500],
        'GLIB5' => ['Glibenclamide', null, 'tablet', '5mg', 'tablet', 3, 900, 200],
        'AMLO5' => ['Amlodipine', null, 'tablet', '5mg', 'tablet', 6, 1800, 300],
        'LOS50' => ['Losartan', null, 'tablet', '50mg', 'tablet', 10, 900, 200],
        'HCTZ25' => ['Hydrochlorothiazide', null, 'tablet', '25mg', 'tablet', 3, 1200, 200],
        'OMEP20' => ['Omeprazole', null, 'capsule', '20mg', 'capsule', 8, 1000, 200],
        'CIPRO500' => ['Ciprofloxacin', null, 'tablet', '500mg', 'tablet', 12, 400, 100],
        'METRO400' => ['Metronidazole', 'Flagyl', 'tablet', '400mg', 'tablet', 4, 1200, 200],
        'DOXY100' => ['Doxycycline', null, 'capsule', '100mg', 'capsule', 8, 25, 100],
        'AZI500' => ['Azithromycin', null, 'tablet', '500mg', 'tablet', 45, 150, 30],
        'COTRI960' => ['Co-trimoxazole', 'Septrin', 'tablet', '960mg', 'tablet', 5, 800, 200],
        'CETIR10' => ['Cetirizine', null, 'tablet', '10mg', 'tablet', 5, 900, 100],
        'SALB100' => ['Salbutamol', 'Ventolin', 'inhaler', '100mcg', 'inhaler', 450, 4, 10],
        'ORS' => ['Oral rehydration salts', 'ORS', 'sachet', null, 'sachet', 20, 300, 50],
        'ZINC20' => ['Zinc sulphate', null, 'tablet', '20mg', 'tablet', 5, 600, 100],
        'FEFOL' => ['Ferrous sulphate + folic acid', null, 'tablet', '200mg/0.4mg', 'tablet', 3, 2000, 300],
        'ALB400' => ['Albendazole', null, 'tablet', '400mg', 'tablet', 30, 300, 50],
        'FLUC150' => ['Fluconazole', null, 'capsule', '150mg', 'capsule', 40, 0, 20],
        'PRED5' => ['Prednisolone', null, 'tablet', '5mg', 'tablet', 3, 1000, 200],
        'CLOT1' => ['Clotrimazole', null, 'cream', '1%', 'tube', 150, 60, 15],
        'HYDRO1' => ['Hydrocortisone', null, 'cream', '1%', 'tube', 180, 40, 10],
        'CEFTR1G' => ['Ceftriaxone', null, 'injection', '1g', 'vial', 250, 120, 30],
    ];

    public function run(): void
    {
        Drug::withoutAuditing(function (): void {
            foreach (self::DRUGS as $code => [$name, $generic, $form, $strength, $unit, $price, $stock, $reorder]) {
                Drug::query()->firstOrCreate(['code' => $code], [
                    'name' => $name,
                    'generic_name' => $generic,
                    'form' => $form,
                    'strength' => $strength,
                    'unit' => $unit,
                    'unit_price' => $price,
                    'stock_quantity' => $stock,
                    'reorder_level' => $reorder,
                    'is_active' => true,
                ]);
            }
        });
    }
}
