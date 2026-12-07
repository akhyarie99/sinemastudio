<?php

declare(strict_types=1);

namespace App\Services\Studio;

use App\Models\Project;
use App\Models\Shot;
use Illuminate\Support\Facades\DB;

final class CharacterDnaService
{
    /**
     * Build the standardized CHARACTER LOCK block from DNA form fields.
     *
     * @param  array<string, mixed>  $dna
     */
    public function buildLockBlock(array $dna): string
    {
        $name = trim((string) ($dna['name'] ?? ''));
        $ageGender = trim((string) ($dna['age_gender'] ?? ''));
        $faceHair = trim((string) ($dna['face_hair'] ?? ''));
        $posture = trim((string) ($dna['posture'] ?? ''));
        $clothing = trim((string) ($dna['clothing'] ?? ''));
        $details = trim((string) ($dna['details'] ?? ''));

        $parts = array_filter([
            $name !== '' ? $name : null,
            $ageGender !== '' ? $ageGender : null,
            $faceHair !== '' ? $faceHair : null,
            $posture !== '' ? $posture : null,
            $clothing !== '' ? "mengenakan {$clothing}" : null,
            $details !== '' ? $details : null,
        ]);

        if ($parts === []) {
            return '';
        }

        $summary = implode(', ', $parts);

        return "[CHARACTER LOCK: Karakter utama: {$summary}. Pertahankan wajah dan pakaian identik di seluruh gambar.]";
    }

    /**
     * Save Character DNA on project and idempotently apply/replace CHARACTER LOCK on all shots.
     *
     * @param  array<string, mixed>  $dna
     */
    public function applyToProject(Project $project, array $dna): int
    {
        $lockBlock = $this->buildLockBlock($dna);

        return DB::transaction(function () use ($project, $dna, $lockBlock): int {
            $project->character_dna = $dna;
            $project->save();

            $updatedCount = 0;
            $shots = Shot::query()
                ->whereIn('scene_id', $project->scenes()->pluck('id'))
                ->get();

            foreach ($shots as $shot) {
                $cleanPrompt = $this->stripLockBlock($shot->image_prompt);
                $newPrompt = $lockBlock !== ''
                    ? trim("{$lockBlock} {$cleanPrompt}")
                    : $cleanPrompt;

                if ($newPrompt !== $shot->image_prompt || $shot->image_prompt_en !== null) {
                    $shot->forceFill([
                        'image_prompt' => $newPrompt,
                        'image_prompt_en' => null,
                    ])->save();
                    $updatedCount++;
                }
            }

            return $updatedCount;
        });
    }

    public function stripLockBlock(string $prompt): string
    {
        return trim((string) preg_replace('/^\[CHARACTER LOCK:[^\]]*\]\s*/i', '', trim($prompt)));
    }
}
