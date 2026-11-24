<?php

declare(strict_types=1);

namespace App\Platform\Backup;

use App\Models\Platform\PlatformProject;
use App\Models\Platform\ProjectOperation;
use App\Platform\Provisioning\DatabaseProvisioner;
use App\Platform\Provisioning\ProjectProvisioner;
use App\Platform\Provisioning\ProvisioningException;
use App\Projects\Project;
use App\Projects\ProjectRegistry;
use Closure;
use FilesystemIterator;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Carbon;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Throwable;
use ZipArchive;

/**
 * Backup and restore of ONE project, from the registry row alone (the project
 * context is never entered): a dump of its database taken with its own
 * credentials, the files under its storage root, in an AES-256 encrypted zip
 * under `<backup root>/projects/<ref>/backups`.
 *
 * Everything touched is derived from the project: its database, its role,
 * its directory. Another project is never read nor written. Each run is one
 * `project_operations` row (type `backup` or `restore`) and holds the lock of
 * the project.
 *
 * Restore: into a new database owned by the role of the project, then a swap
 * of names (the previous database is kept under another name, or dropped on
 * request); or in place, over the live database, on explicit request.
 */
class ProjectBackups
{
    public const TYPE_BACKUP = 'backup';

    public const TYPE_RESTORE = 'restore';

    private const DUMP_ENTRY = 'database.dump';

    private const MANIFEST_ENTRY = 'manifest.json';

    private const FILES_PREFIX = 'files/';

    public function __construct(
        private readonly DatabaseDumper $dumper,
        private readonly DatabaseProvisioner $databases,
        private readonly ProjectProvisioner $provisioner,
        private readonly ProjectRegistry $registry,
        private readonly Config $config,
        private readonly Filesystem $files,
    ) {}

    /** Where the archives of the project are kept. */
    public function directory(PlatformProject $project): string
    {
        $this->assertRef($project);

        return $this->root().DIRECTORY_SEPARATOR.'projects'.DIRECTORY_SEPARATOR.$project->ref.DIRECTORY_SEPARATOR.'backups';
    }

    /**
     * @return list<array{name: string, size: int, created_at: string}> newest first
     */
    public function archives(PlatformProject $project): array
    {
        $directory = $this->directory($project);
        $archives = [];

        foreach ($this->files->isDirectory($directory) ? $this->files->files($directory) : [] as $file) {
            if (self::isArchiveName($file->getFilename(), $project->ref)) {
                $archives[] = [
                    'name' => $file->getFilename(),
                    'size' => (int) $file->getSize(),
                    'created_at' => Carbon::createFromTimestamp($file->getMTime())->toIso8601String(),
                ];
            }
        }

        usort($archives, static fn (array $a, array $b): int => strcmp($b['name'], $a['name']));

        return $archives;
    }

