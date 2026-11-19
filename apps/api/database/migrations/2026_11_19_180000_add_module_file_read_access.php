<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use SupabaseLaravel\Rls\Facades\Rls;
use SupabaseLaravel\Rls\Schema\PolicyBuilder;

/**
 * Who reads the files of a module record (bucket `module-files`, packages/storage).
 *
 * A `file` field keeps `module-files/<object name>` as text in `module_records.data`. The default storage
 * policies only know the uploader, so another account allowed to see the record could not download the file.
 * Same answer as the chat attachments (add_chat_reactions_and_attachments): one more SELECT policy on
 * `storage_objects`, calling a SECURITY DEFINER helper with a fixed search_path. Writes are untouched: the
 * uploader and the administrators update and delete an object, nobody else, whatever they may do to the
 * record (an overwrite would change the bytes every reader of the record relies on).
 *
 * The check is a lookup in a link table, not a scan of the JSON documents:
 * - module_record_files (record_id, bucket, name) holds one row per `module-files/<name>` found in a field
 *   whose type is `file` in the schema of the module (the exact value, not a substring, a string only);
 * - triggers keep it up to date from the database, so every writer is covered (classic API, offline sync,
 *   /rest/v1): record insert or update (data, deleted_at, module_id) rebuilds the rows of that record, a hard
 *   delete cascades, a soft-deleted record has no row, and a change of the `fields` of a module rebuilds the
 *   rows of its records (a field that stops being a `file` stops sharing);
 * - a link is only a claim made by a record writer: it counts at read time, and only when the object exists
 *   and belongs to the writer of the record (created_by), or when the writer reads, through a module open to
 *   them, another record whose link is itself backed (a reference copied between records). Naming somebody
 *   else's object opens nothing. Judged at read time (not when the link is written) because the upload of a
 *   queued file may land after its record. The reader must then pass the rule of the SELECT policy of
 *   module_records (module enabled, not trashed, managed, open to their role), applied to a backed record;
 * - the link table is internal: RLS on, no grant to anon / authenticated, only the definer functions and the
 *   service role touch it.
 *
 * The column `name` is compared as text, with the exact object name; the JSON is only read (never built) in SQL.
 * Additive, with a backfill of the existing records; reversible.
 */
