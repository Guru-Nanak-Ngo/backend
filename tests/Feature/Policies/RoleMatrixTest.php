<?php

namespace Tests\Feature\Policies;

use App\Services\RbacMatrix;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Pins the hospital's key access rules defined in config/rbac.php.
 * A failing case means the matrix changed: confirm with the business before updating it.
 */
class RoleMatrixTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function accessRules(): array
    {
        return [
            'super admin can do anything' => ['super_admin', 'settings.update', true],
            'hospital admin manages users' => ['hospital_admin', 'users.create', true],
            'hospital admin reads audit logs' => ['hospital_admin', 'audit_logs.view', true],
            'hospital admin cannot write prescriptions' => ['hospital_admin', 'prescriptions.create', false],
            'hospital admin cannot edit medical records' => ['hospital_admin', 'medical_records.update', false],
            'doctor writes medical records' => ['doctor', 'medical_records.create', true],
            'doctor writes prescriptions' => ['doctor', 'prescriptions.create', true],
            'doctor cannot dispense' => ['doctor', 'prescriptions.dispense', false],
            'doctor cannot manage users' => ['doctor', 'users.view', false],
            'doctor cannot read audit logs' => ['doctor', 'audit_logs.view', false],
            'nurse records notes' => ['nurse', 'medical_records.create', true],
            'nurse cannot prescribe' => ['nurse', 'prescriptions.create', false],
            'receptionist books appointments' => ['receptionist', 'appointments.create', true],
            'receptionist raises invoices' => ['receptionist', 'billing.create', true],
            'receptionist cannot read medical records' => ['receptionist', 'medical_records.view', false],
            'receptionist cannot refund' => ['receptionist', 'billing.refund', false],
            'pharmacist dispenses' => ['pharmacist', 'prescriptions.dispense', true],
            'pharmacist manages stock' => ['pharmacist', 'pharmacy.update', true],
            'pharmacist cannot read medical records' => ['pharmacist', 'medical_records.view', false],
            'lab technician records results' => ['lab_technician', 'lab_orders.record_results', true],
            'lab technician cannot order labs' => ['lab_technician', 'lab_orders.create', false],
            'accountant refunds' => ['accountant', 'billing.refund', true],
            'accountant exports reports' => ['accountant', 'reports.export', true],
            'accountant cannot read medical records' => ['accountant', 'medical_records.view', false],
            'patient sees own records' => ['patient', 'medical_records.view_own', true],
            'patient books own appointment' => ['patient', 'appointments.create_own', true],
            'patient cannot list all patients' => ['patient', 'patients.view', false],
            'patient cannot see all records' => ['patient', 'medical_records.view', false],
        ];
    }

    #[DataProvider('accessRules')]
    public function test_role_permission_matches_hospital_policy(string $role, string $permission, bool $expected): void
    {
        $user = $this->userWithRole($role);

        $this->assertSame($expected, $user->can($permission));
    }

    public function test_only_super_admin_holds_every_permission(): void
    {
        $this->seedRbac();
        $total = count(app(RbacMatrix::class)->permissions());

        foreach (array_keys(config('rbac.roles')) as $role) {
            $count = count(app(RbacMatrix::class)->permissionsFor($role));
            $this->assertSame($role === 'super_admin', $count === $total, "Role [{$role}] full-access mismatch.");
        }
    }

    public function test_patient_role_only_holds_own_scoped_permissions(): void
    {
        foreach (app(RbacMatrix::class)->permissionsFor('patient') as $permission) {
            $this->assertStringEndsWith('_own', $permission);
        }
    }
}
