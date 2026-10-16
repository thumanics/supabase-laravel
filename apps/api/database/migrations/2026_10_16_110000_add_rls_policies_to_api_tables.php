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
 * (deny by default), `service_role` bypasses RLS, and the connection role
 * owns the tables (RLS is not forced), so /api, jobs and commands keep every
 * row.
 *
 * Inventory (per-user tables, business data) and their rules:
 *
 * - module_records (ModuleRecordController): the rows of a module are read by
 *   every account allowed to open that module (Module::isVisibleTo: enabled,
 *   not trashed, open to every role or listing one of the account's roles,
 *   administrators always) and written when the module allows the action
 *   (Module::allowsAction, config modules.default_actions when unset). A
 *   soft delete is an UPDATE that sets deleted_at: WITH CHECK requires the
 *   `delete` action for a row that ends up deleted and `edit` otherwise.
 *   Soft-deleted rows stay visible to the policies: the model's SoftDeletes
 *   scope hides them, as it does on /api.
 * - documents (DocumentPolicy): the owner (user_id) reads, updates and deletes
 *   their rows, any account creates its own; no administrator bypass.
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
 * - temporyfiles (FileUploadController): the owner (user_id) does everything
 *   on their rows.
 * - user_languages (UserLanguageController): the user themself or an
 *   administrator does everything on a user's rows.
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
 * - media (spatie/laravel-medialibrary), otps (benbjurstrom/otpz, hashed
 *   codes), personal_access_tokens (Sanctum), sessions, cache, jobs,
 *   telescope, spatie/permission, settings, translations: packages with
 *   their own logic, or technical tables Laravel writes during a request;
 *   they stay in rls.grants.internal.
 *
 * Design borrowed from Supabase:
 * - https://supabase.com/docs/guides/database/postgres/row-level-security :
 *   one policy per command and per role, auth.uid() wrapped in
 *   `(select ...)` so it is evaluated once per statement;
 * - https://supabase.com/docs/guides/database/postgres/custom-claims-and-role-based-access-control-rbac :
 *   auth.has_role('admin') reads the JWT claims published by the rls
 *   middleware instead of joining the role tables inside the policy.
 *
 * Reversible: down() drops exactly these policies, disables RLS again and
 * gives the grants back as they were (notifications, activity_log,
 * job_statuses, temporyfiles and user_languages granted whole to anon and
 * authenticated as internal tables; documents not granted).
 *
 * up() refuses to run when the connection role is neither the owner of every
 * table nor a superuser / BYPASSRLS role: enabling RLS would otherwise hide
 * every row from /api (same guard as wave 1).
 */
return new class extends Migration
{
    /**
     * Tables whose rows belong to users.user_id.
     */
    private const OWNER_TABLES = ['documents', 'temporyfiles'];

    /**
     * Tables that leave rls.grants.internal: their grants used to be ALL for
     * anon and authenticated, and down() gives that back.
     */
    private const FORMERLY_INTERNAL = ['notifications', 'activity_log', 'job_statuses', 'temporyfiles', 'user_languages'];

    /**
     * Tables that had no grant for anon / authenticated before this migration.
     */
    private const FORMERLY_UNGRANTED = ['documents'];

    private const IS_ADMIN = "(select auth.has_role('admin'))";

    private const IS_OWNER = '(select auth.uid()) = user_id';

    /**
     * Module::isVisibleTo(): enabled, not trashed, open to every role or to one
     * of the account's roles (empty role names are ignored like array_filter
     * does), administrators always.
     */
    private const MODULE_VISIBLE = <<<'SQL'
        exists (
            select 1 from modules m
            where m.id = module_records.module_id
              and m.deleted_at is null
              and m.is_enabled
              and (
                (select auth.has_role('admin'))
                or not exists (select 1 from jsonb_array_elements_text(m.roles) as r(name) where nullif(r.name, '') is not null)
                or exists (select 1 from jsonb_array_elements_text(m.roles) as r(name) where auth.has_role(r.name))
              )
        )
        SQL;

    public function up(): void
    {
        if (! $this->isPostgres()) {
            return;
        }

        $this->assertConnectionRoleBypassesRls();

        foreach ($this->tables() as $table) {
            Rls::enable($table);
        }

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

        foreach ($this->tables() as $table) {
            Rls::disable($table);
        }
    }

    /**
     * The connection role must keep seeing every row once RLS is on: it owns
     * the tables (RLS is not forced), or it is a superuser / BYPASSRLS role.
     * Anything else would make the classic /api routes blind, silently.
     *
     * @throws RuntimeException
     */
    private function assertConnectionRoleBypassesRls(): void
    {
        $connection = Schema::getConnection();
        $role = $connection->selectOne('select current_user as role, rolsuper, rolbypassrls from pg_catalog.pg_roles where rolname = current_user');

        if ($role === null) {
            throw new RuntimeException('rls: unable to read the connection role from pg_roles.');
        }

        if ($role->rolsuper || $role->rolbypassrls) {
            return;
        }

        $prefix = $connection->getTablePrefix();

        foreach ($this->tables() as $table) {
            $owner = $connection->selectOne(
                'select pg_catalog.pg_get_userbyid(c.relowner) as owner, pg_catalog.pg_has_role(current_user, c.relowner, \'usage\') as is_owner'
                .' from pg_catalog.pg_class c where c.oid = ?::regclass',
                [Sql::identifier($prefix.$table)],
            );

            if ($owner === null || $owner->is_owner) {
                continue;
            }

            throw new RuntimeException(sprintf(
                'rls: table %s is owned by role "%s", not by the connection role "%s" (neither superuser nor BYPASSRLS).'
                .' Once row level security is enabled, the classic /api routes (which run as "%3$s" outside any RLS context) would see no row.'
                .' Either `alter table %1$s owner to "%3$s"` or, as a superuser, `alter role "%3$s" bypassrls`, then run the migration again.',
                $prefix.$table,
                (string) $owner->owner,
                (string) $role->role,
            ));
        }
    }

    /**
     * Grants of the tables this migration protects, from config
     * rls.grants.exposed (single source, so `rls:sync-grants` applies the same
     * privileges): the former whole-table grants of anon and authenticated are
     * revoked first, then exactly the configured privileges (column-level for
     * notifications.read_at) are given. A table missing from the config keeps
     * its current grants.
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
        return ['module_records', 'notifications', 'activity_log', 'job_statuses', 'user_languages', ...self::OWNER_TABLES];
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
            ->for('insert')->to($authenticated)->withCheck(self::MODULE_VISIBLE.' and '.$this->moduleAllows('create'));
        $policies[] = Rls::policy('module_records', 'module_records_update_module_allows_edit_or_delete')
            ->for('update')->to($authenticated)
            ->using(self::MODULE_VISIBLE.' and ('.$this->moduleAllows('edit').' or '.$this->moduleAllows('delete').')')
            ->withCheck(self::MODULE_VISIBLE.' and ((deleted_at is null and '.$this->moduleAllows('edit').') or (deleted_at is not null and '.$this->moduleAllows('delete').'))');
        $policies[] = Rls::policy('module_records', 'module_records_delete_module_allows_delete')
            ->for('delete')->to($authenticated)->using(self::MODULE_VISIBLE.' and '.$this->moduleAllows('delete'));

        // documents, temporyfiles: the owner does everything on their rows.
        foreach (self::OWNER_TABLES as $table) {
            array_push($policies, ...$this->rowPolicies($table, 'owner', self::IS_OWNER));
        }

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
