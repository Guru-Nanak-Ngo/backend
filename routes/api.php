<?php

use App\Http\Controllers\Api\V1\AppointmentActionController;
use App\Http\Controllers\Api\V1\AppointmentBoardController;
use App\Http\Controllers\Api\V1\AppointmentController;
use App\Http\Controllers\Api\V1\AppointmentFeeController;
use App\Http\Controllers\Api\V1\AppointmentPaymentController;
use App\Http\Controllers\Api\V1\AuditLogController;
use App\Http\Controllers\Api\V1\Auth\AuthController;
use App\Http\Controllers\Api\V1\AvailabilityController;
use App\Http\Controllers\Api\V1\BillController;
use App\Http\Controllers\Api\V1\ConsultationController;
use App\Http\Controllers\Api\V1\DepartmentController;
use App\Http\Controllers\Api\V1\DrugController;
use App\Http\Controllers\Api\V1\LabController;
use App\Http\Controllers\Api\V1\MpesaCallbackController;
use App\Http\Controllers\Api\V1\MyAppointmentController;
use App\Http\Controllers\Api\V1\MyPatientController;
use App\Http\Controllers\Api\V1\PatientController;
use App\Http\Controllers\Api\V1\PatientTagController;
use App\Http\Controllers\Api\V1\PaymentController;
use App\Http\Controllers\Api\V1\PermissionController;
use App\Http\Controllers\Api\V1\PractitionerController;
use App\Http\Controllers\Api\V1\PractitionerScheduleController;
use App\Http\Controllers\Api\V1\PrescriptionController;
use App\Http\Controllers\Api\V1\PublicBookingController;
use App\Http\Controllers\Api\V1\RegistrationController;
use App\Http\Controllers\Api\V1\RoleController;
use App\Http\Controllers\Api\V1\ScheduleExceptionController;
use App\Http\Controllers\Api\V1\SettingsController;
use App\Http\Controllers\Api\V1\TriageController;
use App\Http\Controllers\Api\V1\UserController;
use App\Http\Controllers\Api\V1\UserRoleController;
use App\Http\Controllers\Api\V1\UserStatusController;
use App\Http\Controllers\Api\V1\VisitCheckoutScanController;
use App\Http\Controllers\Api\V1\VisitController;
use App\Http\Middleware\EnsurePublicBookingEnabled;
use App\Http\Responses\ApiResponse;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API v1
|--------------------------------------------------------------------------
| Every route is served under /api/v1 and returns the ApiResponse envelope.
| See docs/README.md for conventions.
*/
Route::prefix('v1')->name('api.v1.')->group(function (): void {
    Route::get('status', fn () => ApiResponse::success([
        'name' => config('app.name'),
        'version' => 'v1',
        'time' => now()->toIso8601String(),
    ]))->name('status');

    /*
    | Public booking page (no login). Rate limited per IP; closed when the
    | "appointments.public_booking_enabled" setting is off.
    */
    Route::prefix('public')->name('public.')->middleware('throttle:public')->controller(PublicBookingController::class)->group(function (): void {
        Route::get('booking-config', 'config')->name('config');

        Route::middleware(EnsurePublicBookingEnabled::class)->group(function (): void {
            Route::get('departments', 'departments')->name('departments');
            Route::get('departments/{slug}/practitioners', 'practitioners')->name('practitioners');
            Route::get('availability', 'availability')->name('availability');
            Route::get('fees/quote', 'feeQuote')->name('fees.quote');
            Route::post('appointments', 'store')->middleware('throttle:public-write')->name('appointments.store');
            Route::post('appointments/lookup', 'lookup')->middleware('throttle:public-write')->name('appointments.lookup');
            Route::get('appointments/{reference}', 'show')->name('appointments.show');
            Route::post('appointments/{reference}/cancel', 'cancel')->middleware('throttle:public-write')->name('appointments.cancel');
            Route::post('appointments/{reference}/reschedule', 'reschedule')->middleware('throttle:public-write')->name('appointments.reschedule');
            Route::post('appointments/{reference}/pay', 'pay')->middleware('throttle:public-write')->name('appointments.pay');
            Route::get('appointments/{reference}/payment-status', 'paymentStatus')->name('appointments.payment-status');
        });
    });

    /*
    | Safaricom Daraja STK callback (secret token in the URL, see settings/mpesa).
    */
    Route::post('payments/mpesa/callback/{token}', MpesaCallbackController::class)->name('payments.mpesa.callback');

    Route::post('auth/login', [AuthController::class, 'login'])
        ->middleware('throttle:login')
        ->name('auth.login');

    Route::middleware(['auth:sanctum', 'throttle:api'])->group(function (): void {
        Route::prefix('auth')->name('auth.')->controller(AuthController::class)->group(function (): void {
            Route::get('me', 'me')->name('me');
            Route::post('logout', 'logout')->name('logout');
            Route::post('logout-all', 'logoutAll')->name('logout-all');
            Route::post('change-password', 'changePassword')->name('change-password');
        });

        Route::apiResource('users', UserController::class);
        Route::patch('users/{user}/status', UserStatusController::class)->name('users.status');
        Route::put('users/{user}/roles', UserRoleController::class)->name('users.roles');

        Route::get('permissions', PermissionController::class)->name('permissions.index');
        Route::get('roles/matrix', [RoleController::class, 'matrix'])->name('roles.matrix');
        Route::get('roles', [RoleController::class, 'index'])->name('roles.index');
        Route::get('roles/{role:name}', [RoleController::class, 'show'])->name('roles.show');
        Route::put('roles/{role:name}/permissions', [RoleController::class, 'updatePermissions'])->name('roles.permissions');

        Route::prefix('registration')->name('registration.')->controller(RegistrationController::class)->group(function (): void {
            Route::get('queue', 'queue')->name('queue');
            Route::post('search', 'search')->name('search');
            Route::post('sha/consent', 'shaConsent')->middleware('throttle:public-write')->name('sha.consent');
            Route::post('sha/verify', 'shaVerify')->middleware('throttle:public-write')->name('sha.verify');
        });
        Route::post('patients/{patient}/register', [RegistrationController::class, 'register'])->name('patients.register');
        Route::post('patients/{patient}/merge', [RegistrationController::class, 'merge'])->name('patients.merge');
        Route::apiResource('patients', PatientController::class);
        Route::get('me/patient', [MyPatientController::class, 'show'])->name('me.patient.show');
        Route::patch('me/patient', [MyPatientController::class, 'update'])->name('me.patient.update');

        Route::apiResource('departments', DepartmentController::class);
        Route::apiResource('practitioners', PractitionerController::class)->except('destroy');
        Route::get('practitioners/{practitioner}/schedules', [PractitionerScheduleController::class, 'index'])->name('practitioners.schedules.index');
        Route::post('practitioners/{practitioner}/schedules', [PractitionerScheduleController::class, 'store'])->name('practitioners.schedules.store');
        Route::put('schedules/{schedule}', [PractitionerScheduleController::class, 'update'])->name('schedules.update');
        Route::delete('schedules/{schedule}', [PractitionerScheduleController::class, 'destroy'])->name('schedules.destroy');
        Route::apiResource('schedule-exceptions', ScheduleExceptionController::class)->only(['index', 'store', 'destroy']);
        Route::get('availability', AvailabilityController::class)->name('availability');

        Route::get('bills', [BillController::class, 'index'])->name('bills.index');
        Route::get('bills/{bill}', [BillController::class, 'show'])->name('bills.show');
        Route::get('visits/{visit}/bill', [BillController::class, 'forVisit'])->name('visits.bill');
        Route::post('bills/{bill}/payments/mpesa', [BillController::class, 'mpesa'])->name('bills.payments.mpesa');
        Route::post('bills/{bill}/payments/cash', [BillController::class, 'cash'])->name('bills.payments.cash');
        Route::post('bills/{bill}/payments/waive', [BillController::class, 'waive'])->name('bills.payments.waive');
        Route::get('me/bills', [BillController::class, 'mine'])->name('me.bills');
        Route::post('visits/{visit}/prescriptions', [PrescriptionController::class, 'store'])->name('visits.prescriptions.store');
        Route::get('visits/{visit}/prescriptions', [PrescriptionController::class, 'forVisit'])->name('visits.prescriptions.index');
        Route::get('patients/{patient}/prescriptions', [PrescriptionController::class, 'forPatient'])->name('patients.prescriptions');
        Route::get('consultations/{consultation}/prescription-draft', [PrescriptionController::class, 'draftFromConsultation'])->name('consultations.prescription-draft');
        Route::get('me/prescriptions', [PrescriptionController::class, 'mine'])->name('me.prescriptions');
        Route::get('prescriptions', [PrescriptionController::class, 'index'])->name('prescriptions.index');
        Route::get('prescriptions/{prescription}', [PrescriptionController::class, 'show'])->name('prescriptions.show');
        Route::post('prescriptions/{prescription}/charge', [PrescriptionController::class, 'charge'])->name('prescriptions.charge');
        Route::post('prescriptions/{prescription}/dispense', [PrescriptionController::class, 'dispense'])->name('prescriptions.dispense');
        Route::post('prescriptions/{prescription}/cancel', [PrescriptionController::class, 'cancel'])->name('prescriptions.cancel');
        Route::get('drugs', [DrugController::class, 'index'])->name('drugs.index');
        Route::post('drugs', [DrugController::class, 'store'])->name('drugs.store');
        Route::get('drugs/{drug}', [DrugController::class, 'show'])->name('drugs.show');
        Route::patch('drugs/{drug}', [DrugController::class, 'update'])->name('drugs.update');
        Route::post('drugs/{drug}/stock', [DrugController::class, 'adjustStock'])->name('drugs.stock');
        Route::get('drugs/{drug}/movements', [DrugController::class, 'movements'])->name('drugs.movements');
        Route::get('lab-tests', [LabController::class, 'tests'])->name('lab-tests.index');
        Route::post('visits/{visit}/lab-orders', [LabController::class, 'store'])->name('visits.lab-orders.store');
        Route::get('visits/{visit}/lab-orders', [LabController::class, 'forVisit'])->name('visits.lab-orders.index');
        Route::get('patients/{patient}/lab-orders', [LabController::class, 'forPatient'])->name('patients.lab-orders');
        Route::get('me/lab-results', [LabController::class, 'mine'])->name('me.lab-results');
        Route::post('lab/scan', [LabController::class, 'scan'])->middleware('throttle:tag-scan')->name('lab.scan');
        Route::get('lab-orders', [LabController::class, 'index'])->name('lab-orders.index');
        Route::get('lab-orders/{labOrder}', [LabController::class, 'show'])->name('lab-orders.show');
        Route::post('lab-orders/{labOrder}/collect', [LabController::class, 'collect'])->name('lab-orders.collect');
        Route::post('lab-orders/{labOrder}/cancel', [LabController::class, 'cancel'])->name('lab-orders.cancel');
        Route::post('lab-order-items/{labOrderItem}/results', [LabController::class, 'results'])->name('lab-order-items.results');
        Route::get('consultations/active', [ConsultationController::class, 'active'])->name('consultations.active');
        Route::get('appointments/{appointment}/consultation', [ConsultationController::class, 'forAppointment'])->name('appointments.consultation');
        Route::prefix('consultations/{consultation}')->name('consultations.')->controller(ConsultationController::class)->group(function (): void {
            Route::get('/', 'show')->name('show');
            Route::post('consent', 'consent')->name('consent');
            Route::post('audio', 'audio')->middleware('throttle:consultation-audio')->name('audio');
            Route::post('transcript', 'transcript')->name('transcript');
            Route::post('pause', 'pause')->name('pause');
            Route::post('resume', 'resume')->name('resume');
            Route::post('stop', 'stop')->name('stop');
            Route::post('draft', 'draft')->name('draft');
            Route::patch('notes', 'updateNotes')->name('notes');
            Route::post('sign', 'sign')->name('sign');
        });
        Route::get('patients/{patient}/consultations', [ConsultationController::class, 'forPatient'])->name('patients.consultations');
        Route::get('appointments/doctor-queue', [TriageController::class, 'doctorQueue'])->name('appointments.doctor-queue');
        Route::get('triage/queue', [TriageController::class, 'queue'])->name('triage.queue');
        Route::get('visits/{visit}/vitals', [TriageController::class, 'index'])->name('visits.vitals.index');
        Route::post('visits/{visit}/vitals', [TriageController::class, 'record'])->name('visits.vitals.store');
        Route::post('visits/{visit}/triage', [TriageController::class, 'complete'])->name('visits.triage');
        Route::get('patients/{patient}/vitals', [TriageController::class, 'forPatient'])->name('patients.vitals');
        Route::get('appointments/board', [AppointmentBoardController::class, 'board'])->name('appointments.board');
        Route::get('appointments/stats', [AppointmentBoardController::class, 'stats'])->name('appointments.stats');
        Route::apiResource('appointments', AppointmentController::class)->except('destroy');
        Route::prefix('appointments/{appointment}')->name('appointments.')->controller(AppointmentActionController::class)->group(function (): void {
            Route::post('approve', 'approve')->name('approve');
            Route::post('reject', 'reject')->name('reject');
            Route::post('cancel', 'cancel')->name('cancel');
            Route::post('reschedule', 'reschedule')->name('reschedule');
            Route::post('check-in', 'checkIn')->name('check-in');
            Route::post('start', 'start')->name('start');
            Route::post('complete', 'complete')->name('complete');
            Route::post('no-show', 'noShow')->name('no-show');
        });
        Route::prefix('appointments/{appointment}/payments')->name('appointments.payments.')->controller(AppointmentPaymentController::class)->group(function (): void {
            Route::post('mpesa', 'mpesa')->name('mpesa');
            Route::post('cash', 'cash')->name('cash');
            Route::post('waive', 'waive')->name('waive');
        });
        Route::get('payments', [PaymentController::class, 'index'])->name('payments.index');
        Route::get('payments/{payment}', [PaymentController::class, 'show'])->name('payments.show');
        Route::post('payments/{payment}/query', [PaymentController::class, 'query'])->name('payments.query');

        Route::get('me/appointments', [MyAppointmentController::class, 'index'])->name('me.appointments.index');
        Route::post('me/appointments', [MyAppointmentController::class, 'store'])->name('me.appointments.store');
        Route::post('me/appointments/{appointment}/cancel', [MyAppointmentController::class, 'cancel'])->name('me.appointments.cancel');
        Route::post('me/appointments/{appointment}/reschedule', [MyAppointmentController::class, 'reschedule'])->name('me.appointments.reschedule');

        Route::get('appointment-fees/quote', [AppointmentFeeController::class, 'quote'])->name('appointment-fees.quote');
        Route::apiResource('appointment-fees', AppointmentFeeController::class)->except('show');

        Route::post('visits/checkout/scan', VisitCheckoutScanController::class)->middleware('throttle:tag-scan')->name('visits.checkout.scan');
        Route::get('patients/{patient}/visits', [VisitController::class, 'forPatient'])->name('patients.visits');
        Route::apiResource('visits', VisitController::class)->except('destroy');
        Route::post('visits/{visit}/checkout', [VisitController::class, 'checkout'])->name('visits.checkout');

        Route::prefix('tags')->name('tags.')->controller(PatientTagController::class)->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->name('store');
            Route::post('batch', 'batch')->name('batch');
            Route::post('pair', 'pair')->name('pair');
            Route::post('scan', 'scan')->middleware('throttle:tag-scan')->name('scan');
            Route::get('{tag}', 'show')->name('show');
            Route::patch('{tag}', 'update')->name('update');
            Route::post('{tag}/release', 'release')->name('release');
            Route::post('{tag}/lost', 'lost')->name('lost');
            Route::post('{tag}/retire', 'retire')->name('retire');
        });

        Route::prefix('settings')->name('settings.')->controller(SettingsController::class)->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::post('mpesa/test', 'testMpesa')->name('mpesa.test');
            Route::post('mpesa/rotate-callback-token', 'rotateMpesaCallbackToken')->name('mpesa.rotate');
            Route::post('ai/test-claude', 'testClaude')->name('ai.test-claude');
            Route::post('ai/test-speech', 'testSpeech')->name('ai.test-speech');
            Route::get('ai-agent/token', 'aiAgentToken')->name('ai-agent.token');
            Route::post('ai-agent/token', 'generateAiAgentToken')->name('ai-agent.token.generate');
            Route::delete('ai-agent/token', 'revokeAiAgentToken')->name('ai-agent.token.revoke');
            Route::get('{group}', 'show')->name('show');
            Route::put('{group}', 'update')->name('update');
        });

        Route::get('audit-logs', [AuditLogController::class, 'index'])->name('audit-logs.index');
        Route::get('audit-logs/{auditLog}', [AuditLogController::class, 'show'])->name('audit-logs.show');
    });
});
