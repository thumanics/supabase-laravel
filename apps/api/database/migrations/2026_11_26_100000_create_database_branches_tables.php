<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Registry of the database branches (Studio > Branches) and of what was done
 * on them. In single mode it lives here, in the database of the installation;
 * in registry mode the same two tables are read from the platform registry
 * (migration of the same name under `platform/`).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('database_branches')) {
            return;
        }

        Schema::create('database_branches', function (Blueprint $table): void {
            $table->id();
            // The installation or the project the branch belongs to: nobody else sees it.
            $table->string('project_ref', 64);
            $table->string('name', 40);
            $table->string('source_database');
            // Derived names, never chosen by a caller.
            $table->string('db_name', 63)->unique();
            $table->string('db_username', 63);
            // Encrypted with the application key.
            $table->text('db_password');
            $table->boolean('with_data')->default(false);
            // template (CREATE DATABASE ... TEMPLATE) or dump (pg_dump / pg_restore).
            $table->string('strategy', 20)->nullable();
            // creating, ready, merging, failed, deleted
            $table->string('status', 20);
            // Hash of the schema of the source when the branch was created (or last merged), and the
            // schema the branch had then: what a diff starts from.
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

        // A name is free again once its branch is deleted.
        DB::statement("create unique index database_branches_project_name_unique on database_branches (project_ref, name) where status <> 'deleted'");

        Schema::create('database_branch_operations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('branch_id')->constrained('database_branches')->cascadeOnDelete();
            // create, merge, delete, prune
            $table->string('type', 20);
            // running, done, failed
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
        Schema::dropIfExists('database_branch_operations');
        Schema::dropIfExists('database_branches');
    }
};
