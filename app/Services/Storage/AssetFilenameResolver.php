<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Enums\AssetKind;
use App\Enums\AssetSource;
use App\Models\Asset;
use App\Models\MusicAlbum;
use App\Models\MusicAlbumTrack;
use App\Models\MusicFile;
use App\Models\MusicGeneration;
use App\Models\MusicLoopJob;
use App\Models\Project;
use App\Models\Scene;
use App\Models\Shot;
use Illuminate\Support\Str;

/**
 * Resolves consistent, human-readable filenames and Google Drive folder paths
 * for generated music tracks, voice-overs, renders, thumbnails, and looping videos.
 */
final class AssetFilenameResolver
{
    public function resolveFilename(Asset $asset): string
    {
        $ext = strtolower(pathinfo($asset->path, PATHINFO_EXTENSION) ?: 'bin');
        $meta = is_array($asset->meta) ? $asset->meta : [];

        if ($name = $this->resolveMusicFilename($asset, $ext, $meta)) {
            return $name;
        }

        if ($name = $this->resolveLoopFilename($asset, $ext, $meta)) {
            return $name;
        }

        $asset->loadMissing('project:id,title,category,thumbnail_asset_id,character_ref_asset_id');
        $project = $asset->project;
        $projectPart = $project !== null ? $this->cleanPart((string) $project->title, 45) : '';

        if ($asset->kind === AssetKind::Audio) {
            if ($name = $this->resolveSceneAssetFilename($asset, 'voice_asset_id', $projectPart, '_VO', $ext)) {
                return $name;
            }

            if (! empty($meta['title'])) {
                $title = $this->cleanPart((string) $meta['title'], 55);
                $variant = ! empty($meta['variant']) ? '_V'.(int) $meta['variant'] : '';
                if ($title !== '') {
                    return "{$title}{$variant}.{$ext}";
                }
            }

            if ($projectPart !== '') {
                $tag = $asset->source === AssetSource::Tts ? 'VO' : 'Audio';

                return "{$projectPart}_{$tag}.{$ext}";
            }
        }

        if (in_array($asset->kind, [AssetKind::Video, AssetKind::Image, AssetKind::Ref, AssetKind::Render], true)) {
            if ($asset->kind !== AssetKind::Render) {
                $column = $asset->kind === AssetKind::Video ? 'video_asset_id' : 'image_asset_id';
                $suffix = $asset->kind === AssetKind::Image ? '_Visual' : '';
                if ($name = $this->resolveShotAssetFilename($asset, $column, $projectPart, $suffix, $ext)) {
                    return $name;
                }
            }

            if ($project !== null && $projectPart !== '') {
                if ($project->thumbnail_asset_id === $asset->id) {
                    return "{$projectPart}_Thumbnail.{$ext}";
                }
                if ($project->character_ref_asset_id === $asset->id) {
                    return "{$projectPart}_Karakter_Ref.{$ext}";
                }
                if ($asset->kind === AssetKind::Render) {
                    return "{$projectPart}_Final.{$ext}";
                }

                $shortId = substr((string) ($asset->uuid ?: basename($asset->path)), 0, 6);

                return "{$projectPart}_{$asset->kind->value}_{$shortId}.{$ext}";
            }
        }

        if (! empty($meta['title'])) {
            $title = $this->cleanPart((string) $meta['title'], 55);
            if ($title !== '') {
                return "{$title}.{$ext}";
            }
        }

        return basename($asset->path);
    }

