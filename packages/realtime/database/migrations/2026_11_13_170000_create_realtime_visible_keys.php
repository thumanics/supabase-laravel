<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * realtime_visible_keys(): which rows of a batch each subscriber may read,
 * for every subscriber in ONE call. For each of them the function takes
 * the role and the claims of that account (as RlsManager::as() does, local
 * to the transaction), reads the table through its row policies and gives
 * the role back. Same idea as realtime.apply_rls() of Supabase Realtime.
 *
 * SECURITY INVOKER: the caller must itself be allowed to take the role, as
 * the listener is; nobody else may execute it. The key values are compared
 * in the type of the key column, so the primary key index is used.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            create or replace function public.realtime_visible_keys(
                target regclass,
                key_column name,
                key_values text[],
                subscribers jsonb,
                as_role name,
                claims_setting text
            ) returns table (subscriber text, visible_key text)
            language plpgsql
            as $function$
            declare
                item record;
                key_type text;
                previous_role text := coalesce(nullif(current_setting('role', true), ''), 'none');
                previous_claims text := coalesce(current_setting(claims_setting, true), '');
            begin
                select format_type(a.atttypid, a.atttypmod) into key_type
                from pg_catalog.pg_attribute a
                where a.attrelid = target and a.attname = key_column and not a.attisdropped;

                if key_type is null then
                    raise exception 'realtime_visible_keys: % has no column %', target, key_column;
                end if;

                for item in select e.key as id, e.value as claims from jsonb_each(subscribers) e loop
                    perform set_config(claims_setting, item.claims::text, true);
                    perform set_config('role', as_role::text, true);

                    return query execute format(
                        'select %L::text, t.%I::text from %s t where t.%I = any($1::%s[])',
                        item.id, key_column, target, key_column, key_type
                    ) using key_values;

                    perform set_config('role', previous_role, true);
                end loop;

                perform set_config('role', previous_role, true);
                perform set_config(claims_setting, previous_claims, true);
            end
            $function$;

            revoke all on function public.realtime_visible_keys(regclass, name, text[], jsonb, name, text) from public;
            SQL);
    }

    public function down(): void
    {
        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            DB::unprepared('drop function if exists public.realtime_visible_keys(regclass, name, text[], jsonb, name, text)');
        }
    }
};
