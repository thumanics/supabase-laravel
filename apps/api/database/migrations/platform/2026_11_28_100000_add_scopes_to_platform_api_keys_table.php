<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Scopes and optional project restriction of a platform API key. The keys that
 * exist before this migration keep their full power (`*`).
 */
return new class extends Migration
{
    protected $connection = 'platform';

    public function up(): void
    {
        Schema::connection('platform')->table('platform_api_keys', function (Blueprint $table): void {
            $table->json('scopes')->nullable();
            $table->json('project_refs')->nullable();
        });

        DB::connection('platform')->table('platform_api_keys')->update(['scopes' => json_encode(['*'])]);
    }

    public function down(): void
    {
        Schema::connection('platform')->table('platform_api_keys', function (Blueprint $table): void {
            $table->dropColumn(['scopes', 'project_refs']);
        });
    }
};
