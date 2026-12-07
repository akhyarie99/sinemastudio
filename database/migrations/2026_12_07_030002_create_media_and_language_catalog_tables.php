<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('subtitle_styles', function (Blueprint $table): void {
            $table->id();
            $table->string('slug', 60)->unique();
            $table->string('name', 120);
            $table->string('badge', 60)->nullable();
            $table->text('description');
            $table->json('css');
            $table->json('canvas');
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
        });

        Schema::create('camera_effects', function (Blueprint $table): void {
            $table->id();
            $table->string('slug', 60)->unique();
            $table->string('name', 120);
            $table->json('params');
            $table->timestamps();
        });

        Schema::create('overlay_effects', function (Blueprint $table): void {
            $table->id();
            $table->string('slug', 60)->unique();
            $table->string('name', 120);
            $table->json('params');
            $table->timestamps();
        });

        Schema::create('color_filters', function (Blueprint $table): void {
            $table->id();
            $table->string('slug', 60)->unique();
            $table->string('name', 120);
            $table->json('params');
            $table->timestamps();
        });

        Schema::create('bgm_tracks', function (Blueprint $table): void {
            $table->id();
            $table->string('slug', 60)->unique();
            $table->string('name', 120);
            $table->string('mood', 60);
            $table->json('niche_slugs');
            $table->string('file_path');
            $table->unsignedInteger('duration_sec');
            $table->text('license');
            $table->timestamps();
        });

        Schema::create('languages', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 12)->unique();
            $table->string('name', 80);
            $table->string('native_name', 80);
            $table->string('tts_lang_code', 16);
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('languages');
        Schema::dropIfExists('bgm_tracks');
        Schema::dropIfExists('color_filters');
        Schema::dropIfExists('overlay_effects');
        Schema::dropIfExists('camera_effects');
        Schema::dropIfExists('subtitle_styles');
    }
};
