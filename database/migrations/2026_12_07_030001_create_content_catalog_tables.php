<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('niches', function (Blueprint $table): void {
            $table->id();
            $table->string('slug', 60)->unique();
            $table->string('name', 120);
            $table->text('description');
            $table->string('icon', 60);
            $table->string('badge', 40)->nullable();
            $table->unsignedSmallInteger('sort')->default(0);
            $table->boolean('is_active')->default(true);
            $table->text('system_prompt');
            $table->json('example_topics');
            $table->timestamps();
        });

        Schema::create('motion_styles', function (Blueprint $table): void {
            $table->id();
            $table->string('slug', 60)->unique();
            $table->string('name', 120);
            $table->string('tagline', 160);
            $table->text('description');
            $table->string('sample_image_path')->nullable();
            $table->string('renderer', 40);
            $table->text('director_prompt');
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
        });

        Schema::create('visual_styles', function (Blueprint $table): void {
            $table->id();
            $table->string('slug', 60)->unique();
            $table->string('name', 120);
            $table->string('icon', 60)->nullable();
            $table->text('description');
            $table->text('prompt_suffix');
            $table->text('thumbnail_suffix');
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
        });

        Schema::create('voices', function (Blueprint $table): void {
            $table->id();
            $table->string('slug', 60)->unique();
            $table->string('display_name', 80);
            $table->string('persona', 120);
            $table->string('category', 120);
            $table->string('gender', 8);
            $table->string('provider', 16)->default('gemini');
            $table->string('provider_voice', 40);
            $table->text('style_prompt');
            $table->string('sample_audio_path')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('voices');
        Schema::dropIfExists('visual_styles');
        Schema::dropIfExists('motion_styles');
        Schema::dropIfExists('niches');
    }
};
