<?php

declare(strict_types=1);

namespace App\Platform\Provisioning;

use App\Models\Platform\PlatformProject;
use App\Models\Platform\ProjectApiKey;
use App\Models\Platform\ProjectDomain;
use App\Models\Platform\ProjectOperation;
use App\Models\Platform\ProjectOrigin;
use App\Models\Platform\ProjectSecret;
use App\Projects\Auth\ProjectKeyManager;
use App\Projects\Project;
use App\Projects\ProjectContext;
use App\Projects\ProjectRegistry;
use App\Projects\ProjectSecrets;
use Closure;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\PostgresConnection;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Support\Carbon;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The long operations on a project, as a state machine that can be run again:
 * each one is a row of `project_operations` (type, status, step, error) and a
 * fixed list of steps. `step` is the last step done; run() starts after it,
 * and every step is safe to repeat, so an operation that failed (or whose
 * process died) is resumed without recreating what exists.
 *
 *   provision  role -> database -> secure -> migrate -> seed -> activate
 *   migrate    migrate -> seed
 *   purge      database -> role -> files -> finish
 *
 * `seed` gives the project its reference data (ProjectSeeder: roles,
 * permissions, sidebar… never an account). A provisioning always runs it; a
 * migration only for a database that has no role yet (a project created
 * before the step existed), so what its administrators changed since is
 * kept, and never for the installation (seeded by `app:init`).
 *
 * Statuses: pending -> running -> done | failed (a failed one can be run
 * again). One operation runs at a time per project (advisory lock), and a
 * change of status of the project is conditional on the status it leaves. The error kept in the registry and in the log never holds a secret.
 */
class ProjectProvisioner
{
    public const TYPE_PROVISION = 'provision';

    public const TYPE_MIGRATE = 'migrate';

    public const TYPE_PURGE = 'purge';

    /** First key of the advisory lock of a project (the second is its id). */
    public const LOCK_NAMESPACE = 1886547818;

    public const STEPS = [
        self::TYPE_PROVISION => ['role', 'database', 'secure', 'migrate', 'seed', 'activate'],
        self::TYPE_MIGRATE => ['migrate', 'seed'],
        self::TYPE_PURGE => ['database', 'role', 'files', 'finish'],
    ];

    public function __construct(
        private readonly DatabaseProvisioner $databases,
        private readonly ProjectMigrator $migrator,
        private readonly ProjectSeeder $seeder,
        private readonly ProjectNames $names,
        private readonly ProjectRegistry $registry,
        private readonly ProjectContext $context,
        private readonly Config $config,
        private readonly Dispatcher $events,
        private readonly Filesystem $files,
        private readonly LoggerInterface $log,
    ) {}