    /**
     * @return array{category: ?string, series: ?string, project: ?string}
     */
    public function resolveDriveFolderContext(Asset $asset): array
    {
        $asset->loadMissing(['project.series']);
        if ($asset->project !== null) {
            return [
                'category' => $asset->project->category,
                'series' => $asset->project->series?->title,
                'project' => $asset->project->title,
            ];
        }

        $meta = is_array($asset->meta) ? $asset->meta : [];

        // Album / track assets
        if (! empty($meta['album_uuid'])) {
            $album = MusicAlbum::query()->where('uuid', (string) $meta['album_uuid'])->first(['id', 'title']);
            if ($album !== null) {
                return [
                    'category' => 'Musik & Album',
                    'series' => null,
                    'project' => $album->title,
                ];
            }
        }

        if (! empty($meta['music_generation_uuid'])) {
            $gen = MusicGeneration::query()
                ->with('albumTrack.album:id,title')
                ->where('uuid', (string) $meta['music_generation_uuid'])
                ->first();
            if ($gen !== null) {
                $albumTitle = $gen->albumTrack?->album?->title;
                if (! empty($albumTitle)) {
                    return [
                        'category' => 'Musik & Album',
                        'series' => null,
                        'project' => $albumTitle,
                    ];
                }

                return [
                    'category' => 'Musik Satuan',
                    'series' => null,
                    'project' => $gen->title ?: 'Koleksi Lagu AI',
                ];
            }
        }

        $musicFile = MusicFile::query()
            ->with(['generation.albumTrack.album:id,title'])
            ->where('asset_id', $asset->id)
            ->first();
        if ($musicFile !== null) {
            $gen = $musicFile->generation;
            $albumTitle = $gen?->albumTrack?->album?->title;
            if (! empty($albumTitle)) {
                return [
                    'category' => 'Musik & Album',
                    'series' => null,
                    'project' => $albumTitle,
                ];
            }

            return [
                'category' => 'Musik Satuan',
                'series' => null,
                'project' => $gen?->title ?: 'Koleksi Lagu AI',
            ];
        }

        $albumDirect = MusicAlbum::query()
            ->where('compiled_asset_id', $asset->id)
            ->orWhere('thumbnail_asset_id', $asset->id)
            ->first(['id', 'title']);
        if ($albumDirect !== null) {
            return [
                'category' => 'Musik & Album',
                'series' => null,
                'project' => $albumDirect->title,
            ];
        }

        $trackDirect = MusicAlbumTrack::query()
            ->with('album:id,title')
            ->where('rendered_clip_asset_id', $asset->id)
            ->orWhere('thumbnail_asset_id', $asset->id)
            ->first();
        if ($trackDirect?->album !== null) {
            return [
                'category' => 'Musik & Album',
                'series' => null,
                'project' => $trackDirect->album->title,
            ];
        }

        if (! empty($meta['loop_title']) || MusicLoopJob::query()->where('output_asset_id', $asset->id)->exists()) {
            $loopTitle = (string) ($meta['loop_title'] ?? '');
            if ($loopTitle === '') {
                $loopTitle = (string) (MusicLoopJob::query()->where('output_asset_id', $asset->id)->value('title') ?? 'Video Looping');
            }

            return [
                'category' => 'Studio Looping',
                'series' => null,
                'project' => $loopTitle,
            ];
        }

        return [
            'category' => null,
            'series' => null,
            'project' => 'Umum',
        ];
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function resolveMusicFilename(Asset $asset, string $ext, array $meta): ?string
    {
        $musicFile = MusicFile::query()
            ->with(['generation.albumTrack'])
            ->where('asset_id', $asset->id)
            ->first();

        if ($musicFile !== null) {
            $gen = $musicFile->generation;
            $track = $gen?->albumTrack;
            $variant = $musicFile->variant > 0 ? '_V'.$musicFile->variant : '';

            if ($track !== null) {
                $pos = str_pad((string) max(1, (int) $track->position), 2, '0', STR_PAD_LEFT);
                $title = $this->cleanPart($track->title ?: ($gen?->title ?: 'Track'), 55) ?: 'Track';

                return "{$pos}_{$title}{$variant}.{$ext}";
            }

            $title = $this->cleanPart((string) ($gen?->title ?: ($meta['title'] ?? 'Lagu_AI')), 60) ?: 'Lagu_AI';

            return "{$title}{$variant}.{$ext}";
        }

        if (! empty($meta['music_generation_uuid'])) {
            $gen = MusicGeneration::query()
                ->with('albumTrack')
                ->where('uuid', (string) $meta['music_generation_uuid'])
                ->first();
            $variant = ! empty($meta['variant']) ? '_V'.(int) $meta['variant'] : '';
            if ($gen?->albumTrack !== null) {
                $pos = str_pad((string) max(1, (int) $gen->albumTrack->position), 2, '0', STR_PAD_LEFT);
                $title = $this->cleanPart($gen->albumTrack->title ?: ($gen->title ?: 'Track'), 55) ?: 'Track';

                return "{$pos}_{$title}{$variant}.{$ext}";
            }
            if ($gen !== null) {
                $title = $this->cleanPart($gen->title ?: 'Lagu_AI', 60) ?: 'Lagu_AI';

                return "{$title}{$variant}.{$ext}";
            }
        }

        $track = null;
        if (! empty($meta['track_uuid'])) {
            $track = MusicAlbumTrack::query()->where('uuid', (string) $meta['track_uuid'])->first(['id', 'position', 'title']);
        }
        if ($track === null) {
            $track = MusicAlbumTrack::query()
                ->where('rendered_clip_asset_id', $asset->id)
                ->orWhere('thumbnail_asset_id', $asset->id)
                ->first(['id', 'position', 'title', 'rendered_clip_asset_id', 'thumbnail_asset_id']);
        }

        if ($track !== null) {
            $pos = str_pad((string) max(1, (int) $track->position), 2, '0', STR_PAD_LEFT);
            $title = $this->cleanPart($track->title ?: 'Track', 50) ?: 'Track';

            if (! empty($meta['shot_position'])) {
                $shot = (int) $meta['shot_position'];

                return "{$pos}_{$title}_Shot_{$shot}.{$ext}";
            }
            if ($track->thumbnail_asset_id === $asset->id) {
                return "{$pos}_{$title}_Thumbnail.{$ext}";
            }

            return "{$pos}_{$title}_MV.{$ext}";
        }

        $album = null;
        if (! empty($meta['album_uuid'])) {
            $album = MusicAlbum::query()->where('uuid', (string) $meta['album_uuid'])->first(['id', 'title', 'compiled_asset_id', 'thumbnail_asset_id']);
        }
        if ($album === null) {
            $album = MusicAlbum::query()
                ->where('compiled_asset_id', $asset->id)
                ->orWhere('thumbnail_asset_id', $asset->id)
                ->first(['id', 'title', 'compiled_asset_id', 'thumbnail_asset_id']);
        }

        if ($album !== null) {
            $albumTitle = $this->cleanPart($album->title ?: 'Album', 55) ?: 'Album';
            if ($album->thumbnail_asset_id === $asset->id) {
                return "{$albumTitle}_Thumbnail.{$ext}";
            }

            return "{$albumTitle}_Full_Album.{$ext}";
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function resolveLoopFilename(Asset $asset, string $ext, array $meta): ?string
    {
        $loopJob = null;
        if (! empty($meta['loop_job_uuid'])) {
            $loopJob = MusicLoopJob::query()->where('uuid', (string) $meta['loop_job_uuid'])->first(['id', 'title', 'target_duration_minutes']);
        }
        if ($loopJob === null) {
            $loopJob = MusicLoopJob::query()->where('output_asset_id', $asset->id)->first(['id', 'title', 'target_duration_minutes']);
        }

        $rawTitle = trim((string) ($meta['loop_title'] ?? $loopJob?->title ?? ''));
        if ($rawTitle === '' && $loopJob === null) {
            return null;
        }

        $title = $this->cleanPart($rawTitle !== '' ? $rawTitle : 'Musik_Looping', 55) ?: 'Musik_Looping';
        $mins = (int) ($meta['target_minutes'] ?? $loopJob?->target_duration_minutes ?? 0);
        if ($mins >= 60) {
            $hours = round($mins / 60, 1);
            $hoursStr = rtrim(rtrim(number_format($hours, 1, '.', ''), '0'), '.');

            return "{$title}_Loop_{$hoursStr}Jam.{$ext}";
        }
        if ($mins > 0) {
            return "{$title}_Loop_{$mins}Mnt.{$ext}";
        }

        return "{$title}_Loop.{$ext}";
    }

    private function resolveSceneAssetFilename(
        Asset $asset,
        string $column,
        string $projectPart,
        string $suffix,
        string $ext,
    ): ?string {
        $scene = Scene::query()->where($column, $asset->id)->first(['id', 'position', 'title']);
        if ($scene === null) {
            return null;
        }

        $pos = str_pad((string) max(1, (int) $scene->position), 2, '0', STR_PAD_LEFT);
        $parts = [];
        if ($projectPart !== '') {
            $parts[] = $projectPart;
        }
        $parts[] = "Adegan_{$pos}";
        $sceneTitle = $this->cleanPart((string) $scene->title, 30);
        if ($sceneTitle !== '') {
            $parts[] = $sceneTitle;
        }

        $base = implode('_', $parts).$suffix;

        return "{$base}.{$ext}";
    }

    private function resolveShotAssetFilename(
        Asset $asset,
        string $column,
        string $projectPart,
        string $suffix,
        string $ext,
    ): ?string {
        $shot = Shot::query()
            ->with('scene:id,position,title')
            ->where($column, $asset->id)
            ->first(['id', 'scene_id', 'position', 'title']);
        if ($shot === null) {
            return null;
        }

        $scenePos = str_pad((string) max(1, (int) ($shot->scene?->position ?? 1)), 2, '0', STR_PAD_LEFT);
        $shotPos = str_pad((string) max(1, (int) $shot->position), 2, '0', STR_PAD_LEFT);
        $parts = [];
        if ($projectPart !== '') {
            $parts[] = $projectPart;
        }
        $parts[] = "Adegan_{$scenePos}_Shot_{$shotPos}";
        $shotTitle = $this->cleanPart((string) $shot->title, 28);
        if ($shotTitle !== '') {
            $parts[] = $shotTitle;
        }

        $base = implode('_', $parts).$suffix;

        return "{$base}.{$ext}";
    }

    public function cleanPart(string $text, int $maxLength = 55): string
    {
        $ascii = Str::ascii(trim($text));
        $cleaned = preg_replace('/[^A-Za-z0-9]+/', '_', $ascii) ?? '';
        $trimmed = trim($cleaned, '_');
        if ($trimmed === '') {
            return '';
        }

        $limited = substr($trimmed, 0, max(1, $maxLength));

        return trim($limited, '_');
    }
}
