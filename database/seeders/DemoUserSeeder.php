<?php

namespace Database\Seeders;

use App\Enums\UserStatus;
use App\Models\Patient;
use App\Models\User;
use App\Services\AiAgent\AiAgentAccess;
use App\Services\RbacMatrix;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class DemoUserSeeder extends Seeder
{
    /**
     * One demo account per human system role: <role>@gurunanak.test / password.
     * The AI agent gets its service account instead (no usable password; token from settings).
     * Skipped when config('seeding.demo_data') is false (SEED_DEMO_DATA=false).
     */
    public function run(RbacMatrix $matrix): void
    {
        if (! config('seeding.demo_data')) {
            return;
        }

        User::withoutAuditing(fn () => $this->createDemoUsers($matrix));
    }

    private function createDemoUsers(RbacMatrix $matrix): void
    {
        $number = 0;

        foreach ($matrix->roles() as $role => $definition) {
            if ($role === AiAgentAccess::ROLE) {
                continue;
            }

            $number++;

            $user = User::query()->updateOrCreate(
                ['email' => Str::replace('_', '.', $role).'@gurunanak.test'],
                [
                    'name' => $definition['label'],
                    'phone' => sprintf('+9198000000%02d', $number),
                    'employee_no' => $role === 'patient' ? null : sprintf('EMP-%04d', $number),
                    'password' => 'password',
                    'status' => UserStatus::Active,
                ],
            );

            $user->syncRoles([$role]);

            if ($role === 'patient') {
                Patient::withoutAuditing(fn () => Patient::query()->firstOrCreate(
                    ['user_id' => $user->id],
                    [
                        'first_name' => 'Demo', 'last_name' => 'Patient', 'gender' => 'female',
                        'date_of_birth' => '1992-05-17', 'phone' => $user->phone, 'email' => $user->email,
                        'source' => 'patient_app',
                    ],
                ));
            }
        }

        app(AiAgentAccess::class)->account();
    }
}