    /**
     * Registers a new project (status provisioning, its domain, the encrypted
     * random password of its future role) and the operation that will build
     * it. Nothing is created in the cluster here.
     *
     * @param  array{db_host?: string|null, db_port?: string|null, db_read_host?: string|null}  $options
     */
    public function request(string $ref, string $name, string $host, array $options = [], ?string $requestedBy = null): ProjectOperation
    {
        $this->assertRegistry();
        $this->assertAdministrationRole();

        $database = $this->names->database($ref);
        $role = $this->names->role($ref);
        $name = trim($name);
        $host = strtolower(trim($host));

        if ($name === '' || mb_strlen($name) > 100) {
            throw new ProvisioningException('invalid_name', 'The name is required (100 characters at most).');
        }

        if (strlen($host) > 253 || preg_match('/^(?=.{1,253}$)[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$/', $host) !== 1) {
            throw new ProvisioningException('invalid_host', 'The host is not a valid host name.');
        }

        if ($host === strtolower(trim((string) $this->config->get('projects.console_host')))) {
            throw new ProvisioningException('invalid_host', 'The console host cannot be the host of a project.');
        }

        // The reference of the installation is never given to a new project
        // (it would be treated as the installation: no S3 prefix, its signing
        // key and realtime secret), even if its row left the registry.
        if ($ref === $this->context->base()->ref || PlatformProject::query()->where('ref', $ref)->exists()) {
            throw new ProvisioningException('ref_taken', 'A project already has this reference.');
        }

        if (ProjectDomain::query()->where('host', $host)->exists()) {
            throw new ProvisioningException('host_taken', 'This host already belongs to a project.');
        }

        $this->assertNotReserved($database);

        if (PlatformProject::query()->where('db_name', $database)->orWhere('db_username', $role)->exists()) {
            throw new ProvisioningException('target_forbidden', 'The database or the role of this reference belongs to another project.');
        }

        // First registration: what exists under these names is not ours.
        if ($this->databases->databaseExists($database)) {
            throw new ProvisioningException('database_exists', "Database {$database} already exists and is not in the registry.");
        }

        if ($this->databases->roleExists($role)) {
            throw new ProvisioningException('role_exists', "Role {$role} already exists and is not in the registry.");
        }

        $this->assertClusterClosed();

        $admin = (array) $this->config->get('database.connections.'.PostgresDatabaseProvisioner::CONNECTION, []);
        $dbHost = trim((string) ($options['db_host'] ?? '')) ?: (string) ($admin['host'] ?? '127.0.0.1');
        $dbPort = trim((string) ($options['db_port'] ?? '')) ?: (string) ($admin['port'] ?? '5432');
        $readHost = trim((string) ($options['db_read_host'] ?? ''));

        return PlatformProject::query()->getConnection()->transaction(function () use ($ref, $name, $host, $database, $role, $dbHost, $dbPort, $readHost, $requestedBy): ProjectOperation {
            $project = PlatformProject::query()->create([
                'ref' => $ref,
                'name' => $name,
                'status' => Project::STATUS_PROVISIONING,
                'db_host' => $dbHost,
                'db_port' => $dbPort,
                'db_name' => $database,
                'db_username' => $role,
                'db_password' => bin2hex(random_bytes(24)),
                'db_read_host' => $readHost === '' ? null : $readHost,
                'jwt_issuer' => Project::issuerFor($host, (string) $this->config->get('supabase-auth.jwt.issuer')),
            ]);

            // Its own signing keyring (its JWKS) and the secret of its future
            // realtime tenant: never the ones of the installation.
            $secrets = app(ProjectSecrets::class);
            $secrets->put($project->id, ProjectSecrets::JWT_KEYS, app(ProjectKeyManager::class)->newKeyring());
            $secrets->put($project->id, ProjectSecrets::REALTIME_JWT_SECRET, bin2hex(random_bytes(32)));

            ProjectDomain::query()->create(['project_id' => $project->id, 'host' => $host, 'kind' => 'platform', 'is_primary' => true]);

            return $this->operation($project, self::TYPE_PROVISION, $requestedBy);
        });
    }

    public function requestMigration(PlatformProject $project, ?string $requestedBy = null): ProjectOperation
    {
        $this->assertRegistry();

        if (! in_array($project->status, [Project::STATUS_ACTIVE, Project::STATUS_SUSPENDED], true)) {
            throw new ProvisioningException('invalid_transition', 'Only an active or suspended project can be migrated.');
        }

        // The row of the project is locked: two requests cannot both find no operation.
        return PlatformProject::query()->getConnection()->transaction(function () use ($project, $requestedBy): ProjectOperation {
            PlatformProject::query()->whereKey($project->getKey())->lockForUpdate()->first();

            $unfinished = ProjectOperation::query()
                ->where('project_id', $project->id)
                ->whereIn('type', [self::TYPE_MIGRATE, self::TYPE_PROVISION])
                ->whereIn('status', ['pending', 'running'])
                ->exists();

            if ($unfinished) {
                throw new ProvisioningException('operation_in_progress', 'A migration or the creation of this project is already waiting or running.');
            }

            return $this->operation($project, self::TYPE_MIGRATE, $requestedBy);
        });
    }

