<?php

declare(strict_types=1);

namespace App\Services\EdgeFunctions;

use App\Models\EdgeFunction;
use App\Projects\ProjectContext;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The code of the edge functions, in the directory the runtime mounts as
 * /home/deno/functions (config functions.path): <root>/<slug>/index.ts and
 * the other files of the function, like a Supabase `supabase/functions`
 * folder. In registry mode a project other than the installation keeps its
 * functions under <root>/_projects/<ref>/<slug>: a leading `_` is never a
 * function (a shared folder for the Supabase CLI), so no slug collides.
 *
 * A deployment is written next to the function and swapped in by a rename,
 * so the runtime never loads half of it. Only the directory of the function
 * is ever removed. Paths are checked again here, whatever validated them.
 */
class EdgeFunctionStore
{
    public function __construct(
        private readonly Filesystem $files,
        private readonly ProjectContext $projects,
    ) {}

    public function root(): string
    {
        return rtrim((string) config('functions.path'), '/\\');
    }

    /**
     * Where the function lives, relative to the root (what the relay tells
     * the runtime): `<slug>`, or `_projects/<ref>/<slug>`.
     */
    public function directoryKey(string $slug): string
    {
        $this->assertSlug($slug);

        if ($this->projects->isRegistry() && $this->projects->depth() > 0 && ! $this->projects->isInstallation($this->projects->current())) {
            return '_projects/'.$this->projects->current()->ref.'/'.$slug;
        }

        return $slug;
    }

    /**
     * Replaces the code of a function by these files.
     *
     * @param  array<string, string>  $files  relative path => content
     */
    public function write(string $slug, array $files): void
    {
        $target = $this->directory($slug);
        $parent = dirname($target);

        if (! is_dir($parent) && ! @mkdir($parent, 0755, true) && ! is_dir($parent)) {
            throw new EdgeFunctionStorageException('The functions directory cannot be created.');
        }
        if (! is_writable($parent)) {
            throw new EdgeFunctionStorageException('The functions directory is not writable.');
        }

        $staging = $parent.DIRECTORY_SEPARATOR.'.'.basename($target).'.deploy-'.Str::lower(Str::random(8));

        try {
            foreach ($files as $path => $content) {
                if (! self::safePath($path)) {
                    throw new EdgeFunctionStorageException('A file path is not accepted.');
                }
                $file = $staging.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $path);
                $this->files->ensureDirectoryExists(dirname($file), 0755);
                if ($this->files->put($file, $content) === false) {
                    throw new EdgeFunctionStorageException('A file of the function cannot be written.');
                }
                @chmod($file, 0644);
            }

            $previous = null;
            if ($this->files->exists($target)) {
                $previous = $parent.DIRECTORY_SEPARATOR.'.'.basename($target).'.old-'.Str::lower(Str::random(8));
                if (! @rename($target, $previous)) {
                    throw new EdgeFunctionStorageException('The previous code of the function cannot be replaced.');
                }
            }

            if (! @rename($staging, $target)) {
                if ($previous !== null) {
                    @rename($previous, $target);
                }
                throw new EdgeFunctionStorageException('The code of the function cannot be put in place.');
            }

            if ($previous !== null) {
                $this->files->deleteDirectory($previous);
            }
        } finally {
            if ($this->files->isDirectory($staging)) {
                $this->files->deleteDirectory($staging);
            }
        }
    }

    /**
     * The files of a function as they are on disk; a listed file that is
     * missing is left out.
     *
     * @param  list<string>  $paths
     * @return list<array{path: string, content: string}>
     */
    public function read(string $slug, array $paths): array
    {
        $directory = $this->directory($slug);
        $read = [];

        foreach ($paths as $path) {
            $file = $directory.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $path);
            if (self::safePath($path) && $this->files->isFile($file)) {
                $read[] = ['path' => $path, 'content' => (string) $this->files->get($file)];
            }
        }

        return $read;
    }

    public function exists(string $slug): bool
    {
        return $this->files->isDirectory($this->directory($slug));
    }

    public function delete(string $slug): void
    {
        $directory = $this->directory($slug);

        if ($this->files->isDirectory($directory) && ! $this->files->deleteDirectory($directory)) {
            throw new EdgeFunctionStorageException('The code of the function cannot be removed.');
        }
    }

    /**
     * The checksum of a deployment: the paths and the contents, in path order.
     *
     * @param  array<string, string>  $files
     */
    public static function checksum(array $files): string
    {
        ksort($files, SORT_STRING);
        $context = hash_init('sha256');

        foreach ($files as $path => $content) {
            hash_update($context, $path."\0".strlen($content)."\0".$content);
        }

        return hash_final($context);
    }

    /**
     * A relative path made of plain segments: no `..`, no `.`, no absolute
     * path, no drive, no hidden file, no backslash.
     */
    public static function safePath(string $path): bool
    {
        if ($path === '' || strlen($path) > 255 || str_contains($path, '\\') || str_starts_with($path, '/')) {
            return false;
        }

        foreach (explode('/', $path) as $segment) {
            if (preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.-]{0,99}$/', $segment) !== 1 || $segment === '..' || str_ends_with($segment, '.')) {
                return false;
            }
        }

        return true;
    }

    private function directory(string $slug): string
    {
        if ($this->root() === '') {
            throw new EdgeFunctionStorageException('No functions directory is configured.');
        }

        return $this->root().DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $this->directoryKey($slug));
    }

    private function assertSlug(string $slug): void
    {
        if (preg_match(EdgeFunction::SLUG_PATTERN, $slug) !== 1) {
            throw new RuntimeException('Not a function slug.');
        }
    }
}
