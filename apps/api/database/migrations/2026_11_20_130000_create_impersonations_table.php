<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Studio > Voir en tant que: one row per impersonation of an account by an
 * administrator (who, whom, why, from when to when, from which address).
 *
 * The row is the authority: the session only carries its id, and every
 * request checks the row (not ended, not expired). The ids are plain columns
 * with a nullable foreign key, so the history outlives a deleted account.
 * `reason` is `text` (no varchar(n): on a SQL_ASCII database n counts bytes).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('impersonations')) {
            return;
        }

        Schema::create('impersonations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('admin_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reason');
            $table->timestamp('started_at');
            $table->timestamp('expires_at');
            $table->timestamp('ended_at')->nullable();
            $table->string('end_reason', 32)->nullable();
            $table->string('ip', 64)->nullable();
            $table->timestamps();

            $table->index(['user_id', 'started_at']);
            $table->index(['admin_id', 'started_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('impersonations');
    }
};
