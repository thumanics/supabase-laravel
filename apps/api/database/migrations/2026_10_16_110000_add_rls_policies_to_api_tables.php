<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use SupabaseLaravel\Rls\Facades\Rls;
use SupabaseLaravel\Rls\Schema\PolicyBuilder;
use SupabaseLaravel\Rls\Support\Sql;

/**
 * Row Level Security, wave 2: module_records and the per-user tables served
 * by the classic /api routes only. Same pattern as wave 1
 * (add_rls_policies_to_rest_tables): the Laravel rules of each controller or
 * Policy, transcribed as PostgreSQL policies `to authenticated`, so that raw
 * SQL under `SET LOCAL ROLE authenticated`, Eloquent under Rls::asUser() and
 * a future /rest/v1 exposure all get the same rows. `anon` gets no policy
 * and no grant (deny by default), `service_role` bypasses RLS, and the
 * connection role owns the tables (RLS is not forced), so /api, jobs and
 * commands keep every row.
 *
 * Inventory (per-user tables, business data) and their rules:
 *
 * - module_records (ModuleRecordController): the rows of a module are read by
 *   every account allowed to open that module (Module::isVisibleTo: enabled,
 *   not trashed, open to every role or listing one of the account's roles,
 *   administrators always) and written when the module allows the action
 *   (Module::allowsAction, config modules.default_actions when unset). A
 *   module backed by an API resource (data_source = 'resource') has no
 *   record endpoint (ModuleRecordController::guard answers 400 to every
 *   call): its rows are closed to everybody. A module whose `roles` is not a
 *   JSON array (unreachable through ModuleRequest, which validates a list)
 *   is closed to everybody but administrators instead of failing the query.
 *   A row is created for oneself: created_by is null or the account itself
 *   (the controller writes the author). Row policies do not know columns,
 *   so `authenticated` may only UPDATE data, deleted_at and updated_at
 *   (config rls.grants.exposed.module_records): module_id, created_by and
 *   created_at are frozen once written. A soft delete is an UPDATE that sets
 *   deleted_at: WITH CHECK requires the `delete` action for a row that ends
 *   up trashed and `edit` otherwise; with `delete` alone, the trashed row
 *   keeps its data: WITH CHECK compares the new document with the stored one
 *   through public.module_record_data_unchanged(), a SECURITY DEFINER
 *   function (a policy may not query its own table: "infinite recursion
 *   detected in policy"), which answers only for rows visible to the caller
 *   so it is no oracle on other modules' data. Soft-deleted rows stay
 *   visible to the policies: the model's SoftDeletes scope hides them, as it
 *   does on /api.
 * - documents (DocumentPolicy): the owner (user_id) reads, updates and deletes
 *   their rows, any account creates its own; no administrator bypass.
 * - temporyfiles (FileUploadController): the owner (user_id) reads their
 *   rows, creates unconfirmed ones, and updates or deletes them while they
 *   are not confirmed (deleteFile and userFiles filter on confirmed = false;
 *   nothing on /api lets a user touch a confirmed upload).
 * - notifications (UserNotificationsController): the recipient reads their
 *   rows and marks them read; `authenticated` may only UPDATE read_at (and
 *   updated_at, written by the query builder), see config rls.grants.exposed.
 *   The rows are written by trusted paths (observers under the service role,
 *   /api, jobs).
 * - activity_log (ActivityLogController): the causer reads their own entries,
 *   administrators read everything; written by the observers under the
 *   service role and by /api.
 * - job_statuses (JobStatusController::indexForUser): the owner reads their
 *   jobs; written by the jobs and /api only.
 * - user_languages (UserLanguageController): the user themself or an
 *   administrator does everything on a user's rows.
 * - otps (benbjurstrom/otpz, hashed codes): the owner (user_id) reads their
 *   own codes, nothing else; the login flow creates, attempts and expires
 *   them on /api, outside any RLS context (CreateOtp, AttemptOtp,
 *   SecondFactorSession).
 * - personal_access_tokens (Sanctum): the owner reads their own tokens
 *   (tokenable = App\Models\User, auth.uid()); they are issued, touched
 *   (last_used_at, otp_verified_at) and revoked by the auth guard and the
 *   /api routes outside any RLS context, or under the service role
 *   (HandleBlockStatusChange through UserObserver).
 *
 * Inventoried and left out, on purpose:
 * - preferences (Helpers::DbDateFormat): global display preferences without
 *   a user column, not per-user data; stays an internal grant.
 * - conversations, messages, conversation_user: the chat is not routed since
 *   phase 0 (Api\ChatController has no route) and is rebuilt in phase 10 on
 *   the platform's bricks; the tables carry no grant for anon/authenticated,
 *   so those roles are already denied (tested). Their policies come with the
 *   phase 10 chat, written against its real queries.
 * - employees: orphan model (no route, no Policy), no grant: denied.
 * - media (spatie/laravel-medialibrary): user photos and document files,
 *   read through the package's own conversions and URLs, with no per-user
 *   column of its own (model_type / model_id point at the owner). It stays
 *   an internal grant until uploads go through packages/storage, where the
 *   storage RLS migration takes over; its policies come with that move.
 * - sessions, cache, jobs, telescope, spatie/permission, settings,
 *   translations: technical tables Laravel writes during a request; they
 *   stay in rls.grants.internal.
 *
 * Design borrowed from Supabase:
 * - https://supabase.com/docs/guides/database/postgres/row-level-security :
 *   one policy per command and per role, auth.uid() wrapped in
 *   `(select ...)` so it is evaluated once per statement;
 * - https://supabase.com/docs/guides/database/postgres/custom-claims-and-role-based-access-control-rbac :
 *   auth.has_role('admin') reads the JWT claims published by the rls
 *   middleware instead of joining the role tables inside the policy;
 * - https://supabase.com/docs/guides/database/postgres/row-level-security#use-security-definer-functions :
 *   a SECURITY DEFINER function, with a pinned search_path and EXECUTE
 *   revoked from public, when a policy needs to look at a table it may not
 *   query directly.
 *
 * Reversible: down() drops exactly these policies and the helper function,
 * disables RLS again and
 * gives the grants back as they were (notifications, activity_log,
 * job_statuses, temporyfiles, user_languages, otps and personal_access_tokens
 * granted whole to anon and authenticated as internal tables; documents not
 * granted).
 *
 * up() refuses to run when the connection role is neither the owner of every
 * table nor a superuser / BYPASSRLS role (Rls::assertConnectionRoleKeepsEveryRow):
 * enabling RLS would otherwise hide every row from /api (same guard as wave 1).
 */
