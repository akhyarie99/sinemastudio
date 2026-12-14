<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('music_albums', function (Blueprint $table): void {
            $table->unsignedTinyInteger('shots_per_track')->default(4)->after('track_count');
        });
    }

    public function down(): void
    {
        Schema::table('music_albums', function (Blueprint $table): void {
            $table->dropColumn('shots_per_track');
        });
    }
};
