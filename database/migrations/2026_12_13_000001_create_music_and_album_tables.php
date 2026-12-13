<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('music_albums', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('title', 160);
            $table->text('theme_idea');
            $table->string('genre', 80)->default('Pop Balada');
            $table->string('language_code', 16)->default('id');
            $table->string('aspect_ratio', 16)->default('16:9');
            $table->unsignedSmallInteger('track_count')->default(5);
            $table->string('visual_style_id', 64)->nullable();
            $table->json('character_dna')->nullable();
            $table->text('character_lock_summary')->nullable();
            $table->json('tracks_outline')->nullable();
            $table->foreignId('compiled_asset_id')->nullable()->constrained('assets')->nullOnDelete();
            $table->json('compiled_chapters')->nullable();
            $table->string('status', 24)->default('draft');
            $table->text('error_message')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
        });

        Schema::create('music_album_tracks', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('music_album_id')->constrained('music_albums')->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->string('title', 120);
            $table->longText('lyrics')->nullable();
            $table->text('mugen_prompt')->nullable();
            $table->text('styles')->nullable();
            $table->boolean('is_instrumental')->default(false);
            $table->json('video_clips')->nullable();
            $table->unsignedBigInteger('selected_music_file_id')->nullable();
            $table->foreignId('rendered_clip_asset_id')->nullable()->constrained('assets')->nullOnDelete();
            $table->string('status', 24)->default('planned');
            $table->timestamps();

            $table->index(['music_album_id', 'position']);
        });

        Schema::create('music_generations', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_id')->nullable()->constrained('projects')->nullOnDelete();
            $table->foreignId('album_track_id')->nullable()->constrained('music_album_tracks')->nullOnDelete();
            $table->string('mode', 16)->default('prompt');
            $table->string('title', 120)->nullable();
            $table->text('prompt')->nullable();
            $table->longText('lyrics')->nullable();
            $table->text('styles')->nullable();
            $table->boolean('is_instrumental')->default(false);
            $table->string('source', 24)->default('manual');
            $table->string('status', 24)->default('queued');
            $table->unsignedTinyInteger('progress')->default(0);
            $table->string('mugen_task_id', 120)->nullable()->unique();
            $table->unsignedInteger('credit_cost')->default(0);
            $table->string('credit_ref', 80)->nullable();
            $table->timestamp('refunded_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->text('error_message')->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->json('moderation_flags')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->index(['status', 'submitted_at']);
            $table->index(['album_track_id']);
        });

        Schema::create('music_files', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('music_generation_id')->constrained('music_generations')->cascadeOnDelete();
            $table->foreignId('asset_id')->nullable()->constrained('assets')->nullOnDelete();
            $table->unsignedTinyInteger('variant')->default(1);
            $table->string('mugen_file_id', 120);
            $table->string('mugen_download_url', 500)->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->timestamp('downloaded_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->index(['music_generation_id', 'variant']);
            $table->unique(['music_generation_id', 'mugen_file_id']);
        });

        Schema::create('music_style_presets', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 80);
            $table->text('styles');
            $table->string('description', 200)->nullable();
            $table->boolean('is_instrumental_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('music_blocklist_terms', function (Blueprint $table): void {
            $table->id();
            $table->string('term', 120);
            $table->string('type', 24)->default('artist');
            $table->string('action', 16)->default('block');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('music_blocklist_terms');
        Schema::dropIfExists('music_style_presets');
        Schema::dropIfExists('music_files');
        Schema::dropIfExists('music_generations');
        Schema::dropIfExists('music_album_tracks');
        Schema::dropIfExists('music_albums');
    }
};
