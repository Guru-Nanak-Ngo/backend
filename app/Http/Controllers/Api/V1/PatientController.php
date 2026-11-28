<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Patients\RegisterPatient;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\IndexPatientRequest;
use App\Http\Requests\Api\V1\StorePatientRequest;
use App\Http\Requests\Api\V1\UpdatePatientRequest;
use App\Http\Resources\PatientResource;
use App\Http\Responses\ApiResponse;
use App\Models\Patient;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class PatientController extends Controller
{
    public function index(IndexPatientRequest $request): JsonResponse
    {
        Gate::authorize('viewAny', Patient::class);

        $patients = Patient::query()
            ->when($request->filled('q'), fn ($query) => $query->search($request->string('q')->trim()->toString()))
            ->when($request->filled('gender'), fn ($query) => $query->where('gender', $request->input('gender')))
            ->when($request->filled('source'), fn ($query) => $query->where('source', $request->input('source')))
            ->orderBy($request->input('sort', 'created_at'), $request->input('direction', 'desc'))
            ->orderBy('id')
            ->paginate($request->integer('per_page', 15));

        return ApiResponse::success(PatientResource::collection($patients));
    }

    public function store(StorePatientRequest $request, RegisterPatient $register): JsonResponse
    {
        Gate::authorize('create', Patient::class);

        if ($request->boolean('complete_registration')) {
            Gate::authorize('patients.register');
        }

        if ($duplicate = $this->findDuplicate($request->validated())) {
            return $this->duplicateResponse($duplicate);
        }

        $data = collect($request->validated())->except(['complete_registration', 'national_id'])->all();

        $patient = Patient::query()->create([
            ...$data,
            'source' => $request->input('source', 'staff'),
            'registered_by' => $request->user()->id,
        ])->refresh();

        if ($request->boolean('complete_registration')) {
            $patient = $register->handle($patient, 'manual', [], $request->user());

            return ApiResponse::created(new PatientResource($patient), "Patient {$patient->patient_no} registered.");
        }

        return ApiResponse::created(new PatientResource($patient), 'Patient record created. Complete registration (KYC) before check-in.');
    }

    public function show(Patient $patient): JsonResponse
    {
        Gate::authorize('view', $patient);

        return ApiResponse::success(new PatientResource($patient->load('coverages')));
    }

    public function update(UpdatePatientRequest $request, Patient $patient): JsonResponse
    {
        Gate::authorize('update', $patient);

        $patient->update($request->validated());

        return ApiResponse::success(new PatientResource($patient), 'Patient updated.');
    }

    public function destroy(Patient $patient): JsonResponse
    {
        Gate::authorize('delete', $patient);

        $patient->delete();

        return ApiResponse::success(null, 'Patient record archived.');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function findDuplicate(array $data): ?Patient
    {
        if (empty($data['date_of_birth'])) {
            return null;
        }

        return Patient::query()->duplicateOf($data['phone'], $data['date_of_birth'], $data['first_name'])->first();
    }

    private function duplicateResponse(Patient $existing): JsonResponse
    {
        return ApiResponse::error(
            'A patient with the same first name, phone and date of birth is already registered.',
            409,
            ['existing_patient_id' => [$existing->ulid], 'existing_patient_no' => [$existing->patient_no]],
        );
    }
}
