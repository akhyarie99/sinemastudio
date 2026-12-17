<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Asset;
use App\Services\Storage\AssetFilenameResolver;
use App\Services\Studio\AssetService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

final class AssetController extends Controller
{
    public function __construct(
        private readonly AssetService $assetService,
        private readonly AssetFilenameResolver $filenameResolver,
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
        return $this->filenameResolver->resolveFilename($asset);
    }
}
