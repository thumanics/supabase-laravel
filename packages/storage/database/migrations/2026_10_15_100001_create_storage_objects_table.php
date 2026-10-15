<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('storage_objects', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('bucket_id', 63);
            $table->text('name');
            $table->text('owner_id')->nullable();
            $table->jsonb('metadata')->nullable();
            $table->jsonb('user_metadata')->nullable();
            $table->uuid('version');
            $table->timestamp('last_accessed_at')->nullable();
            $table->timestamps();

            $table->foreign('bucket_id')->references('id')->on('storage_buckets')->restrictOnDelete();
            $table->unique(['bucket_id', 'name']);
            $table->index('owner_id');
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            // Prefix listing (`name LIKE 'folder/%'`) uses the C collation index.
            DB::statement('CREATE INDEX storage_objects_bucket_name_pattern_index ON storage_objects (bucket_id, name text_pattern_ops)');
        }

        Schema::create('storage_resumable_uploads', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('bucket_id', 63);
            $table->text('object_name');
            $table->text('owner_id');
            $table->unsignedBigInteger('upload_length');
            $table->unsignedBigInteger('upload_offset')->default(0);
            $table->unsignedInteger('parts')->default(0);
            $table->boolean('upsert')->default(false);
            $table->jsonb('metadata')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();

            $table->foreign('bucket_id')->references('id')->on('storage_buckets')->cascadeOnDelete();
            $table->index(['owner_id', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('storage_resumable_uploads');
        Schema::dropIfExists('storage_objects');
    }
};
