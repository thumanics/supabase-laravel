<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * API keys of the projects (connection `platform`): publishable keys for the
 * clients, secret keys for server to server calls. Only the sha256 of a key
 * is stored. Run by `platform:install`, never by `php artisan migrate`.
 */
return new class extends Migration
{
    protected $connection = 'platform';

    public function up(): void
    {
        Schema::connection('platform')->create('project_api_keys', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('kind', 20);
            $table->string('name');
            $table->string('prefix', 32)->unique();
            $table->string('hash', 64);
            $table->timestampTz('last_used_at')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['project_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::connection('platform')->dropIfExists('project_api_keys');
    }
};
