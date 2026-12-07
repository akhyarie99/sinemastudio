<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('scenes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->string('title', 200);
            $table->text('narration');
            $table->text('emotion_note')->nullable();
            $table->foreignId('voice_asset_id')->nullable()->constrained('assets')->nullOnDelete();
            $table->unsignedInteger('voice_duration_ms')->nullable();
            $table->string('voice_status', 12)->default('empty');
            $table->text('last_error')->nullable();
            $table->timestamps();

            $table->unique(['project_id', 'position']);
        });

        Schema::create('shots', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('scene_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->string('title', 200);
            $table->text('image_prompt');
            $table->text('image_prompt_en')->nullable();
            $table->text('video_prompt')->nullable();
            $table->foreignId('image_asset_id')->nullable()->constrained('assets')->nullOnDelete();
            $table->foreignId('video_asset_id')->nullable()->constrained('assets')->nullOnDelete();
            $table->foreignId('user_asset_id')->nullable()->constrained('assets')->nullOnDelete();
            $table->string('image_status', 12)->default('empty');
            $table->string('video_status', 12)->default('empty');
            $table->string('camera_effect', 40)->default('zoom_in');
            $table->string('overlay_effect', 40)->default('none');
            $table->unsignedInteger('duration_ms')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();

            $table->unique(['scene_id', 'position']);
            $table->index('scene_id');
        });

        Schema::create('generation_batches', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('status', 12)->default('queued');
            $table->unsignedSmallInteger('gap_seconds')->default(10);
            $table->unsignedInteger('total')->default(0);
            $table->unsignedInteger('done')->default(0);
            $table->unsignedInteger('failed')->default(0);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('generation_batches');
        Schema::dropIfExists('shots');
        Schema::dropIfExists('scenes');
    }
};
