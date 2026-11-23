<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Multipart uploads of the S3 endpoint (/storage/v1/s3) in progress: the
 * parts wait on the storage disk (`s3-multipart/<id>/<part number>`) and
 * `parts` remembers their ETag and size, until the upload is completed
 * (the object is then written through the object store), aborted or
 * expired. Never granted to anon / authenticated.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('storage_s3_multipart_uploads')) {
            return;
        }

        Schema::create('storage_s3_multipart_uploads', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->text('bucket_id');
            $table->text('name');
            $table->text('access_key_id');
            $table->text('content_type')->nullable();
            $table->text('cache_control')->nullable();
            $table->jsonb('user_metadata')->nullable();
            $table->jsonb('parts')->default('{}');
            $table->timestampsTz();

            $table->index(['access_key_id']);
            $table->index(['created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('storage_s3_multipart_uploads');
    }
};