    /**
     * The purge of a project whose retention is over: the unfinished purge
     * when there is one (so it is resumed), a new one otherwise.
     */
    public function requestPurge(PlatformProject $project, ?string $requestedBy = null): ProjectOperation
    {
        $this->assertRegistry();
        $this->assertPurgeable($project);

        $pending = ProjectOperation::query()
            ->where('project_id', $project->id)
            ->where('type', self::TYPE_PURGE)
            ->whereIn('status', ['pending', 'failed'])
            ->latest('id')
            ->first();

        return $pending ?? $this->operation($project, self::TYPE_PURGE, $requestedBy);
    }

    /** The provisioning of a project that did not finish, if any. */
    public function unfinishedProvision(PlatformProject $project): ?ProjectOperation
    {
        return ProjectOperation::query()
            ->where('project_id', $project->id)
            ->where('type', self::TYPE_PROVISION)
            ->where('status', '!=', 'done')
            ->latest('id')
            ->first();
    }

    /**
     * Runs (or resumes) the operation. Never throws for a failing step: the
     * operation comes back `failed`, with its step and a clean error.
     *
     * @param  bool  $force  also take an operation left `running` by a process that died
     */
    public function run(ProjectOperation $operation, bool $force = false): ProjectOperation
    {
        $this->assertRegistry();

        $steps = self::STEPS[$operation->type] ?? null;

        if ($steps === null) {
            throw new ProvisioningException('operation_not_runnable', 'This type of operation is not run by the provisioner.');
        }

        // One operation at a time per project, whatever the operation.
        if (! $this->lock((int) $operation->project_id)) {
            throw new ProvisioningException('operation_in_progress', 'Another operation is running on this project.');
        }

        try {
            return $this->claimAndRun($operation, $steps, $force);
        } finally {
            $this->unlock((int) $operation->project_id);
        }
    }

    /**
     * @param  list<string>  $steps
     */
    private function claimAndRun(ProjectOperation $operation, array $steps, bool $force): ProjectOperation
    {
        // One runner at a time: the claim is a single conditional update.
        $claimed = ProjectOperation::query()
            ->whereKey($operation->getKey())
            ->whereIn('status', $force ? ['pending', 'failed', 'running'] : ['pending', 'failed'])
            ->update(['status' => 'running', 'error' => null, 'started_at' => Carbon::now(), 'finished_at' => null]);

        if ($claimed !== 1) {
            throw new ProvisioningException('operation_not_runnable', 'The operation is running or already done.');
        }

        $operation->refresh();
        $project = PlatformProject::query()->find($operation->project_id);
        $secrets = [];

        try {
            if ($project === null) {
                throw new ProvisioningException('project_not_found', 'The project of the operation is gone.');
            }

            $secrets = [(string) $project->db_password];
            $this->prepare($operation, $project);

            $done = array_search($operation->step, $steps, true);

            foreach (array_slice($steps, $done === false ? 0 : $done + 1) as $step) {
                $this->events->dispatch(new OperationStepStarting($operation, $step));
                $this->{'step'.ucfirst($operation->type).ucfirst($step)}($project);
                $operation->forceFill(['step' => $step])->save();
            }

            $operation->forceFill(['status' => 'done', 'finished_at' => Carbon::now()])->save();
        } catch (Throwable $e) {
            $error = $this->describe($e, $secrets);
            $operation->forceFill(['status' => 'failed', 'error' => $error, 'finished_at' => Carbon::now()])->save();

            // Only a project still being created becomes failed: one deleted meanwhile stays deleted.
            if ($project !== null && $operation->type === self::TYPE_PROVISION) {
                $this->transition($project, [Project::STATUS_PROVISIONING], Project::STATUS_FAILED);
            }

            $this->log->warning('projects: operation failed', [
                'operation' => $operation->getKey(),
                'type' => $operation->type,
                'project' => $project?->ref,
                'after_step' => $operation->step,
                'error' => $error,
            ]);
        }

        return $operation;
    }

