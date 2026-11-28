<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\UpdateMyPatientRequest;
use App\Http\Resources\PatientResource;
use App\Http\Responses\ApiResponse;
use App\Models\Patient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * The patient record linked to the signed-in patient-app user.
 */
class MyPatientController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $patient = $this->ownPatient($request);
        if ($patient === null) {
            return $this->notLinked();
        }
        Gate::authorize('view', $patient);

        return ApiResponse::success(new PatientResource($patient));
    }

    public function update(UpdateMyPatientRequest $request): JsonResponse
    {
        $patient = $this->ownPatient($request);
        if ($patient === null) {
            return $this->notLinked();
        }
        Gate::authorize('updateOwn', $patient);

        $patient->update($request->validated());

        return ApiResponse::success(new PatientResource($patient), 'Profile updated.');
    }

    private function ownPatient(Request $request): ?Patient
    {
        return Patient::query()->where('user_id', $request->user()->id)->first();
    }

    private function notLinked(): JsonResponse
    {
        return ApiResponse::error('No patient record is linked to this account.', 404);
    }
}
