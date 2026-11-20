<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use SupabaseLaravel\Rls\Facades\Rls;

/**
 * SYSCOHADA accounting (Studio > Comptabilité): chart of accounts, journals,
 * fiscal years and monthly periods, entries and their lines.
 *
 * Guarantees held by the database, not only by the application:
 * - amounts are integer minor units (bigint, never negative, a line is a debit
 *   OR a credit);
 * - every entry balances, per currency: a DEFERRED constraint trigger checks it
 *   at commit (an entry and its lines are written in one transaction);
 * - a validated entry, and its lines, can no longer be updated or deleted (a
 *   mistake is corrected by a reversing entry, `reverses_entry_id`);
 * - a validated entry has a piece number, unique per journal and fiscal year
 *   (`accounting_sequences` is the counter, locked while it is incremented);
 * - an entry cannot be inserted in a closed period;
 * - one entry per (source_type, source_id, source_kind): a payment or a module
 *   record is booked once.
 *
 * Free text columns are `text` (no varchar(n): on a SQL_ASCII database n counts
 * bytes and accented French would overflow). The tables are internal: no grant
 * to anon / authenticated, only the connection role and service_role.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accounting_settings', function (Blueprint $table): void {
            $table->string('key', 64)->primary();
            $table->text('value')->nullable();
            $table->timestamps();
        });

        Schema::create('accounting_accounts', function (Blueprint $table): void {
            $table->id();
            $table->string('number', 12)->unique();
            $table->text('label');
            $table->text('label_en')->nullable();
            $table->text('label_pt')->nullable();
            $table->unsignedSmallInteger('class');
            $table->string('type', 16);
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->index('class');
        });

        Schema::create('accounting_journals', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 8)->unique();
            $table->text('label');
            $table->string('type', 16);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('accounting_fiscal_years', function (Blueprint $table): void {
            $table->id();
            $table->unsignedSmallInteger('year');
            $table->date('starts_on')->unique();
            $table->date('ends_on');
            $table->timestamps();
        });

        Schema::create('accounting_periods', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('fiscal_year_id')->constrained('accounting_fiscal_years')->cascadeOnDelete();
            $table->unsignedSmallInteger('number');
            $table->date('starts_on');
            $table->date('ends_on');
            $table->timestamp('closed_at')->nullable();
            $table->unsignedBigInteger('closed_by')->nullable();
            $table->timestamps();

            $table->unique(['fiscal_year_id', 'number']);
            $table->index(['starts_on', 'ends_on']);
        });

        Schema::create('accounting_sequences', function (Blueprint $table): void {
            $table->foreignId('journal_id')->constrained('accounting_journals');
            $table->foreignId('fiscal_year_id')->constrained('accounting_fiscal_years');
            $table->unsignedBigInteger('last_number')->default(0);
            $table->timestamps();

            $table->primary(['journal_id', 'fiscal_year_id']);
        });

        Schema::create('accounting_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('journal_id')->constrained('accounting_journals');
            $table->foreignId('fiscal_year_id')->constrained('accounting_fiscal_years');
            $table->unsignedBigInteger('number')->nullable();
            $table->date('entry_date');
            $table->text('label');
            $table->text('piece_ref')->nullable();
            $table->string('currency', 3);
            $table->string('status', 10)->default('draft');
            $table->string('source_type', 40)->nullable();
            $table->string('source_id', 64)->nullable();
            $table->string('source_kind', 16)->nullable();
            $table->foreignId('reverses_entry_id')->nullable()->constrained('accounting_entries');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('validated_by')->nullable();
            $table->timestamp('validated_at')->nullable();
            $table->timestamps();

            $table->unique(['journal_id', 'fiscal_year_id', 'number']);
            $table->index(['entry_date', 'id']);
            $table->index(['status', 'entry_date']);
        });

        Schema::create('accounting_entry_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('entry_id')->constrained('accounting_entries')->cascadeOnDelete();
            $table->unsignedSmallInteger('line_no');
            $table->foreignId('account_id')->constrained('accounting_accounts');
            $table->text('label')->nullable();
            $table->unsignedBigInteger('debit')->default(0);
            $table->unsignedBigInteger('credit')->default(0);
            $table->string('currency', 3);
            $table->text('third_party')->nullable();

            $table->index(['entry_id', 'line_no']);
            $table->index('account_id');
        });

        Schema::create('accounting_module_rules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('module_id')->constrained('modules')->cascadeOnDelete();
            $table->text('name');
            $table->text('config');
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->index('module_id');
        });

        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            return;
        }

        $this->constraints();
        $this->triggers();
        $this->rowLevelSecurity();
    }

    public function down(): void
    {
        Schema::dropIfExists('accounting_module_rules');
        Schema::dropIfExists('accounting_entry_lines');
        Schema::dropIfExists('accounting_entries');
        Schema::dropIfExists('accounting_sequences');
        Schema::dropIfExists('accounting_periods');
        Schema::dropIfExists('accounting_fiscal_years');
        Schema::dropIfExists('accounting_journals');
        Schema::dropIfExists('accounting_accounts');
        Schema::dropIfExists('accounting_settings');

        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            foreach (['accounting_assert_balanced(bigint)', 'accounting_lines_balance_check()', 'accounting_entries_balance_check()', 'accounting_entries_guard()', 'accounting_lines_guard()'] as $function) {
                DB::statement("drop function if exists {$function} cascade");
            }
        }
    }

    private function constraints(): void
    {
        DB::statement("alter table accounting_accounts add constraint accounting_accounts_number_check check (number ~ '^[1-9][0-9]*\$')");
        DB::statement('alter table accounting_accounts add constraint accounting_accounts_class_check check (class between 1 and 9 and class = substr(number, 1, 1)::int)');
        DB::statement("alter table accounting_accounts add constraint accounting_accounts_type_check check (type in ('heading','general','third_party','treasury','expense','revenue'))");
        DB::statement("alter table accounting_journals add constraint accounting_journals_type_check check (type in ('sales','purchases','bank','cash','mobile_money','misc'))");
        DB::statement('alter table accounting_fiscal_years add constraint accounting_fiscal_years_range_check check (ends_on > starts_on)');
        DB::statement('alter table accounting_periods add constraint accounting_periods_range_check check (ends_on >= starts_on)');
        DB::statement("alter table accounting_entries add constraint accounting_entries_status_check check (status in ('draft','validated'))");
        DB::statement("alter table accounting_entries add constraint accounting_entries_number_check check (status = 'draft' or number is not null)");
        DB::statement('alter table accounting_entries add constraint accounting_entries_source_check check ((source_type is null) = (source_id is null) and (source_type is null) = (source_kind is null))');
        DB::statement('create unique index accounting_entries_source_unique on accounting_entries (source_type, source_id, source_kind) where source_type is not null');
        DB::statement('create unique index accounting_entries_reverses_unique on accounting_entries (reverses_entry_id) where reverses_entry_id is not null');
        DB::statement('alter table accounting_entry_lines add constraint accounting_lines_amount_check check (debit >= 0 and credit >= 0 and (debit = 0 or credit = 0) and debit + credit > 0)');
    }

    private function triggers(): void
    {
        DB::unprepared(<<<'SQL'
            -- Per currency, the debits of an entry equal its credits and it has at least two lines.
            create or replace function accounting_assert_balanced(p_entry bigint) returns void
            language plpgsql as $$
            declare
                unbalanced int;
                lines int;
            begin
                if not exists (select 1 from accounting_entries where id = p_entry) then
                    return;
                end if;

                select count(*) into lines from accounting_entry_lines where entry_id = p_entry;
                if lines < 2 then
                    raise exception 'accounting entry % must have at least two lines', p_entry using errcode = '23514';
                end if;

                select count(*) into unbalanced from (
                    select currency from accounting_entry_lines where entry_id = p_entry
                    group by currency having sum(debit) <> sum(credit)
                ) t;
                if unbalanced > 0 then
                    raise exception 'accounting entry % is not balanced', p_entry using errcode = '23514';
                end if;
            end;
            $$;

            create or replace function accounting_lines_balance_check() returns trigger
            language plpgsql as $$
            begin
                if tg_op <> 'INSERT' then
                    perform accounting_assert_balanced(old.entry_id);
                end if;
                if tg_op <> 'DELETE' then
                    perform accounting_assert_balanced(new.entry_id);
                end if;
                return null;
            end;
            $$;

            create or replace function accounting_entries_balance_check() returns trigger
            language plpgsql as $$
            begin
                perform accounting_assert_balanced(new.id);
                return null;
            end;
            $$;

            create constraint trigger accounting_lines_balance
                after insert or update or delete on accounting_entry_lines
                deferrable initially deferred
                for each row execute function accounting_lines_balance_check();

            create constraint trigger accounting_entries_balance
                after insert or update on accounting_entries
                deferrable initially deferred
                for each row execute function accounting_entries_balance_check();

            -- A validated entry is immutable; nothing is written in a closed period.
            create or replace function accounting_entries_guard() returns trigger
            language plpgsql as $$
            begin
                if tg_op = 'INSERT' then
                    if exists (select 1 from accounting_periods where closed_at is not null and new.entry_date between starts_on and ends_on) then
                        raise exception 'the period of % is closed', new.entry_date using errcode = '23514';
                    end if;
                    if new.status = 'validated' then
                        raise exception 'an entry is created as a draft, then validated' using errcode = '23514';
                    end if;
                    return new;
                end if;

                if old.status = 'validated' then
                    raise exception 'a validated accounting entry cannot be changed or deleted (%); reverse it', lower(tg_op) using errcode = '23514';
                end if;

                if tg_op = 'DELETE' then
                    return old;
                end if;

                if new.status = 'validated' and exists (select 1 from accounting_periods where closed_at is not null and new.entry_date between starts_on and ends_on) then
                    raise exception 'the period of % is closed', new.entry_date using errcode = '23514';
                end if;

                return new;
            end;
            $$;

            create trigger accounting_entries_immutable
                before insert or update or delete on accounting_entries
                for each row execute function accounting_entries_guard();

            create or replace function accounting_lines_guard() returns trigger
            language plpgsql as $$
            declare
                locked boolean;
                target bigint;
            begin
                target := case when tg_op = 'INSERT' then new.entry_id else old.entry_id end;
                select status = 'validated' into locked from accounting_entries where id = target;

                if coalesce(locked, false) then
                    raise exception 'the lines of a validated accounting entry cannot be changed' using errcode = '23514';
                end if;

                if tg_op = 'UPDATE' and new.entry_id <> old.entry_id then
                    raise exception 'a line cannot move to another entry' using errcode = '23514';
                end if;

                return case when tg_op = 'DELETE' then old else new end;
            end;
            $$;

            create trigger accounting_lines_immutable
                before insert or update or delete on accounting_entry_lines
                for each row execute function accounting_lines_guard();
        SQL);
    }

    private function rowLevelSecurity(): void
    {
        $tables = [
            'accounting_settings', 'accounting_accounts', 'accounting_journals', 'accounting_fiscal_years', 'accounting_periods',
            'accounting_sequences', 'accounting_entries', 'accounting_entry_lines', 'accounting_module_rules',
        ];

        Rls::assertConnectionRoleKeepsEveryRow($tables, 'the accounting engine');

        foreach ($tables as $table) {
            Rls::enable($table);
            Rls::policy($table, "{$table}_service_role")
                ->for('all')->to((string) config('rls.roles.service', 'service_role'))->usingAndCheck('true')->create();
        }
    }
};