    /**
     * Runs work that is not a step machine (backup, restore) as ONE traced
     * operation of the project, under the same lock as every other operation:
     * nothing else runs on the project meanwhile. Never throws for failing
     * work: the operation comes back `failed` with a clean error.
     *
     * @param  Closure(ProjectOperation): void  $work
     *
     * @throws ProvisioningException when another operation holds the project
     */
    public function exclusive(PlatformProject $project, string $type, ?string $requestedBy, Closure $work): ProjectOperation
    {
        $this->assertRegistry();

        if (! $this->lock((int) $project->id)) {
            throw new ProvisioningException('operation_in_progress', 'Another operation is running on this project.');
        }

        try {
            $operation = ProjectOperation::query()->create([
                'project_id' => $project->id,
                'type' => $type,
                'status' => 'running',
                'requested_by' => $requestedBy,
                'started_at' => Carbon::now(),
            ]);

            try {
                $work($operation);
                $operation->forceFill(['status' => 'done', 'finished_at' => Carbon::now()])->save();
            } catch (Throwable $e) {
                $error = $this->describe($e, [(string) $project->db_password]);
                $operation->forceFill(['status' => 'failed', 'error' => $error, 'finished_at' => Carbon::now()])->save();
                $this->log->warning('projects: operation failed', [
                    'operation' => $operation->getKey(),
                    'type' => $type,
                    'project' => $project->ref,
                    'after_step' => $operation->step,
                    'error' => $error,
                ]);
            }

            return $operation;
        } finally {
            $this->unlock((int) $project->id);
        }
    }

    /**
     * The message kept in the registry and the log: ours as is, anything else
     * with its class, every known secret masked, one bounded line.
     *
     * @param  list<string>  $secrets
     */
    public function describe(Throwable $e, array $secrets = []): string
    {
        $message = $e instanceof ProvisioningException ? $e->getMessage() : class_basename($e).': '.$e->getMessage();

        foreach (['platform', PostgresDatabaseProvisioner::CONNECTION, (string) $this->config->get('database.default')] as $connection) {
            $secrets[] = (string) $this->config->get("database.connections.{$connection}.password");
        }

        $secrets[] = (string) $this->config->get('app.key');

        foreach (array_unique($secrets) as $secret) {
            if (strlen($secret) >= 4) {
                $message = str_replace($secret, '***', $message);
            }
        }

        // user:password@ in a connection URL, password=... in a DSN.
        $message = (string) preg_replace(['#//([^:/@\s]+):[^@/\s]+@#', '/(password\s*=\s*)\S+/i'], ['//$1:***@', '$1***'], $message);

        return mb_substr(trim((string) preg_replace('/\s+/', ' ', $message)), 0, 1000);
    }

    /**
     * Is what the registry says about the project exactly what provisioning
     * derives from its reference, and neither the platform database nor the
     * installation's? Nothing is created, dropped or deleted otherwise (the
     * installation registered by platform:install is never ours to drop).
     */
    public function ownsTarget(PlatformProject $project): bool
    {
        try {
            $this->assertOwnTarget($project);
        } catch (ProvisioningException) {
            return false;
        }

        return true;
    }

