<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('asset_upload_locks', function (Blueprint $table): void {
            $table->unsignedInteger('id')->primary();
        });
        DB::table('asset_upload_locks')->insert(['id' => 1]);
        Schema::create('assets', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('disk', 40);
            $table->string('object_key', 512);
            $table->string('staging_key', 512)->nullable();
            $table->string('original_name');
            $table->string('mime_type', 100);
            $table->bigInteger('size_bytes')->nullable();
            $table->bigInteger('expected_size_bytes');
            $table->enum('type', ['image', 'pdf', 'text', 'audio', 'video', 'archive']);
            $table->enum('status', ['pending', 'validating', 'ready', 'expired', 'rejected', 'deleting', 'deleted'])->default('pending');
            $table->jsonb('metadata')->nullable();
            $table->timestampTz('upload_expires_at');
            $table->timestampTz('storage_cleaned_at')->nullable();
            $table->timestampsTz();
            $table->unique(['disk', 'object_key']);
            $table->index(['user_id', 'status']);
            $table->index(['status', 'upload_expires_at']);
        });
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE assets ADD CONSTRAINT assets_sizes_valid CHECK (expected_size_bytes > 0 AND (size_bytes IS NULL OR size_bytes >= 0))');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('assets');
        Schema::dropIfExists('asset_upload_locks');
    }
};
