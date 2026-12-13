<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use ZipArchive;

final class ExtensionController extends Controller
{
    public function downloadFlowCompanion(Request $request): BinaryFileResponse
    {
        $sourceDir = base_path('chrome-extensions/sinema-flow-companion');
        if (! is_dir($sourceDir)) {
            abort(404, 'Paket extension tidak ditemukan.');
        }

        $tmpZip = tempnam(sys_get_temp_dir(), 'sinema_ext_');
        if ($tmpZip === false) {
            abort(500, 'Gagal menyiapkan arsip extension.');
        }

        $zip = new ZipArchive();
        if ($zip->open($tmpZip, ZipArchive::OVERWRITE) !== true) {
            abort(500, 'Gagal membuat arsip ZIP extension.');
        }

        $originPattern = rtrim($request->getSchemeAndHttpHost(), '/').'/*';

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($sourceDir, RecursiveDirectoryIterator::SKIP_DOTS),
        );

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if (! $file->isFile()) {
                continue;
            }
            $relativePath = str_replace('\\', '/', substr($file->getPathname(), strlen($sourceDir) + 1));

            if ($relativePath === 'manifest.json') {
                $manifestRaw = file_get_contents($file->getPathname());
                $manifest = is_string($manifestRaw) ? json_decode($manifestRaw, true) : null;
                if (is_array($manifest)) {
                    $hostPermissions = array_values(array_unique(array_merge(
                        $manifest['host_permissions'] ?? [],
                        [$originPattern],
                    )));
                    $manifest['host_permissions'] = $hostPermissions;

                    if (isset($manifest['content_scripts'][0]['matches']) && is_array($manifest['content_scripts'][0]['matches'])) {
                        $manifest['content_scripts'][0]['matches'] = array_values(array_unique(array_merge(
                            $manifest['content_scripts'][0]['matches'],
                            [$originPattern],
                        )));
                    }

                    $encoded = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
                    if (is_string($encoded)) {
                        $zip->addFromString("sinema-flow-companion/{$relativePath}", $encoded);

                        continue;
                    }
                }
            }

            $zip->addFile($file->getPathname(), "sinema-flow-companion/{$relativePath}");
        }

        $zip->close();

        return response()->download($tmpZip, 'sinema-flow-companion.zip', [
            'Content-Type' => 'application/zip',
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
        ])->deleteFileAfterSend(true);
    }
}