    private function prepare(ProjectOperation $operation, PlatformProject $project): void
    {
        if ($operation->type === self::TYPE_PROVISION) {
            if (! in_array($project->status, [Project::STATUS_PROVISIONING, Project::STATUS_FAILED], true)) {
                throw new ProvisioningException('invalid_transition', "A project that is {$project->status} is not provisioned again.");
            }

            $this->assertAdministrationRole();
            $this->assertOwnTarget($project);

            if (! $this->transition($project, [Project::STATUS_PROVISIONING, Project::STATUS_FAILED], Project::STATUS_PROVISIONING)) {
                throw new ProvisioningException('invalid_transition', "A project that is {$project->status} is not provisioned again.");
            }
        }

        if ($operation->type === self::TYPE_MIGRATE && ! in_array($project->status, [Project::STATUS_ACTIVE, Project::STATUS_SUSPENDED], true)) {
            throw new ProvisioningException('invalid_transition', 'Only an active or suspended project can be migrated.');
        }

        if ($operation->type === self::TYPE_PURGE) {
            $this->assertPurgeable($project);
        }
    }

    private function stepProvisionRole(PlatformProject $project): void
    {
        if ((string) $project->db_password === '') {
            $project->forceFill(['db_password' => bin2hex(random_bytes(24))])->save();
        }

        $this->databases->ensureRole($project->db_username, (string) $project->db_password);
    }

    private function stepProvisionDatabase(PlatformProject $project): void
    {
        $this->databases->ensureDatabase($project->db_name, $project->db_username);
    }

    private function stepProvisionSecure(PlatformProject $project): void
    {
        $this->databases->secureDatabase(
            $project->db_name,
            $project->db_username,
            array_values(array_filter((array) $this->config->get('projects.provisioning.member_of', []), 'is_string')),
            array_values(array_filter((array) $this->config->get('projects.provisioning.extensions', []), 'is_string')),
        );
        $this->databases->grantReadOnlyRole($project->db_name, $project->db_username);
    }

    private function stepProvisionMigrate(PlatformProject $project): void
    {
        $this->stepMigrateMigrate($project);
    }

    private function stepProvisionSeed(PlatformProject $project): void
    {
        $this->seeder->seed($this->registry->toProject($project));
    }

    private function stepProvisionActivate(PlatformProject $project): void
    {
        if (! $this->transition($project, [Project::STATUS_PROVISIONING], Project::STATUS_ACTIVE)) {
            throw new ProvisioningException('invalid_transition', "The project is {$project->status}: it is not made active.");
        }
    }

    private function stepMigrateMigrate(PlatformProject $project): void
    {
        $last = $this->migrator->migrate($this->registry->toProject($project));

        $project->forceFill(['last_migration' => $last])->save();
    }

    /**
     * The reference data of a project that has none (created before the
     * `seed` step existed). Never the installation, which `projects:migrate
     * --all` also migrates: its data and its accounts come from `app:init`.
     */
    private function stepMigrateSeed(PlatformProject $project): void
    {
        $target = $this->registry->toProject($project);

        if ($this->context->isInstallation($target)) {
            return;
        }

        $this->seeder->seed($target, onlyWhenMissing: true);
    }

    private function stepPurgeDatabase(PlatformProject $project): void
    {
        $this->databases->dropDatabase($project->db_name, $project->db_username);
    }

    private function stepPurgeRole(PlatformProject $project): void
    {
        // What a restore left (`<db>_o<hex>`, `<db>_r<hex>`) is owned by the
        // role: it goes first, or the role could never be dropped.
        foreach ($this->restoreLeftovers($project->db_name, $project->db_username) as $database) {
            $this->databases->dropDatabase($database, $project->db_username);
        }

        $this->databases->dropRole($project->db_username);
    }

    /**
     * The databases a restore of this project left behind: owned by its
     * role, named after its database (ProjectBackups::restoreAndSwap).
     *
     * @return list<string>
     */
    private function restoreLeftovers(string $database, string $role): array
    {
        $pattern = '/\A'.preg_quote($database, '/').'_[or][0-9a-f]{8}\z/';

        return array_values(array_filter(
            $this->databases->databasesOwnedBy($role),
            static fn (string $name): bool => preg_match($pattern, $name) === 1,
        ));
    }

