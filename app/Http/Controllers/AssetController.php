<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\AssetKind;
use App\Models\Asset;
use App\Models\Scene;
use App\Services\Studio\AssetService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

final class AssetController extends Controller
{
    public function __construct(
        private readonly AssetService $assetService,
    ) {
    }

    public function url(Asset $asset): JsonResponse
    {
        Gate::authorize('view', $asset);

        return response()->json([
            'uuid' => $asset->uuid,
            'url' => $this->assetService->signedUrl($asset),
            'mime' => $asset->mime,
            'duration_ms' => $asset->duration_ms,
            'archived_to_drive' => $asset->isArchivedToDrive(),
            'drive_web_url' => $asset->drive_web_url,
        ]);
    }

    public function download(Request $request, Asset $asset): SymfonyResponse
    {
        if (! $request->hasValidSignature() && ! $request->hasValidSignature(false)) {
            abort(403);
        }

        Gate::authorize('view', $asset);

        $disk = Storage::disk($asset->disk);
        if (! $disk->exists($asset->path)) {
            if ($asset->isArchivedToDrive() && ! empty($asset->drive_web_url)) {
                return redirect()->away($asset->drive_web_url);
            }

            abort(404);
        }

        $downloadName = $this->resolveDownloadFilename($asset);
        $disposition = $request->boolean('download') ? 'attachment' : 'inline';
        $headers = [
            'Content-Type' => $asset->mime,
            'Cache-Control' => 'private, max-age=300',
            'Content-Disposition' => "{$disposition}; filename=\"{$downloadName}\"",
        ];

        if ($asset->disk === 'local') {
            return response()->file($disk->path($asset->path), $headers);
        }

        return $disk->response($asset->path, $downloadName, $headers);
    }

    private function resolveDownloadFilename(Asset $asset): string
    {
        $ext = strtolower(pathinfo($asset->path, PATHINFO_EXTENSION) ?: 'bin');

        if ($asset->kind === AssetKind::Audio) {
            $asset->loadMissing('project:id,title');
            $scene = Scene::query()->where('voice_asset_id', $asset->id)->first(['id', 'position', 'title']);
            $project = $asset->project;
            $projectTitle = trim((string) ($project !== null ? $project->title : ''));

            $parts = [];
            if ($projectTitle !== '') {
                $parts[] = Str::limit(Str::slug($projectTitle, '_'), 45, '');
            }
            if ($scene !== null) {
                $scenePart = "Adegan_{$scene->position}";
                if (trim($scene->title) !== '') {
                    $scenePart .= '_'.Str::limit(Str::slug($scene->title, '_'), 30, '');
                }
                $parts[] = $scenePart;
            } elseif ($parts !== []) {
                $parts[] = 'VO';
            }

            $joined = trim(implode('_', array_filter($parts)), '_');
            if ($joined !== '') {
                return "{$joined}.{$ext}";
            }
        }

        return basename($asset->path);
    }
}
