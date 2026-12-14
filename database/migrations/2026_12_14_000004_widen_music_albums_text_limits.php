<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('music_albums', function (Blueprint $table): void {
            $table->string('title', 200)->change();
            $table->string('genre', 255)->default('Pop Balada')->change();
        });
    }

    public function down(): void
    {
        Schema::table('music_albums', function (Blueprint $table): void {
            $table->string('title', 160)->change();
            $table->string('genre', 80)->default('Pop Balada')->change();
        });
    }
};
