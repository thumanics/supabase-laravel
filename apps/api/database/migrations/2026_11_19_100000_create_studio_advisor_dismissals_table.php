<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Findings of the Studio advisor that an administrator hid, per rule and
 * object (for example `rls_disabled` + `public.cache`). Additive: nothing
 * else reads this table.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('studio_advisor_dismissals')) {
            return;
        }

        Schema::create('studio_advisor_dismissals', function (Blueprint $table): void {
            $table->id();
            $table->string('rule', 64);
            $table->string('object', 500);
            $table->unsignedBigInteger('dismissed_by')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['rule', 'object']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('studio_advisor_dismissals');
    }
};
