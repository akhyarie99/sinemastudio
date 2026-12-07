<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\GenerationJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

final class JobStatusController extends Controller
{
    public function show(GenerationJob $job): JsonResponse
    {
        Gate::authorize('view', $job);

        return response()->json([
            'uuid' => $job->uuid,
            'type' => $job->type->value,
            'status' => $job->status->value,
            'result' => $job->result,
            'error_code' => $job->error_code,
            'error_message' => $job->error_message,
            'finished_at' => $job->finished_at?->toIso8601String(),
        ]);
    }
}
