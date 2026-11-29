<?php

namespace App\Providers;

use App\Models\Appointment;
use App\Models\AppointmentFee;
use App\Models\AuditLog;
use App\Models\Bill;
use App\Models\Consultation;
use App\Models\Department;
use App\Models\Drug;
use App\Models\LabOrder;
use App\Models\Patient;
use App\Models\PatientTag;
use App\Models\Payment;
use App\Models\Practitioner;
use App\Models\PractitionerSchedule;
use App\Models\Prescription;
use App\Models\PrescriptionItem;
use App\Models\ScheduleException;
use App\Models\User;
use App\Models\Visit;
use App\Models\VitalSign;
use App\Policies\RolePolicy;
use App\Services\AiAgent\AiAgentAccess;
use App\Services\RbacMatrix;
use App\Services\Sha\MockShaGateway;
use App\Services\Sha\ShaGateway;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(RbacMatrix::class);

        $this->app->bind(ShaGateway::class, fn () => match (config('services.sha.driver')) {
            'mock' => $this->app->make(MockShaGateway::class),
            default => throw new \InvalidArgumentException('Unknown SHA driver ['.config('services.sha.driver').'].'),
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Sanctum::authenticateAccessTokensUsing(AiAgentAccess::validate(...));

        Gate::before(fn ($user) => $user->hasRole(app(RbacMatrix::class)->superAdminRole()) ? true : null);
        Gate::policy(Role::class, RolePolicy::class);

        Relation::enforceMorphMap([
            'user' => User::class,
            'audit_log' => AuditLog::class,
            'patient' => Patient::class,
            'appointment' => Appointment::class,
            'appointment_fee' => AppointmentFee::class,
            'payment' => Payment::class,
            'visit' => Visit::class,
            'vital_sign' => VitalSign::class,
            'consultation' => Consultation::class,
            'lab_order' => LabOrder::class,
            'drug' => Drug::class,
            'bill' => Bill::class,
            'prescription' => Prescription::class,
            'prescription_item' => PrescriptionItem::class,
            'patient_tag' => PatientTag::class,
            'department' => Department::class,
            'practitioner' => Practitioner::class,
            'practitioner_schedule' => PractitionerSchedule::class,
            'schedule_exception' => ScheduleException::class,
            'role' => Role::class,
            'permission' => Permission::class,
        ]);

        Password::defaults(fn () => $this->app->isProduction()
            ? Password::min(10)->letters()->mixedCase()->numbers()->symbols()->uncompromised()
            : Password::min(8)->letters()->numbers());

        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(5)->by(
            Str::lower((string) $request->input('email')).'|'.$request->ip()
        ));

        RateLimiter::for('public', fn (Request $request) => Limit::perMinute(60)->by('public|'.$request->ip()));

        RateLimiter::for('public-write', fn (Request $request) => Limit::perMinute(10)->by('public-write|'.$request->ip()));

        RateLimiter::for('tag-scan', fn (Request $request) => Limit::perMinute(120)->by('tag-scan|'.($request->user()?->getAuthIdentifier() ?: $request->ip())));

        RateLimiter::for('consultation-audio', fn (Request $request) => Limit::perMinute(240)->by('consultation-audio|'.($request->user()?->getAuthIdentifier() ?: $request->ip())));

        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(120)->by(
            $request->user()?->getAuthIdentifier() ?: $request->ip()
        ));
    }
}
