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
        Schema::create('extracted_facts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_source_id')->nullable()->constrained('project_sources')->nullOnDelete();
            $table->string('fact_key', 64)->index();
            $table->text('fact_value');
            $table->string('normalized_value', 255)->nullable()->index();
            $table->json('structured_value')->nullable();
            $table->string('source_label');
            $table->text('source_quote')->nullable();
            $table->float('confidence')->default(0.85);
            $table->string('status', 40)->default('verified')->index();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('extracted_facts');
    }
};
