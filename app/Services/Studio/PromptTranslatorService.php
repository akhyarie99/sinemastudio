<?php

declare(strict_types=1);

namespace App\Services\Studio;

use App\Enums\ApiKeyProvider;
use App\Models\Project;
use App\Models\Shot;
use App\Models\User;
use App\Models\UserApiKey;
use App\Models\VisualStyle;
use App\Providers\Ai\Contracts\TextProvider;
use App\Services\Keys\KeyPool;

final class PromptTranslatorService
{
    public function __construct(
        private readonly KeyPool $keyPool,
        private readonly TextProvider $textProvider,
        private readonly CharacterDnaService $characterDnaService,
    ) {
    }

    public function ensureEnglishPrompt(User $user, Project $project, Shot $shot, string $aspect): string
    {
        if (! empty($shot->image_prompt_en)) {
            return $shot->image_prompt_en;
        }

        $styleSuffix = $project->visualStyle !== null
            ? $project->visualStyle->prompt_suffix
            : 'documentary cinematic photograph, 35mm film look, dramatic lighting, sharp realistic detail, wide cinematic composition';

        $secondaryStyleId = $project->render_settings['secondary_visual_style_id'] ?? null;
        if (is_numeric($secondaryStyleId) && (int) $secondaryStyleId > 0 && (int) $secondaryStyleId !== (int) $project->visual_style_id) {
            $secondary = VisualStyle::query()->find((int) $secondaryStyleId);
            if ($secondary !== null && trim($secondary->prompt_suffix) !== '') {
                $styleSuffix = "Hybrid artistic fusion combining ({$styleSuffix}) WITH ({$secondary->prompt_suffix})";
            }
        }

        $lockBlock = is_array($project->character_dna)
            ? $this->characterDnaService->buildLockBlock($project->character_dna)
            : '';

        $system = 'You are an expert AI image prompt translator and director. '
            .'Translate the Indonesian visual description and character lock into one cohesive, vivid English image generation paragraph. '
            .'Always end with: "no text, no watermark, no logo".';

        $userPrompt = "Visual prompt: {$shot->image_prompt}\n"
            .($lockBlock !== '' ? "Character lock: {$lockBlock}\n" : '')
            ."Visual style: {$styleSuffix}\n"
            ."Aspect ratio: {$aspect}";

        $schema = [
            'type' => 'object',
            'required' => ['prompt_en'],
            'properties' => [
                'prompt_en' => ['type' => 'string'],
            ],
        ];

        $result = $this->keyPool->runWithRotation(
            $user,
            ApiKeyProvider::Gemini,
            fn (UserApiKey $key): array => $this->textProvider->generateJson($system, $userPrompt, $schema, $key),
        );

        $promptEn = trim((string) ($result['prompt_en'] ?? ''));
        if ($promptEn === '') {
            $promptEn = trim("{$shot->image_prompt}, {$styleSuffix}, no text, no watermark, no logo");
        } elseif (! str_contains(strtolower($promptEn), 'no watermark')) {
            $promptEn .= ', no text, no watermark, no logo';
        }

        $shot->forceFill(['image_prompt_en' => $promptEn])->save();

        return $promptEn;
    }
}
