<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Studio > Stockage > Accès S3: the access keys of the S3 compatible
 * endpoint (/storage/v1/s3). The secret of a key is never a column: it
 * lives in the vault (App\Services\Storage\VaultS3Credentials::secretName).
 * Not granted to anon / authenticated.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('storage_s3_keys')) {
            return;
        }

        Schema::create('storage_s3_keys', function (Blueprint $table): void {
            $table->id();
            $table->text('access_key_id')->unique();
            $table->text('name');
            // The only buckets the key reaches.
            $table->jsonb('buckets');
            $table->boolean('read_only')->default(true);
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampTz('last_used_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('storage_s3_keys');
    }
};