    /**
     * @throws ProvisioningException when another operation holds the project
     */
    public function backup(PlatformProject $project, ?string $requestedBy = null, bool $withFiles = true): ProjectOperation
    {
        if (in_array($project->status, [Project::STATUS_PROVISIONING, Project::STATUS_DELETED, Project::STATUS_FAILED], true)) {
            throw new ProvisioningException('invalid_transition', 'This project has no database to back up.');
        }

        return $this->provisioner->exclusive($project, self::TYPE_BACKUP, $requestedBy, function (ProjectOperation $operation) use ($project, $withFiles): void {
            $this->assertEncryption();

            $directory = $this->directory($project);
            $this->files->ensureDirectoryExists($directory);

            $work = $this->temporaryDirectory();
            $name = Carbon::now()->format('Ymd-His').'-'.$project->ref.'.zip';
            $partial = $directory.DIRECTORY_SEPARATOR.$name.'.partial';

            try {
                $dump = $work.DIRECTORY_SEPARATOR.self::DUMP_ENTRY;
                $this->dumper->dump($this->connection($project), $dump);
                $operation->forceFill(['step' => 'dump'])->save();

                $zip = new ZipArchive;

                if ($zip->open($partial, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                    throw new RuntimeException('The archive could not be created.');
                }

                $zip->setPassword($this->password($project));
                $this->add($zip, $dump, self::DUMP_ENTRY);

                $count = $withFiles ? $this->addFiles($zip, $project) : 0;

                $zip->addFromString(self::MANIFEST_ENTRY, (string) json_encode([
                    'ref' => $project->ref,
                    'database' => $project->db_name,
                    'created_at' => Carbon::now()->toIso8601String(),
                    'files' => $count,
                ]));
                $zip->setEncryptionName(self::MANIFEST_ENTRY, ZipArchive::EM_AES_256);

                if (! $zip->close()) {
                    throw new RuntimeException('The archive could not be written.');
                }

                $operation->forceFill(['step' => 'archive'])->save();

                if (! $this->files->move($partial, $directory.DIRECTORY_SEPARATOR.$name)) {
                    throw new RuntimeException('The archive could not be put in place.');
                }

                $this->prune($project);
                $operation->forceFill(['step' => $name])->save();
            } finally {
                // The dump is the database in clear: it never outlives the run.
                $this->files->delete([$partial, $work.DIRECTORY_SEPARATOR.self::DUMP_ENTRY]);
                $this->files->deleteDirectory($work);
            }
        });
    }

    /**
     * Removes the archives beyond the retention (`projects.backup.keep`
     * newest kept, and none older than `projects.backup.keep_days` days;
     * the newest archive always stays).
     */
    public function prune(PlatformProject $project): int
    {
        $keep = max(1, (int) $this->config->get('projects.backup.keep', 7));
        $days = (int) $this->config->get('projects.backup.keep_days', 0);
        $directory = $this->directory($project);
        $removed = 0;

        foreach ($this->archives($project) as $index => $archive) {
            $old = $days > 0 && Carbon::parse($archive['created_at'])->lt(Carbon::now()->subDays($days));

            if ($index > 0 && ($index >= $keep || $old)) {
                $removed += (int) $this->files->delete($directory.DIRECTORY_SEPARATOR.$archive['name']);
            }
        }

        return $removed;
    }

    /**
     * @param  string  $archive  a file name of archives(), or `latest`
     * @param  bool  $inPlace  restore over the live database instead of swapping a new one in
     * @param  bool  $withFiles  also put the files of the archive back under the storage root
     * @param  bool  $dropPrevious  after a swap, drop the database that was live
     *
     * @throws ProvisioningException
     */
    public function restore(PlatformProject $project, string $archive, bool $inPlace = false, bool $withFiles = false, bool $dropPrevious = false, ?string $requestedBy = null): ProjectOperation
    {
        if (in_array($project->status, [Project::STATUS_PROVISIONING, Project::STATUS_DELETING, Project::STATUS_DELETED, Project::STATUS_FAILED], true)) {
            throw new ProvisioningException('invalid_transition', 'This project cannot be restored in its current status.');
        }

        $path = $this->locate($project, $archive);

        // Swapping creates, renames and may drop databases: only for a
        // project provisioned here. The installation is restored in place.
        if (! $inPlace && ! $this->provisioner->ownsTarget($project)) {
            throw new ProvisioningException('project_protected', 'This project was not provisioned here (the installation itself): only an in-place restore is possible.');
        }

        return $this->provisioner->exclusive($project, self::TYPE_RESTORE, $requestedBy, function (ProjectOperation $operation) use ($project, $path, $inPlace, $withFiles, $dropPrevious): void {
            $work = $this->temporaryDirectory();

            try {
                $zip = $this->open($project, $path);

                try {
                    // Checked before the database is touched: nothing is half restored.
                    $targets = $withFiles ? $this->fileTargets($zip, $project) : [];
                    $dump = $work.DIRECTORY_SEPARATOR.self::DUMP_ENTRY;
                    $kept = null;

                    try {
                        if (! $zip->extractTo($work, [self::DUMP_ENTRY])) {
                            throw new RuntimeException('The dump could not be read from the archive (wrong key or damaged archive).');
                        }

                        $operation->forceFill(['step' => 'extract'])->save();

                        if ($inPlace) {
                            $this->whileSuspended($project, fn () => $this->dumper->restore($this->connection($project), $dump, true));
                            $operation->forceFill(['step' => 'restore'])->save();
                        } else {
                            $kept = $this->restoreAndSwap($operation, $project, $dump, $dropPrevious);
                        }
                    } finally {
                        // The dump is the database in clear: it never outlives its use.
                        $this->files->delete($dump);
                    }

                    if ($withFiles) {
                        $this->extractFiles($zip, $targets);
                        $operation->forceFill(['step' => 'files'])->save();
                    }

                    // The last step names the database that was live, when it is kept.
                    if ($kept !== null) {
                        $operation->forceFill(['step' => 'swap:'.$kept])->save();
                    }
                } finally {
                    $zip->close();
                }
            } finally {
                $this->files->deleteDirectory($work);
            }
        });
    }

    public static function isArchiveName(string $name, string $ref): bool
    {
        return preg_match('/\A\d{8}-\d{6}-'.preg_quote($ref, '/').'\.zip\z/', $name) === 1;
    }

    /**
     * @return string|null the name the previous database is kept under (null: dropped)
     */
    private function restoreAndSwap(ProjectOperation $operation, PlatformProject $project, string $dump, bool $dropPrevious): ?string
    {
        $suffix = bin2hex(random_bytes(4));
        $temporary = $project->db_name.'_r'.$suffix;
        $retired = $project->db_name.'_o'.$suffix;
        $role = $project->db_username;

        $this->databases->ensureDatabase($temporary, $role);

        try {
            $this->databases->secureDatabase(
                $temporary,
                $role,
                (array) $this->config->get('projects.provisioning.member_of', []),
                (array) $this->config->get('projects.provisioning.extensions', []),
            );
            $this->dumper->restore(['database' => $temporary] + $this->connection($project), $dump);
        } catch (Throwable $e) {
            $this->databases->dropDatabase($temporary, $role);

            throw $e;
        }

        $operation->forceFill(['step' => 'restore'])->save();

        $this->whileSuspended($project, function () use ($project, $temporary, $retired, $role): void {
            try {
                $this->databases->swapDatabases($project->db_name, $temporary, $retired, $role);
            } catch (Throwable $e) {
                $this->databases->dropDatabase($temporary, $role);

                throw $e;
            }
        });

        $operation->forceFill(['step' => 'swap:'.$retired])->save();

        if ($dropPrevious) {
            $this->databases->dropDatabase($retired, $role);
            $operation->forceFill(['step' => 'swap'])->save();

            return null;
        }

        return $retired;
    }

    /**
     * Nobody is served while the database changes under the project: a
     * request arriving in between gets 503, never half of a restore. A
     * project that was active is active again afterwards, whatever happened.
     *
     * @param  Closure(): void  $work
     */
    private function whileSuspended(PlatformProject $project, Closure $work): void
    {
        $wasActive = PlatformProject::query()->whereKey($project->id)->where('status', Project::STATUS_ACTIVE)
            ->update(['status' => Project::STATUS_SUSPENDED, 'suspended_at' => Carbon::now(), 'suspension_reason' => 'restore']) === 1;
        $this->forget($project);

        try {
            $work();
        } finally {
            if ($wasActive) {
                PlatformProject::query()->whereKey($project->id)->where('status', Project::STATUS_SUSPENDED)
                    ->update(['status' => Project::STATUS_ACTIVE, 'suspended_at' => null, 'suspension_reason' => null]);
            }

            $this->forget($project);
        }
    }

    private function forget(PlatformProject $project): void
    {
        $project->refresh()->unsetRelation('domains')->unsetRelation('origins');
        $this->registry->forget($this->registry->toProject($project));
    }

    private function locate(PlatformProject $project, string $archive): string
    {
        if ($archive === 'latest') {
            $archive = $this->archives($project)[0]['name'] ?? '';
        }

        // The name carries the reference: the archive of another project is never opened.
        if (! self::isArchiveName($archive, $project->ref)) {
            throw new ProvisioningException('archive_not_found', 'No such archive for this project.');
        }

        $path = $this->directory($project).DIRECTORY_SEPARATOR.$archive;

        if (! $this->files->isFile($path)) {
            throw new ProvisioningException('archive_not_found', 'No such archive for this project.');
        }

        return $path;
    }

    private function open(PlatformProject $project, string $path): ZipArchive
    {
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('The archive could not be opened.');
        }

        $zip->setPassword($this->password($project));
        $manifest = json_decode((string) $zip->getFromName(self::MANIFEST_ENTRY), true);

        if (! is_array($manifest) || ($manifest['ref'] ?? null) !== $project->ref) {
            $zip->close();

            throw new RuntimeException('The archive is not a backup of this project (wrong key, or another project).');
        }

        // Every entry was written AES-256 encrypted with the key of the
        // project: one that is not was added by somebody without the key.
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $stat = $zip->statIndex($index);

            if ($stat === false || $stat['encryption_method'] !== ZipArchive::EM_AES_256) {
                $zip->close();

                throw new RuntimeException('The archive holds an entry that is not encrypted with the key of this project: refused.');
            }
        }

