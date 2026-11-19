<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Studio > Configuration. One row per platform setting an administrator
 * changed from the studio; a key without a row keeps the default of the
 * config files (the .env). `value` is text written by PHP (JSON for a plain
 * setting, an encrypted string for a secret): no JSON is built in SQL, the
 * database may be SQL_ASCII.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('platform_settings')) {
            return;
        }

        Schema::create('platform_settings', function (Blueprint $table): void {
            $table->string('key', 96)->primary();
            $table->text('value')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamp('updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_settings');
    }
};