return new class extends Migration
{
    private const BUCKET = 'module-files';

    private const TABLE = 'module_record_files';

    public function up(): void
    {
        Schema::create(self::TABLE, function (Blueprint $table): void {
            $table->foreignId('record_id')->constrained('module_records')->cascadeOnDelete();
            $table->string('bucket', 63);
            $table->text('name');
            $table->primary(['record_id', 'bucket', 'name']);
            $table->index(['bucket', 'name'], 'module_record_files_object_index');
        });

        if (! $this->isPostgres()) {
            return;
        }

        Rls::assertConnectionRoleKeepsEveryRow([self::TABLE, 'storage_objects'], 'the module record triggers and the storage routes');

        $this->createFunctions();
        $this->backfill();

        Rls::enable(self::TABLE);
        Rls::policy(self::TABLE, 'module_record_files_service_role')
            ->for('all')->to($this->role('service'))->usingAndCheck('true')->create();

        if (Schema::hasTable('storage_objects')) {
            foreach ($this->policies() as $policy) {
                $policy->create();
            }
        }
    }

    public function down(): void
    {
        if ($this->isPostgres()) {
            if (Schema::hasTable('storage_objects')) {
                foreach ($this->policies() as $policy) {
                    Rls::dropPolicy($policy->table(), $policy->name());
                }
            }

            DB::unprepared(<<<'SQL'
                drop trigger if exists module_records_file_links on module_records;
                drop trigger if exists modules_file_links on modules;
                drop function if exists public.module_record_files_sync();
                drop function if exists public.module_files_resync();
                drop function if exists public.can_read_module_file(text, text);
                drop function if exists public.module_file_readable_by(text, text, text);
                drop function if exists public.module_visible_to_user(bigint, text);
                drop function if exists public.user_has_role(text, text);
                drop function if exists public.module_file_names(jsonb, jsonb);
                SQL);
        }

        Schema::dropIfExists(self::TABLE);
    }

    /**
     * @return list<PolicyBuilder>
     */
    private function policies(): array
    {
        return [
            Rls::policy('storage_objects', 'module_files_select_record_reader')
                ->for('select')->to($this->role('authenticated'))
                ->using('bucket_id = '.$this->literal(self::BUCKET).' and public.can_read_module_file(bucket_id, name)'),
        ];
    }

    private function createFunctions(): void
    {
        $authenticated = $this->role('authenticated');
        $service = $this->role('service');
        $bucket = $this->literal(self::BUCKET);
        $prefixLength = strlen(self::BUCKET.'/');
        $table = self::TABLE;
        $userClass = $this->literal(User::class);

        DB::unprepared(<<<SQL
            -- The object names a document references: the value of every field typed `file` in the schema,
            -- when it is a string `module-files/<name>` with a name. Pure, reads nothing but its arguments.
            create or replace function public.module_file_names(p_fields jsonb, p_data jsonb) returns setof text
            language sql immutable set search_path = public, pg_temp as \$\$
                select distinct substr(p_data ->> (f.field ->> 'key'), {$prefixLength} + 1)
                from jsonb_array_elements(case when jsonb_typeof(p_fields) = 'array' then p_fields else '[]'::jsonb end) as f(field)
                where jsonb_typeof(f.field) = 'object'
                  and f.field ->> 'type' = 'file'
                  and jsonb_typeof(f.field -> 'key') = 'string'
                  and jsonb_typeof(p_data -> (f.field ->> 'key')) = 'string'
                  and left(p_data ->> (f.field ->> 'key'), {$prefixLength}) = {$bucket} || '/'
                  and length(p_data ->> (f.field ->> 'key')) > {$prefixLength}
            \$\$;

            create or replace function public.module_record_files_sync() returns trigger
            language plpgsql security definer set search_path = public, pg_temp as \$\$
            begin
                delete from public.{$table} where record_id = new.id;

                if new.deleted_at is null then
                    insert into public.{$table} (record_id, bucket, name)
                    select new.id, {$bucket}, n.name
                    from public.modules m, public.module_file_names(m.fields, new.data) as n(name)
                    where m.id = new.module_id;
                end if;

                return null;
            end;
            \$\$;

            create or replace function public.module_files_resync() returns trigger
            language plpgsql security definer set search_path = public, pg_temp as \$\$
            begin
                delete from public.{$table}
                where record_id in (select r.id from public.module_records r where r.module_id = new.id);

                insert into public.{$table} (record_id, bucket, name)
                select r.id, {$bucket}, n.name
                from public.module_records r, public.module_file_names(new.fields, r.data) as n(name)
                where r.module_id = new.id and r.deleted_at is null;

                return null;
            end;
            \$\$;

            create trigger module_records_file_links
                after insert or update of data, deleted_at, module_id on public.module_records
                for each row execute function public.module_record_files_sync();
            create trigger modules_file_links
                after update of fields on public.modules
                for each row when (old.fields is distinct from new.fields)
                execute function public.module_files_resync();

            create or replace function public.user_has_role(p_uid text, p_role text) returns boolean
            language sql stable security definer set search_path = public, pg_temp as \$\$
                select exists (
                    select 1 from public.model_has_roles mhr join public.roles ro on ro.id = mhr.role_id
                    where mhr.model_type = {$userClass} and mhr.model_id::text = p_uid and ro.name = p_role
                );
            \$\$;

            -- Module::isVisibleTo() and the record guard, for any account (not only the caller): module enabled,
            -- not trashed, managed, open to every role or to one of the account's roles, administrators always.
            create or replace function public.module_visible_to_user(p_module_id bigint, p_uid text) returns boolean
            language sql stable security definer set search_path = public, pg_temp as \$\$
                select p_uid is not null and exists (
                    select 1 from public.modules m
                    where m.id = p_module_id
                      and m.deleted_at is null
                      and m.is_enabled
                      and m.data_source is distinct from 'resource'
                      and (
                        public.user_has_role(p_uid, 'admin')
                        or case jsonb_typeof(m.roles)
                            when 'array' then
                                not exists (select 1 from jsonb_array_elements_text(m.roles) as r(name) where nullif(r.name, '') is not null)
                                or exists (select 1 from jsonb_array_elements_text(m.roles) as r(name) where public.user_has_role(p_uid, r.name))
                            else false
                        end
                      )
                );
            \$\$;

            -- True when account p_uid reads the object through a live record. A link only counts when it is
            -- backed: the object exists and belongs to the writer of that record (created_by), or the writer
            -- reads, through a module open to them, another record that is itself backed (a reference copied
            -- between records). Naming somebody else's object in a record therefore opens nothing.
            create or replace function public.module_file_readable_by(p_bucket text, p_name text, p_uid text) returns boolean
            language sql stable security definer set search_path = public, pg_temp as \$\$
                with recursive backed(record_id, module_id) as (
                    select r.id, r.module_id
                    from public.{$table} l
                    join public.module_records r on r.id = l.record_id and r.deleted_at is null
                    join public.storage_objects o on o.bucket_id = l.bucket and o.name = l.name and o.owner_id = r.created_by::text
                    where l.bucket = p_bucket and l.name = p_name
                    union
                    select r.id, r.module_id
                    from public.{$table} l
                    join public.module_records r on r.id = l.record_id and r.deleted_at is null
                    join backed b on true
                    where l.bucket = p_bucket and l.name = p_name and r.created_by is not null
                      and public.module_visible_to_user(b.module_id, r.created_by::text)
                )
                select p_bucket = {$bucket} and p_uid is not null
                    and exists (select 1 from backed b where public.module_visible_to_user(b.module_id, p_uid));
            \$\$;

            -- Policy helper: the caller (claims) reads the object.
            create or replace function public.can_read_module_file(p_bucket text, p_name text) returns boolean
            language sql stable security definer set search_path = public, pg_temp as \$\$
                select public.module_file_readable_by(p_bucket, p_name, (select auth.uid())::text);
            \$\$;

            revoke all on function public.user_has_role(text, text) from public;
            revoke all on function public.module_visible_to_user(bigint, text) from public;
            revoke all on function public.module_file_readable_by(text, text, text) from public;
            revoke all on function public.can_read_module_file(text, text) from public;
            grant execute on function public.can_read_module_file(text, text) to "{$authenticated}", "{$service}";
            revoke all on function public.module_file_names(jsonb, jsonb) from public;
            revoke all on function public.module_record_files_sync() from public;
            revoke all on function public.module_files_resync() from public;
            SQL);
    }

    private function backfill(): void
    {
        $table = self::TABLE;
        $bucket = $this->literal(self::BUCKET);

        DB::unprepared(<<<SQL
            insert into public.{$table} (record_id, bucket, name)
            select r.id, {$bucket}, n.name
            from public.module_records r
            join public.modules m on m.id = r.module_id
            cross join lateral public.module_file_names(m.fields, r.data) as n(name)
            where r.deleted_at is null
            on conflict do nothing;
            SQL);
    }

    private function literal(string $value): string
    {
        return "'".str_replace("'", "''", $value)."'";
    }

    private function role(string $key): string
    {
        return (string) config("rls.roles.{$key}", $key === 'service' ? 'service_role' : $key);
    }

    private function isPostgres(): bool
    {
        return Schema::getConnection()->getDriverName() === 'pgsql';
    }
};
