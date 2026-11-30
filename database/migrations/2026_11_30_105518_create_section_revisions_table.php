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
        Schema::create('section_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('website_section_id')->constrained('website_sections')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->json('content');
            $table->string('generation_mode', 40);
            $table->text('instruction')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('section_revisions');
    }
};
