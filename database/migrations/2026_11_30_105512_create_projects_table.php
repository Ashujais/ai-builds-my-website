<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('projects', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('business_name')->nullable();
            $table->string('city')->nullable();
            $table->string('slug')->unique();
            $table->string('status', 40)->default('draft')->index();
            $table->string('theme_key', 64)->default('editorial_warm');
            $table->json('theme_config')->nullable();
            $table->json('verified_profile')->nullable();
            $table->string('generation_mode', 40)->nullable();
            $table->text('last_ai_error')->nullable();
            $table->boolean('search_web')->default(true);
            $table->json('published_snapshot')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('projects');
    }
};