    /**
     * Only <storage base>/projects/<ref>, the directory ProjectContext gives
     * a provisioned project; a project with another root keeps its files.
     */
    private function stepPurgeFiles(PlatformProject $project): void
    {
        $base = rtrim((string) $this->config->get('projects.storage_base_root'), '/\\');

        if ($base === '' || ! Project::isValidRef($project->ref)) {
            return;
        }

        $this->purgeObjects($project);

        $directory = $base.DIRECTORY_SEPARATOR.'projects'.DIRECTORY_SEPARATOR.$project->ref;

        if ($project->storage_root !== null && rtrim($project->storage_root, '/\\') !== $directory) {
            return;
        }

        if ($this->files->isDirectory($directory) && ! $this->files->deleteDirectory($directory)) {
            throw new ProvisioningException('delete_files', 'The files of the project could not be deleted.');
        }
    }

    /**
     * The prefix `projects/<ref>` of every object store (S3 disk with a
     * bucket): only that prefix, on the disk as the installation sees it.
     */
    private function purgeObjects(PlatformProject $project): void
    {
        $prefix = ProjectContext::objectPrefix($this->registry->toProject($project));

        if ($this->context->depth() !== 0 || ! str_ends_with($prefix, '/'.$project->ref)) {
            throw new ProvisioningException('delete_files', 'The objects of a project are only deleted from outside any project.');
        }

        foreach ((array) $this->config->get('filesystems.disks', []) as $name => $disk) {
            if (! is_array($disk) || ($disk['driver'] ?? null) !== 's3' || trim((string) ($disk['bucket'] ?? '')) === '') {
                continue;
            }

            try {
                $deleted = app(FilesystemManager::class)->disk((string) $name)->deleteDirectory($prefix);
            } catch (Throwable) {
                $deleted = false;
            }

            if (! $deleted) {
                throw new ProvisioningException('delete_files', "The objects of the project could not be deleted from the disk {$name}.");
            }
        }
    }

    private function stepPurgeFinish(PlatformProject $project): void
    {
        $this->forget($project);

        // The hosts become free again; the row stays as the trace of the project.
        ProjectDomain::query()->where('project_id', $project->id)->delete();
        ProjectOrigin::query()->where('project_id', $project->id)->delete();
        ProjectSecret::query()->where('project_id', $project->id)->delete();
        ProjectApiKey::query()->where('project_id', $project->id)->delete();

        $project->forceFill(['status' => Project::STATUS_DELETED, 'db_password' => null, 'purge_after' => null])->save();
    }

    private function operation(PlatformProject $project, string $type, ?string $requestedBy): ProjectOperation
    {
        return ProjectOperation::query()->create([
            'project_id' => $project->id,
            'type' => $type,
            'status' => 'pending',
            'requested_by' => $requestedBy,
        ]);
    }

    /**
     * A change of status that only happens from the statuses given: one
     * conditional update, so a deletion (or anything else) that came in
     * between is never overwritten. The model then shows what the registry
     * holds. False when the project was in another status.
     *
     * @param  list<string>  $from
     */
    private function transition(PlatformProject $project, array $from, string $to): bool
    {
        $updated = PlatformProject::query()
            ->whereKey($project->getKey())
            ->whereIn('status', $from)
            ->update(['status' => $to]);

        $project->refresh();
        $this->forget($project);

        return $updated === 1;
    }

    /**
     * Session advisory lock of PostgreSQL on the platform connection, keyed
     * by the project: held for the whole run, released with the connection
     * if the process dies.
     */
    private function lock(int $projectId): bool
    {
        $connection = PlatformProject::query()->getConnection();

        if (! $connection instanceof PostgresConnection) {
            return true;
        }

        $row = $connection->selectOne('select pg_try_advisory_lock(?, ?) as locked', [self::LOCK_NAMESPACE, $projectId]);

        return (bool) ($row->locked ?? false);
    }

