<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use SupabaseLaravel\Rls\Facades\Rls;

/**
 * Mobile money payments (Wave, Orange Money, MTN MoMo).
 *
 * - payments: one row per payment. The amount is an integer in the minor unit
 *   of the currency. The idempotency key is unique per user (database
 *   constraint) and `request_hash` fingerprints the body that created it, so a
 *   replay with another body is detected. The number of the payer is never
 *   kept (`phone_masked` only); the tokens the provider hands back (Orange
 *   pay_token and notif_token) live encrypted in `provider_data`.
 * - payment_events: append-only log of every webhook, poll and status change
 *   (an UPDATE is refused by a trigger). No secret, no body, no full number.
 *   `external_id` makes the replay of a provider event idempotent.
 * - Free text columns are `text`, not varchar(n): on a SQL_ASCII database
 *   (PostgreSQL --locale=C) n counts bytes, and accented text near a limit
 *   counted in characters would overflow. The limits are the application's.
 *
 * Row policies: an account reads its own payments; nobody but the server
 * writes (no INSERT/UPDATE/DELETE grant); payment_events is not exposed.
 * RLS is not FORCEd: the connection role (jobs, console, /api) keeps every row.
 */
return new class extends Migration
{
    /** What an account may read of its own payments: never provider_data, request_hash or idempotency_key. */
    private const USER_COLUMNS = [
        'id', 'user_id', 'provider', 'status', 'amount', 'currency', 'description', 'metadata', 'reference',
        'provider_reference', 'provider_status', 'redirect_url', 'phone_masked', 'failure_reason',
        'paid_at', 'last_checked_at', 'created_at', 'updated_at',
    ];

    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('provider', 24);
            $table->string('status', 12)->default('pending');
            $table->unsignedBigInteger('amount');
            $table->string('currency', 3);
            $table->text('description')->nullable();
            $table->text('metadata')->nullable();
            $table->text('idempotency_key');
            $table->string('request_hash', 64);
            $table->string('reference', 24)->unique();
            $table->text('provider_reference')->nullable();
            $table->string('provider_status', 64)->nullable();
            $table->text('provider_data')->nullable();
            $table->text('redirect_url')->nullable();
            $table->string('phone_masked', 32)->nullable();
            $table->text('failure_reason')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'idempotency_key']);
            $table->index(['user_id', 'created_at']);
            $table->index(['status', 'created_at']);
            $table->index(['provider', 'created_at']);
            $table->index(['provider', 'provider_reference']);
        });

        Schema::create('payment_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('payment_id')->nullable()->constrained('payments')->cascadeOnDelete();
            $table->string('provider', 24);
            $table->string('type', 16);
            $table->text('external_id')->nullable();
            $table->string('signature', 16)->nullable();
            $table->string('from_status', 12)->nullable();
            $table->string('to_status', 12)->nullable();
            $table->string('provider_status', 64)->nullable();
            $table->text('note')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['payment_id', 'id']);
            $table->index(['provider', 'type', 'created_at']);
            $table->unique(['provider', 'external_id']);
        });

        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement("alter table payments add constraint payments_status_check check (status in ('pending','succeeded','failed','cancelled','expired','refunding','refunded'))");
        DB::statement('alter table payments add constraint payments_amount_check check (amount > 0)');

        DB::unprepared(<<<'SQL'
            create or replace function payment_events_append_only() returns trigger
            language plpgsql as $$
            begin
                raise exception 'payment_events is append-only';
            end;
            $$;
            create trigger payment_events_no_update before update on payment_events
                for each row execute function payment_events_append_only();
        SQL);

        $tables = ['payments', 'payment_events'];
        Rls::assertConnectionRoleKeepsEveryRow($tables, 'the payment jobs and webhooks');

        Rls::expose('payments', [$this->role('authenticated')], ['select' => self::USER_COLUMNS]);

        foreach ($tables as $table) {
            Rls::enable($table);
            Rls::policy($table, "{$table}_service_role")
                ->for('all')->to($this->role('service'))->usingAndCheck('true')->create();
        }

        Rls::policy('payments', 'payments_select_own')
            ->for('select')->to($this->role('authenticated'))
            ->using('user_id = (select auth.uid())')->create();
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_events');
        Schema::dropIfExists('payments');

        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            DB::statement('drop function if exists payment_events_append_only()');
        }
    }

    private function role(string $key): string
    {
        return (string) config("rls.roles.{$key}", $key === 'service' ? 'service_role' : $key);
    }
};
