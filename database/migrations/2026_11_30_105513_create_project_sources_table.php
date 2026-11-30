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
        Schema::create('project_sources', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->string('source_type', 50)->index();
            $table->string('label');
            $table->text('source_url')->nullable();
            $table->string('file_path')->nullable();
            $table->string('mime_type', 128)->nullable();
            $table->unsignedBigInteger('file_size')->nullable();
            $table->string('content_hash', 64)->nullable();
            $table->string('fetch_status', 50)->default('pending')->index();
            $table->text('status_message')->nullable();
            $table->longText('raw_excerpt')->nullable();
            $table->json('extracted_payload')->nullable();
            $table->json('security_flags')->nullable();
            $table->boolean('is_selected')->default(true);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('project_sources');
    }
};
