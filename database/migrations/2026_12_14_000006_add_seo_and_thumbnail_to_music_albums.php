<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('music_albums', function (Blueprint $table): void {
            $table->json('seo_package')->nullable()->after('compiled_chapters');
            $table->foreignId('thumbnail_asset_id')->nullable()->after('seo_package')->constrained('assets')->nullOnDelete();
        });

        Schema::table('music_album_tracks', function (Blueprint $table): void {
            $table->json('seo_package')->nullable()->after('rendered_clip_asset_id');
            $table->foreignId('thumbnail_asset_id')->nullable()->after('seo_package')->constrained('assets')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('music_album_tracks', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('thumbnail_asset_id');
            $table->dropColumn('seo_package');
        });

        Schema::table('music_albums', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('thumbnail_asset_id');
            $table->dropColumn('seo_package');
        });
    }
};
