<?php

declare(strict_types=1);

namespace App\Http\Controllers\Project;

use App\Enums\ProjectStatus;
use App\Enums\ProjectType;
use App\Http\Controllers\Controller;
use App\Models\MotionStyle;
use App\Models\Niche;
use App\Models\Project;
use App\Models\User;
use App\Models\VisualStyle;
use App\Models\Voice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class ProjectController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $projects = Project::query()
            ->where('user_id', $user->id)
            ->with(['niche:id,slug,name', 'motionStyle:id,slug,name'])
            ->latest('updated_at')
            ->get();

        return response()->json(['projects' => $projects]);
    }

    public function store(Request $request): JsonResponse
    {
        /** @var array{type: string, title?: string|null, niche_slug?: string|null, motion_style_slug?: string|null, topic?: string|null, language_code?: string|null, duration_minutes?: float|null, aspect_ratio?: string|null} $validated */
        $validated = $request->validate([
            'type' => ['required', Rule::in(['video', 'motion'])],
            'title' => ['nullable', 'string', 'max:200'],
            'niche_slug' => ['nullable', 'string', 'max:60'],
            'motion_style_slug' => ['nullable', 'string', 'max:60'],
            'topic' => ['nullable', 'string', 'max:500'],
            'language_code' => ['nullable', 'string', 'max:8'],
            'duration_minutes' => ['nullable', 'numeric', 'min:0.5', 'max:30'],
            'aspect_ratio' => ['nullable', Rule::in(['16:9', '9:16', '1:1', '4:5', '4:3'])],
        ]);

        /** @var User $user */
        $user = $request->user();
        $type = ProjectType::from($validated['type']);

        $niche = ! empty($validated['niche_slug'])
            ? Niche::query()->where('slug', $validated['niche_slug'])->first()
            : null;
        $motionStyle = ! empty($validated['motion_style_slug'])
            ? MotionStyle::query()->where('slug', $validated['motion_style_slug'])->first()
            : ($type === ProjectType::Motion ? MotionStyle::query()->where('slug', 'stickman')->first() : null);

        $defaultStyle = VisualStyle::query()->where('slug', 'sinematik-realistis')->first();
        $defaultVoice = Voice::query()->where('slug', $type === ProjectType::Motion ? 'dimas' : 'bima')->first();

        $topic = trim((string) ($validated['topic'] ?? ''));
        $title = trim((string) ($validated['title'] ?? ''));
        if ($title === '') {
            $title = $topic !== '' ? Str::limit($topic, 80, '') : ($type === ProjectType::Motion ? 'Proyek Motion Baru' : 'Proyek Video Baru');
        }

        $project = Project::query()->create([
            'user_id' => $user->id,
            'type' => $type,
            'title' => $title,
            'niche_id' => $niche?->id,
            'motion_style_id' => $motionStyle?->id,
            'topic' => $topic !== '' ? $topic : null,
            'language_code' => $validated['language_code'] ?? 'id',
            'duration_minutes' => (float) ($validated['duration_minutes'] ?? ($type === ProjectType::Motion ? 1.0 : 5.0)),
            'visual_style_id' => $defaultStyle?->id,
            'voice_id' => $defaultVoice?->id,
            'aspect_ratio' => $validated['aspect_ratio'] ?? ($type === ProjectType::Motion ? '9:16' : '16:9'),
            'status' => ProjectStatus::Draft,
        ]);

        return response()->json([
            'project' => $project->load(['niche', 'motionStyle', 'visualStyle', 'voice']),
        ], 201);
    }

    public function show(Project $project): JsonResponse
    {
        Gate::authorize('view', $project);

        return response()->json([
            'project' => $project->load(['niche', 'motionStyle', 'visualStyle', 'voice', 'motionPlan']),
        ]);
    }

    public function update(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('update', $project);

        /** @var array<string, mixed> $validated */
        $validated = $request->validate([
            'title' => ['sometimes', 'string', 'max:200'],
            'topic' => ['sometimes', 'nullable', 'string', 'max:500'],
            'language_code' => ['sometimes', 'string', 'max:8'],
            'duration_minutes' => ['sometimes', 'numeric', 'min:0.5', 'max:30'],
            'aspect_ratio' => ['sometimes', Rule::in(['16:9', '9:16', '1:1', '4:5', '4:3'])],
            'visual_style_id' => ['sometimes', 'nullable', 'integer', 'exists:visual_styles,id'],
            'voice_id' => ['sometimes', 'nullable', 'integer', 'exists:voices,id'],
            'voice_style_note' => ['sometimes', 'nullable', 'string', 'max:200'],
            'seo' => ['sometimes', 'nullable', 'array'],
            'render_settings' => ['sometimes', 'nullable', 'array'],
        ]);

        $project->fill($validated)->save();

        return response()->json(['project' => $project->fresh()]);
    }

    public function destroy(Project $project): JsonResponse
    {
        Gate::authorize('delete', $project);
        $project->delete();

        return response()->json(['message' => 'Proyek dipindahkan ke tempat sampah (30 hari).']);
    }
}