return new class extends Migration
{
    /**
     * Tables that leave rls.grants.internal: their grants used to be ALL for
     * anon and authenticated, and down() gives that back.
     */
    private const FORMERLY_INTERNAL = ['notifications', 'activity_log', 'job_statuses', 'temporyfiles', 'user_languages', 'otps', 'personal_access_tokens'];

    /**
     * Tables that had no grant for anon / authenticated before this migration.
     */
    private const FORMERLY_UNGRANTED = ['documents'];

    private const IS_ADMIN = "(select auth.has_role('admin'))";

    private const IS_OWNER = '(select auth.uid()) = user_id';

    /**
     * Module::isVisibleTo() and ModuleRecordController::guard(): enabled, not
     * trashed, managed (not backed by an API resource), open to every role or
     * to one of the account's roles (empty role names are ignored like
     * array_filter does), administrators always. `roles` is read only when it
     * is a JSON array: jsonb_array_elements_text() raises 22023 on an object
     * or a scalar, so any other shape closes the module to non-administrators.
     * That includes the JSON literal `null` (jsonb_typeof 'null', distinct
     * from an SQL NULL, which the column refuses), where Module::isVisibleTo()
     * casts to [] and opens the module: unreachable through ModuleRequest, and
     * closed here on purpose.
     */
    private const MODULE_VISIBLE = <<<'SQL'
        exists (
            select 1 from modules m
            where m.id = module_records.module_id
              and m.deleted_at is null
              and m.is_enabled
              and m.data_source is distinct from 'resource'
              and (
                (select auth.has_role('admin'))
                or case jsonb_typeof(m.roles)
                    when 'array' then
                        not exists (select 1 from jsonb_array_elements_text(m.roles) as r(name) where nullif(r.name, '') is not null)
                        or exists (select 1 from jsonb_array_elements_text(m.roles) as r(name) where auth.has_role(r.name))
                    else false
                end
              )
        )
        SQL;

    /**
     * ModuleRecordController::store(): the author is the signed-in account.
     */
    private const CREATED_FOR_SELF = '(created_by is null or created_by = (select auth.uid()))';

    /**
     * The stored document, compared with the new one by DATA_UNCHANGED_FUNCTION.
     * Qualified with the schema and called with the row's id and new data.
     */
    private const DATA_UNCHANGED = 'public.module_record_data_unchanged(id, data)';

    private const DATA_UNCHANGED_FUNCTION = 'public.module_record_data_unchanged(bigint, jsonb)';

    public function up(): void
    {
        if (! $this->isPostgres()) {
            return;
        }

        Rls::assertConnectionRoleKeepsEveryRow($this->tables(), 'the classic /api routes');

        foreach ($this->tables() as $table) {
            Rls::enable($table);
        }

        $this->createDataUnchangedFunction();

        foreach ($this->policies() as $policy) {
            $policy->create();
        }

        $this->applyConfiguredGrants();
    }

    public function down(): void
    {
        if (! $this->isPostgres()) {
            return;
        }

        $userRoles = [$this->anonRole(), $this->authenticatedRole()];

        foreach (self::FORMERLY_INTERNAL as $table) {
            Rls::revoke($table, $userRoles);
            Rls::expose($table, $userRoles);
        }

        foreach (self::FORMERLY_UNGRANTED as $table) {
            Rls::revoke($table, $userRoles);
        }

        foreach ($this->policies() as $policy) {
            Rls::dropPolicy($policy->table(), $policy->name());
        }

        Schema::getConnection()->statement('drop function if exists '.self::DATA_UNCHANGED_FUNCTION);

        foreach ($this->tables() as $table) {
            Rls::disable($table);
        }
    }

    /**
     * module_record_data_unchanged(id, candidate): true when the stored row
     * exists, is visible to the caller (same rule as the SELECT policy, read
     * through the caller's claims) and holds exactly `candidate`. SECURITY
     * DEFINER so the lookup bypasses the policies of module_records (the
     * function is owned by the connection role, which keeps every row); the
     * search_path is pinned and EXECUTE is limited to `authenticated`.
     *
     * Called from the UPDATE policy with the new row: a statement in the same
     * transaction still reads the stored version of the rows it modifies.
     *
     * The function body names `public.module_records` directly (the policies
     * go through Rls::policy() and the connection prefix): it assumes the
     * `public` schema and no table prefix, which is what this application
     * runs with.
     */
    private function createDataUnchangedFunction(): void
    {
        $connection = Schema::getConnection();

        $connection->statement(sprintf(<<<'SQL'
            create or replace function %1$s
            returns boolean
            language sql
            stable
            security definer
            set search_path = public, pg_temp
            as $function$
                select exists (
                    select 1 from public.module_records module_records
                    where module_records.id = $1
                      and module_records.data = $2
                      and %2$s
                )
            $function$
            SQL, self::DATA_UNCHANGED_FUNCTION, self::MODULE_VISIBLE));

        $connection->statement(sprintf('revoke all on function %s from public', self::DATA_UNCHANGED_FUNCTION));
        $connection->statement(sprintf('grant execute on function %s to %s', self::DATA_UNCHANGED_FUNCTION, Sql::identifier($this->authenticatedRole())));
    }

    /**
     * Grants of the tables this migration protects, from config
     * rls.grants.exposed (single source, so `rls:sync-grants` applies the same
     * privileges): the former whole-table grants of anon and authenticated are
     * revoked first, then exactly the configured privileges (column-level for
     * notifications.read_at and module_records.data) are given. A table
     * missing from the config keeps its current grants.
     */
    private function applyConfiguredGrants(): void
    {
        $plan = Rls::schema()->grantPlan();
        $userRoles = [$this->anonRole(), $this->authenticatedRole()];

        foreach ($this->tables() as $table) {
            if (! array_key_exists($table, $plan)) {
                continue;
            }

            Rls::revoke($table, $userRoles);

            foreach ($plan[$table] as $role => $privileges) {
                Rls::expose($table, [$role], $privileges);
            }
        }
    }

    /**
     * @return list<string>
     */
    private function tables(): array
    {
        return ['module_records', 'documents', 'temporyfiles', 'notifications', 'activity_log', 'job_statuses', 'user_languages', 'otps', 'personal_access_tokens'];
    }

    /**
     * @return list<PolicyBuilder>
     */
    private function policies(): array
    {
        $authenticated = $this->authenticatedRole();
        $policies = [];

        // module_records: visibility and actions follow the owning module.
        $policies[] = Rls::policy('module_records', 'module_records_select_module_visible')
            ->for('select')->to($authenticated)->using(self::MODULE_VISIBLE);
        $policies[] = Rls::policy('module_records', 'module_records_insert_module_allows_create')
            ->for('insert')->to($authenticated)
            ->withCheck(self::MODULE_VISIBLE.' and '.$this->moduleAllows('create').' and '.self::CREATED_FOR_SELF);
        $policies[] = Rls::policy('module_records', 'module_records_update_module_allows_edit_or_delete')
            ->for('update')->to($authenticated)
            ->using(self::MODULE_VISIBLE.' and ('.$this->moduleAllows('edit').' or '.$this->moduleAllows('delete').')')
            ->withCheck(self::MODULE_VISIBLE.' and ('
                .'(deleted_at is null and '.$this->moduleAllows('edit').')'
                .' or (deleted_at is not null and '.$this->moduleAllows('delete').' and ('.$this->moduleAllows('edit').' or '.self::DATA_UNCHANGED.'))'
                .')');
        $policies[] = Rls::policy('module_records', 'module_records_delete_module_allows_delete')
            ->for('delete')->to($authenticated)->using(self::MODULE_VISIBLE.' and '.$this->moduleAllows('delete'));

        // documents: the owner does everything on their rows.
        array_push($policies, ...$this->rowPolicies('documents', 'owner', self::IS_OWNER));

        // temporyfiles: the owner, on uploads that are not confirmed yet.
        $pendingUpload = self::IS_OWNER.' and not confirmed';
        $policies[] = Rls::policy('temporyfiles', 'temporyfiles_select_owner')
            ->for('select')->to($authenticated)->using(self::IS_OWNER);
        $policies[] = Rls::policy('temporyfiles', 'temporyfiles_insert_owner_unconfirmed')
            ->for('insert')->to($authenticated)->withCheck($pendingUpload);
        $policies[] = Rls::policy('temporyfiles', 'temporyfiles_update_owner_unconfirmed')
            ->for('update')->to($authenticated)->usingAndCheck($pendingUpload);
        $policies[] = Rls::policy('temporyfiles', 'temporyfiles_delete_owner_unconfirmed')
            ->for('delete')->to($authenticated)->using($pendingUpload);

        // user_languages: the user themself or an administrator.
        array_push($policies, ...$this->rowPolicies('user_languages', 'self_or_admin', self::IS_OWNER.' or '.self::IS_ADMIN));

        // notifications: the recipient reads and marks read.
        $recipient = 'notifiable_type = '.Sql::literal(User::class).' and notifiable_id = (select auth.uid())';
        $policies[] = Rls::policy('notifications', 'notifications_select_recipient')
            ->for('select')->to($authenticated)->using($recipient);
        $policies[] = Rls::policy('notifications', 'notifications_update_recipient')
            ->for('update')->to($authenticated)->usingAndCheck($recipient);

        // activity_log: the causer, or an administrator.
        $policies[] = Rls::policy('activity_log', 'activity_log_select_causer_or_admin')
            ->for('select')->to($authenticated)
            ->using('(causer_type = '.Sql::literal(User::class).' and causer_id = (select auth.uid())) or '.self::IS_ADMIN);

        // job_statuses: the owner reads their jobs.
        $policies[] = Rls::policy('job_statuses', 'job_statuses_select_owner')
            ->for('select')->to($authenticated)->using(self::IS_OWNER);

        // otps: the owner reads their own codes.
        $policies[] = Rls::policy('otps', 'otps_select_owner')
            ->for('select')->to($authenticated)->using(self::IS_OWNER);

        // personal_access_tokens: the owner reads their own tokens.
        $policies[] = Rls::policy('personal_access_tokens', 'personal_access_tokens_select_owner')
            ->for('select')->to($authenticated)
            ->using('tokenable_type = '.Sql::literal(User::class).' and tokenable_id = (select auth.uid())');

        return $policies;
    }

    /**
     * One policy per command, same expression for USING and WITH CHECK.
     *
     * @return list<PolicyBuilder>
     */
    private function rowPolicies(string $table, string $suffix, string $expression): array
    {
        $authenticated = $this->authenticatedRole();

        return [
            Rls::policy($table, "{$table}_select_{$suffix}")->for('select')->to($authenticated)->using($expression),
            Rls::policy($table, "{$table}_insert_{$suffix}")->for('insert')->to($authenticated)->withCheck($expression),
            Rls::policy($table, "{$table}_update_{$suffix}")->for('update')->to($authenticated)->usingAndCheck($expression),
            Rls::policy($table, "{$table}_delete_{$suffix}")->for('delete')->to($authenticated)->using($expression),
        ];
    }

    /**
     * Module::allowsAction(): the stored flag, read like filter_var(...,
     * FILTER_VALIDATE_BOOLEAN) does, or config modules.default_actions when
     * the definition does not set it.
     */
    private function moduleAllows(string $action): string
    {
        $default = (bool) (config('modules.default_actions.'.$action) ?? false) ? 'true' : 'false';

        return sprintf(
            "exists (select 1 from modules m where m.id = module_records.module_id and coalesce(lower(m.actions ->> %s) in ('1', 'true', 'on', 'yes'), %s))",
            Sql::literal($action),
            $default,
        );
    }

    private function authenticatedRole(): string
    {
        return (string) config('rls.roles.authenticated', 'authenticated');
    }

    private function anonRole(): string
    {
        return (string) config('rls.roles.anon', 'anon');
    }

    private function isPostgres(): bool
    {
        return Schema::getConnection()->getDriverName() === 'pgsql';
    }
};
