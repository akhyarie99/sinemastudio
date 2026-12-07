<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('ai_models', function (Blueprint $table): void {
            $table->id();
            $table->string('slug', 60)->unique();
            $table->string('kind', 16);
            $table->string('provider', 24);
            $table->string('provider_model', 120);
            $table->string('label', 120);
            $table->string('note', 160)->nullable();
            $table->unsignedInteger('credit_cost')->default(0);
            $table->unsignedSmallInteger('duration_sec')->nullable();
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->json('params');
            $table->timestamps();
        });

        Schema::create('credit_packages', function (Blueprint $table): void {
            $table->id();
            $table->string('slug', 60)->unique();
            $table->string('name', 120);
            $table->unsignedInteger('credits');
            $table->unsignedInteger('price_idr');
            $table->string('badge', 60)->nullable();
            $table->json('perks');
            $table->unsignedSmallInteger('sort')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('faqs', function (Blueprint $table): void {
            $table->id();
            $table->string('topic', 24);
            $table->string('question', 255);
            $table->text('answer_md');
            $table->unsignedSmallInteger('sort')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('announcements', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('version');
            $table->string('title', 160);
            $table->text('body_md');
            $table->json('cta')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('announcements');
        Schema::dropIfExists('faqs');
        Schema::dropIfExists('credit_packages');
        Schema::dropIfExists('ai_models');
    }
};
