<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Steps 10 and 11 (connection `platform`): the administrators of the platform
 * and their console sessions, the settings of the installation (never the
 * `platform_settings` of a project), the limits of a project and its daily
 * usage. Run by `platform:install`, never by `php artisan migrate`.
 */
return new class extends Migration
{
    protected $connection = 'platform';

    public function up(): void
    {
        $schema = Schema::connection('platform');

        $schema->create('platform_users', function (Blueprint $table): void {
            $table->id();
            $table->string('email')->unique();
            $table->string('name');
            $table->string('password');
            // Encrypted with the application key; confirmed once a first code was accepted.
            $table->text('totp_secret')->nullable();
            $table->timestamp('totp_confirmed_at')->nullable();
            // Time step of the last code accepted: a code is never accepted twice.
            $table->unsignedBigInteger('totp_last_counter')->nullable();
            $table->unsignedInteger('failed_attempts')->default(0);
            $table->timestamp('locked_until')->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->timestamp('disabled_at')->nullable();
            $table->timestamps();
        });

        $schema->create('platform_sessions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('platform_user_id')->constrained('platform_users')->cascadeOnDelete();
            // sha256 of the opaque token (the cookie, or the challenge of a login in progress).
            $table->string('hash', 64)->unique();
            // pending_totp: password accepted, second factor awaited; active: signed in.
            $table->string('state', 20);
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 512)->nullable();
            $table->timestamp('reauthenticated_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();
        });

        $schema->create('installation_settings', function (Blueprint $table): void {
            $table->string('key', 100)->primary();
            $table->text('value')->nullable();
            $table->string('updated_by')->nullable();
            $table->timestamps();
        });

        $schema->table('projects', function (Blueprint $table): void {
            // Limits of this project that replace the defaults of the installation (JSON, null: none).
            $table->text('limits')->nullable();
        });

        $schema->create('project_usage_daily', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->date('day');
            $table->unsignedBigInteger('db_bytes')->default(0);
            $table->unsignedBigInteger('storage_bytes')->default(0);
            $table->unsignedBigInteger('api_requests')->default(0);
            $table->unsignedBigInteger('realtime_messages')->default(0);
            $table->unsignedBigInteger('active_users')->default(0);
            $table->unsignedBigInteger('users')->default(0);
            // Limits the usage of the day goes over (JSON list of limit keys).
            $table->text('over_limits')->nullable();
            $table->timestamps();
            $table->unique(['project_id', 'day']);
        });
    }

    public function down(): void
    {
        $schema = Schema::connection('platform');

        $schema->dropIfExists('project_usage_daily');
        $schema->table('projects', function (Blueprint $table): void {
            $table->dropColumn('limits');
        });

        foreach (['installation_settings', 'platform_sessions', 'platform_users'] as $table) {
            $schema->dropIfExists($table);
        }
    }
};
