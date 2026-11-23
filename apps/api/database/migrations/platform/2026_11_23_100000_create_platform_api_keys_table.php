<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * API keys of the restricted platform management API (/platform/v1). Only the
 * sha256 of a key is stored: the key itself is shown once, at creation.
 */
return new class extends Migration
{
    protected $connection = 'platform';

    public function up(): void
    {
        Schema::connection('platform')->create('platform_api_keys', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('prefix', 20)->unique();
            $table->string('hash', 64);
            $table->timestampTz('last_used_at')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::connection('platform')->dropIfExists('platform_api_keys');
    }
};
