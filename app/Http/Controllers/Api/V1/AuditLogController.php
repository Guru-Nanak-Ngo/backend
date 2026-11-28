<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\IndexAuditLogRequest;
use App\Http\Resources\AuditLogResource;
use App\Http\Responses\ApiResponse;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;

/**
 * Read-only access to the audit trail. There are deliberately no write endpoints.
 */
class AuditLogController extends Controller
{
    public function index(IndexAuditLogRequest $request): JsonResponse
    {
        Gate::authorize('audit_logs.view');

        $logs = AuditLog::query()
            ->with('user')
            ->when($request->filled('user_id'), fn ($query) => $query->where(
                'user_id',
                User::withTrashed()->where('ulid', $request->string('user_id')->toString())->value('id') ?? 0,
            ))
            ->when($request->filled('event'), fn ($query) => $query->whereIn('event', $request->input('event')))
            ->when($request->filled('subject_type'), fn ($query) => $query
                ->where('auditable_type', $request->string('subject_type')->toString())
                ->where('auditable_id', $request->string('subject_id')->toString()))
            ->when($request->filled('tag'), fn ($query) => $query->whereJsonContains('tags', $request->string('tag')->toString()))
            ->when($request->filled('request_id'), fn ($query) => $query->where('request_id', $request->string('request_id')->toString()))
            ->when($request->filled('from'), fn ($query) => $query->where('created_at', '>=', Carbon::parse($request->input('from'))))
            ->when($request->filled('to'), fn ($query) => $query->where('created_at', '<=', Carbon::parse($request->input('to'))->endOfDay()))
            ->latest('created_at')
            ->latest('id')
            ->paginate($request->integer('per_page', 25));

        return ApiResponse::success(AuditLogResource::collection($logs));
    }

    public function show(AuditLog $auditLog): JsonResponse
    {
        Gate::authorize('audit_logs.view');

        return ApiResponse::success(new AuditLogResource($auditLog->load('user')));
    }
}
