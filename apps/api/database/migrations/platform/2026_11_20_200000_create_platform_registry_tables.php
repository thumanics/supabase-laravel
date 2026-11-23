<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Registry of the projects hosted by the installation (connection `platform`,
 * docs/conception-multi-projets.md section 6). Run by `platform:install`,
 * never by `php artisan migrate`.
 */
return new class extends Migration
{
    protected $connection = 'platform';

    public function up(): void
    {
        $schema = Schema::connection('platform');

        $schema->create('organizations', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });

        $schema->create('projects', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->nullable()->constrained('organizations')->nullOnDelete();
            $table->string('ref', 20)->unique();
            $table->string('name');
            $table->string('status', 20)->default('provisioning')->index();
            $table->string('db_host');
            $table->string('db_port', 10)->default('5432');
            $table->string('db_name');
            $table->string('db_username');
            $table->text('db_password')->nullable();
            $table->string('db_read_host')->nullable();
            $table->string('storage_root', 1024)->nullable()->unique();
            $table->string('cache_prefix')->nullable()->unique();
            $table->string('jwt_issuer', 1024)->nullable();
            $table->string('realtime_tenant')->nullable();
            $table->unsignedBigInteger('plan_id')->nullable();
            $table->string('last_migration')->nullable();
            $table->timestampTz('suspended_at')->nullable();
            $table->string('suspension_reason')->nullable();
            $table->timestampTz('purge_after')->nullable();
            $table->timestamps();
        });

        $schema->create('project_domains', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('host')->unique();
            $table->string('kind', 20)->default('platform');
            $table->boolean('is_primary')->default(false);
            $table->timestampTz('verified_at')->nullable();
            $table->timestamps();
        });

        $schema->create('project_origins', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            // cors: a complete origin; stateful: a Sanctum stateful host[:port].
            $table->string('kind', 10)->default('cors');
            $table->string('origin');
            $table->timestamps();
            $table->unique(['project_id', 'kind', 'origin']);
        });

        $schema->create('project_operations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('type', 20);
            $table->string('status', 20)->default('pending');
            $table->string('step')->nullable();
            $table->text('error')->nullable();
            $table->string('requested_by')->nullable();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->timestamps();
            $table->index(['project_id', 'status']);
        });

        $schema->create('project_secrets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('key', 100);
            $table->text('ciphertext');
            $table->timestamps();
            $table->unique(['project_id', 'key']);
        });
    }

    public function down(): void
    {
        $schema = Schema::connection('platform');

        foreach (['project_secrets', 'project_operations', 'project_origins', 'project_domains', 'projects', 'organizations'] as $table) {
            $schema->dropIfExists($table);
        }
    }
};