    private function unlock(int $projectId): void
    {
        $connection = PlatformProject::query()->getConnection();

        if (! $connection instanceof PostgresConnection) {
            return;
        }

        try {
            $connection->selectOne('select pg_advisory_unlock(?, ?) as unlocked', [self::LOCK_NAMESPACE, $projectId]);
        } catch (Throwable) {
            // The connection is gone, and the lock with it.
        }
    }

    private function forget(PlatformProject $project): void
    {
        $project->unsetRelation('domains')->unsetRelation('origins');
        $this->registry->forget($this->registry->toProject($project));
    }

    private function assertRegistry(): void
    {
        if (! $this->context->isRegistry()) {
            throw new ProvisioningException('registry_mode_required', 'Provisioning needs PROJECTS_MODE=registry.');
        }
    }

    /**
     * Databases and roles are created by a role of their own, never by the
     * role of the installation: project 1 (its SQL editor, its jobs) would
     * otherwise hold the rights that create and drop every project.
     */
    public function assertAdministrationRole(): void
    {
        $role = trim((string) $this->config->get('database.connections.'.PostgresDatabaseProvisioner::CONNECTION.'.username'));

        if ($role === '' || $role === $this->context->base()->dbUsername) {
            throw new ProvisioningException(
                'admin_role_forbidden',
                'The administration role (PLATFORM_ADMIN_DB_USERNAME, or PLATFORM_DB_USERNAME) is not set or is the role of the installation: give provisioning a role of its own.',
            );
        }
    }

    private function assertPurgeable(PlatformProject $project): void
    {
        if ($project->status !== Project::STATUS_DELETING || $project->purge_after === null || $project->purge_after->isFuture()) {
            throw new ProvisioningException('invalid_transition', 'Only a deleted project whose retention is over is purged.');
        }

        $this->assertOwnTarget($project);
    }

    private function assertOwnTarget(PlatformProject $project): void
    {
        if ($project->db_name !== $this->names->database($project->ref) || $project->db_username !== $this->names->role($project->ref)) {
            throw new ProvisioningException('project_protected', 'This project was not provisioned here (the installation itself): its database is never created or dropped.');
        }

        $this->assertNotReserved($project->db_name);
    }

    /**
     * The role of a project is a member of the cluster roles of packages/rls
     * (anon, authenticated, service_role), which hold table rights in every
     * project database. So no project is created while the platform database
     * or the database of a registered project still lets every role connect:
     * the new role could read it through those memberships.
     */
    private function assertClusterClosed(): void
    {
        $projects = PlatformProject::query()->where('status', '!=', Project::STATUS_DELETED)->get(['db_name', 'db_username']);
        $leftovers = [];

        foreach ($projects as $project) {
            $leftovers = [...$leftovers, ...$this->restoreLeftovers((string) $project->db_name, (string) $project->db_username)];
        }

        $databases = array_unique(array_filter([
            (string) $this->config->get('database.connections.platform.database'),
            $this->context->base()->dbName,
            ...$projects->pluck('db_name')->all(),
            ...$leftovers,
        ]));

        foreach ($databases as $database) {
            if ($this->databases->publicCanConnect($database)) {
                throw new ProvisioningException(
                    'cluster_open',
                    "Database {$database} accepts connections from every role: grant CONNECT to its own role, then REVOKE CONNECT ON DATABASE \"{$database}\" FROM PUBLIC, before creating a project.",
                );
            }
        }
    }

    private function assertNotReserved(string $database): void
    {
        $reserved = array_map('strtolower', [
            (string) $this->config->get('database.connections.platform.database'),
            (string) $this->config->get('database.connections.'.PostgresDatabaseProvisioner::CONNECTION.'.database'),
            $this->context->base()->dbName,
            'postgres', 'template0', 'template1',
        ]);

        if (in_array(strtolower($database), $reserved, true)) {
            throw new ProvisioningException('target_forbidden', 'The database of the platform or of the installation cannot be the database of a project.');
        }
    }
}
