<?php

declare(strict_types=1);

namespace App\Actions\Backups;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

/**
 * The archives `backup:run` wrote on the backup disk (the first of
 * `backup.backup.destination.disks`, in the `backup.backup.name` folder),
 * newest first: the same list `backup:restore --list` prints.
 *
 * An archive is only ever addressed by a name taken from this listing, so
 * a request can never reach another file of the disk.
 */
final class ListBackupArchives
{
    /** A file name, never a path: no separator, no leading dot. */
    public const NAME_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,180}\.zip$/';

    /**
     * @return list<array{name: string, size: int, last_modified: int}>
     */
    public function handle(): array
    {
        $disk = $this->disk();
        $archives = [];

        foreach ($disk->files($this->directory()) as $path) {
            $name = basename($path);

            if (preg_match(self::NAME_PATTERN, $name) !== 1) {
                continue;
            }

            $archives[] = ['name' => $name, 'size' => $disk->size($path), 'last_modified' => $disk->lastModified($path)];
        }

        usort($archives, static fn (array $a, array $b): int => [$b['last_modified'], $b['name']] <=> [$a['last_modified'], $a['name']]);

        return $archives;
    }

    /**
     * Path of a listed archive on the disk, null when the name is not one.
     */
    public function path(string $name): ?string
    {
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            return null;
        }

        foreach ($this->disk()->files($this->directory()) as $path) {
            if (basename($path) === $name) {
                return $path;
            }
        }

        return null;
    }

    public function diskName(): string
    {
        $disks = (array) config('backup.backup.destination.disks', ['local']);

        return (string) ($disks[0] ?? 'local');
    }

    public function disk(): Filesystem
    {
        return Storage::disk($this->diskName());
    }

    private function directory(): string
    {
        return (string) config('backup.backup.name');
    }
}
