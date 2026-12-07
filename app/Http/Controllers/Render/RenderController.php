<?php

declare(strict_types=1);

namespace App\Http\Controllers\Render;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\User;
use App\Services\Render\RenderQuotaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class RenderController extends Controller
{
    public function __construct(
        private readonly RenderQuotaService $renderQuotaService,
    ) {
    }

    public function authorizeRender(Request $request): JsonResponse
    {
        /** @var array{project_uuid: string} $validated */
        $validated = $request->validate([
            'project_uuid' => ['required', 'uuid'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $project = Project::query()->where('uuid', $validated['project_uuid'])->firstOrFail();
        Gate::authorize('view', $project);

        $result = $this->renderQuotaService->authorize($user, $project);

        return response()->json($result, $result['allowed'] ? 200 : 402);
    }

    public function completeRender(Request $request): JsonResponse
    {
        /** @var array{authorize_token: string, output_aspect: string, duration_ms: int} $validated */
        $validated = $request->validate([
            'authorize_token' => ['required', 'string'],
            'output_aspect' => ['required', Rule::in(['16:9', '9:16', '1:1', '4:5', '4:3'])],
            'duration_ms' => ['required', 'integer', 'min:0'],
        ]);

        /** @var User $user */
        $user = $request->user();

        $usage = $this->renderQuotaService->complete(
            user: $user,
            authorizeToken: $validated['authorize_token'],
            outputAspect: $validated['output_aspect'],
            durationMs: (int) $validated['duration_ms'],
        );

        $freshUser = $user->fresh();

        return response()->json([
            'message' => 'Render MP4 berhasil dicatat.',
            'usage' => $usage,
            'credit_balance' => $freshUser !== null ? $freshUser->credit_balance : $user->credit_balance,
            'free_left' => $this->renderQuotaService->remainingFreeToday($user),
        ]);
    }

    public function purchaseGuarantee(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('update', $project);

        /** @var User $user */
        $user = $request->user();
        $this->renderQuotaService->purchaseGuarantee($user, $project);

        $freshUser = $user->fresh();

        return response()->json([
            'message' => 'Garansi Render berhasil diaktifkan untuk proyek ini.',
            'credit_balance' => $freshUser !== null ? $freshUser->credit_balance : $user->credit_balance,
            'has_guarantee' => true,
        ]);
    }
}
