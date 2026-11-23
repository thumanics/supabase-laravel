<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The suspension reason is free text of up to 500 characters (platform API).
 */
return new class extends Migration
{
    protected $connection = 'platform';

    public function up(): void
    {
        Schema::connection('platform')->table('projects', function (Blueprint $table): void {
            $table->text('suspension_reason')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::connection('platform')->table('projects', function (Blueprint $table): void {
            $table->string('suspension_reason')->nullable()->change();
        });
    }
};
