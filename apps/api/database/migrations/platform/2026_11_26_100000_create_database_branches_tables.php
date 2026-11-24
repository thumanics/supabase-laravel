<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Connection `platform`: registry of the database branches of every project
 * (same tables as the migration of the same name of the application, which
 * serves the single mode). Run by `platform:install`. Nothing is done when
 * the registry shares the database of the installation, where the tables
 * already exist.
 */
return new class extends Migration
{
    protected $connection = 'platform';

    public function up(): void
    {
        $schema = Schema::connection('platform');

        if ($schema->hasTable('database_branches')) {
            return;
        }

        $schema->create('database_branches', function (Blueprint $table): void {
            $table->id();
            $table->string('project_ref', 64);
            $table->string('name', 40);
            $table->string('source_database');
            $table->string('db_name', 63)->unique();
            $table->string('db_username', 63);
            $table->text('db_password');
            $table->boolean('with_data')->default(false);
            $table->string('strategy', 20)->nullable();
            $table->string('status', 20);
            $table->string('source_fingerprint', 64)->nullable();
            $table->longText('source_schema')->nullable();
            $table->string('created_by')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('merged_at')->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();

            $table->index(['project_ref', 'status']);
        });

        $schema->getConnection()->statement("create unique index database_branches_project_name_unique on database_branches (project_ref, name) where status <> 'deleted'");

        $schema->create('database_branch_operations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('branch_id')->constrained('database_branches')->cascadeOnDelete();
            $table->string('type', 20);
            $table->string('status', 20);
            $table->text('detail')->nullable();
            $table->text('error')->nullable();
            $table->string('requested_by')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        // Left alone when the registry shares the database of the
        // installation: the tables are those of the application migration.
        if (config('database.connections.platform.database') === config('database.connections.'.config('database.default').'.database')
            && config('database.connections.platform.host') === config('database.connections.'.config('database.default').'.host')) {
            return;
        }

        Schema::connection('platform')->dropIfExists('database_branch_operations');
        Schema::connection('platform')->dropIfExists('database_branches');
    }
};
