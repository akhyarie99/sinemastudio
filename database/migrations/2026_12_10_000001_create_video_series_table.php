<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('video_series', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('niche_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('visual_style_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('voice_id')->nullable()->constrained()->nullOnDelete();
            $table->string('title', 200);
            $table->text('topic');
            $table->json('source_angles')->nullable();
            $table->string('language_code', 8)->default('id');
            $table->string('aspect_ratio', 8)->default('16:9');
            $table->unsignedSmallInteger('episode_count')->default(5);
            $table->decimal('duration_per_episode', 4, 1)->default(3.0);
            $table->json('character_dna')->nullable();
            $table->unsignedBigInteger('character_ref_asset_id')->nullable();
            $table->json('outline')->nullable();
            $table->string('status', 24)->default('draft');
            $table->timestamps();

            $table->index(['user_id', 'updated_at']);
        });

        Schema::table('projects', function (Blueprint $table): void {
            $table->foreignId('video_series_id')
                ->nullable()
                ->after('user_id')
                ->constrained('video_series')
                ->nullOnDelete();
            $table->unsignedSmallInteger('series_part_number')
                ->nullable()
                ->after('video_series_id');

            $table->index(['video_series_id', 'series_part_number']);
        });
    }

    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table): void {
            $table->dropIndex(['video_series_id', 'series_part_number']);
            $table->dropConstrainedForeignId('video_series_id');
            $table->dropColumn('series_part_number');
        });

        Schema::dropIfExists('video_series');
    }
};