        return $zip;
    }

    /**
     * The files of the project, without its own backups and, for the
     * installation (whose root holds every project), without `projects/`.
     */
    private function addFiles(ZipArchive $zip, PlatformProject $project): int
    {
        $root = $this->storageRoot($project);

        if ($root === null || ! $this->files->isDirectory($root)) {
            return 0;
        }

        $excluded = $this->excluded($project, $root);
        $count = 0;

        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            $path = str_replace('\\', '/', $file->getPathname());

            if (! $file->isFile() || $file->isLink()) {
                continue;
            }

            foreach ($excluded as $prefix) {
                if (str_starts_with($path, $prefix)) {
                    continue 2;
                }
            }

            $this->add($zip, $file->getPathname(), self::FILES_PREFIX.ltrim(substr($path, strlen(str_replace('\\', '/', $root))), '/'));
            $count++;
        }

        return $count;
    }

    /**
     * What is never part of the files of a project, under its root: its own
     * backups and, for the installation (whose root holds every project),
     * `projects/`. Neither archived nor written by a restore.
     *
     * @return list<string> directories, forward slashes, with a trailing one
     */
    private function excluded(PlatformProject $project, string $root): array
    {
        $normalize = static fn (string $path): string => rtrim(str_replace('\\', '/', $path), '/').'/';
        $excluded = [$normalize($this->directory($project))];

        if ($normalize($root) === $normalize((string) $this->config->get('projects.storage_base_root'))) {
            $excluded[] = $normalize($root).'projects/';
        }

        if (str_starts_with($normalize($this->root()), $normalize($root))) {
            $excluded[] = $normalize($this->root()).'projects/';
        }

        return $excluded;
    }

    /**
     * Where each file of the archive goes, or a refusal of the whole archive:
     * never outside the root, never into what is excluded from a backup (the
     * files of the other projects under the root of the installation).
     *
     * @return array<string, string> entry => path
     */
    private function fileTargets(ZipArchive $zip, PlatformProject $project): array
    {
        $root = $this->storageRoot($project);

        if ($root === null) {
            throw new RuntimeException('This project has no storage root to restore files to.');
        }

        $excluded = $this->excluded($project, $root);
        $targets = [];

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $entry = (string) $zip->getNameIndex($index);
            $relative = substr($entry, strlen(self::FILES_PREFIX));

            if (! str_starts_with($entry, self::FILES_PREFIX) || $relative === '' || str_ends_with($entry, '/')) {
                continue;
            }

            // Never outside the root, whatever the archive says.
            if (preg_match('#(^|/)\.\.(/|$)#', $relative) === 1 || str_contains($relative, '\\') || str_contains($relative, ':') || str_starts_with($relative, '/')) {
                throw new RuntimeException('The archive holds an unsafe file name.');
            }

            $target = $root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);

            foreach ($excluded as $prefix) {
                // Without regard to case: the file system may have none.
                if (stripos(str_replace('\\', '/', $target), $prefix) === 0) {
                    throw new RuntimeException('The archive holds a file outside the files of this project: refused.');
                }
            }

            $targets[$entry] = $target;
        }

        return $targets;
    }

    /**
     * @param  array<string, string>  $targets  entry => path, from fileTargets()
     */
    private function extractFiles(ZipArchive $zip, array $targets): void
    {
        foreach ($targets as $entry => $target) {
            $stream = $zip->getStream($entry);

            if ($stream === false) {
                throw new RuntimeException('A file of the archive could not be read.');
            }

            $this->files->ensureDirectoryExists(dirname($target));
            $out = fopen($target, 'wb');

            if ($out === false) {
                fclose($stream);

                throw new RuntimeException('A file of the project could not be written.');
            }

            stream_copy_to_stream($stream, $out);
            fclose($stream);
            fclose($out);
        }
    }

    private function add(ZipArchive $zip, string $file, string $entry): void
    {
        if (! $zip->addFile($file, $entry) || ! $zip->setEncryptionName($entry, ZipArchive::EM_AES_256)) {
            throw new RuntimeException('A file could not be added to the archive.');
        }
    }

    /**
     * @return array{host: string, port: string, database: string, username: string, password: string}
     */
    private function connection(PlatformProject $project): array
    {
        return [
            'host' => $project->db_host,
            'port' => $project->db_port,
            'database' => $project->db_name,
            'username' => $project->db_username,
            'password' => (string) $project->db_password,
        ];
    }

    /** Directory the local disks of the project live under (null: unknown). */
    private function storageRoot(PlatformProject $project): ?string
    {
        if (is_string($project->storage_root) && $project->storage_root !== '') {
            return rtrim($project->storage_root, '/\\');
        }

        $base = rtrim((string) $this->config->get('projects.storage_base_root'), '/\\');

        return $base === '' ? null : $base.DIRECTORY_SEPARATOR.'projects'.DIRECTORY_SEPARATOR.$project->ref;
    }

    private function root(): string
    {
        $root = rtrim((string) ($this->config->get('projects.backup.root') ?: $this->config->get('projects.storage_base_root')), '/\\');

        if ($root === '') {
            throw new RuntimeException('No backup root is configured (PROJECTS_BACKUP_ROOT).');
        }

        return $root;
    }

    /**
     * Key of the archives of a project: derived from the backup key of the
     * installation (PROJECTS_BACKUP_KEY, else the application key) and the
     * reference, so the archive of a project opens with no other key.
     */
    private function password(PlatformProject $project): string
    {
        $key = (string) ($this->config->get('projects.backup.key') ?: $this->config->get('app.key'));

        if ($key === '') {
            throw new RuntimeException('No key to encrypt the backups with (PROJECTS_BACKUP_KEY or APP_KEY).');
        }

        return hash_hmac('sha256', 'project-backup|'.$project->ref, $key);
    }

    private function assertEncryption(): void
    {
        if (! class_exists(ZipArchive::class) || ! ZipArchive::isEncryptionMethodSupported(ZipArchive::EM_AES_256)) {
            throw new RuntimeException('This PHP cannot write AES-256 encrypted archives (ext-zip with libzip >= 1.2): no unencrypted backup is written.');
        }
    }

    private function assertRef(PlatformProject $project): void
    {
        if (! Project::isValidRef($project->ref)) {
            throw new RuntimeException('Invalid project reference.');
        }
    }

    private function temporaryDirectory(): string
    {
        $directory = rtrim(sys_get_temp_dir(), '/\\').DIRECTORY_SEPARATOR.'project-backup-'.bin2hex(random_bytes(8));
        $this->files->ensureDirectoryExists($directory, 0700);

        return $directory;
    }
}
