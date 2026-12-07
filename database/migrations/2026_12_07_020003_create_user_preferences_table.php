<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('user_preferences', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('dismissed_announcement_version')->default(0);
            $table->boolean('hide_quickguide')->default(false);
            $table->string('default_voice_slug', 40)->nullable();
            $table->string('default_visual_style_slug', 40)->nullable();
            $table->unsignedSmallInteger('default_gap_seconds')->default(10);
            $table->string('default_aspect', 8)->default('16:9');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_preferences');
    }
};
