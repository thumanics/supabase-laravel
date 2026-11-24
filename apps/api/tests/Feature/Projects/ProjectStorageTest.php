<?php

declare(strict_types=1);

namespace Tests\Feature\Projects;

use App\Projects\Project;
use App\Projects\ProjectContext;
use App\Projects\ProjectRegistry;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use SupabaseLaravel\Storage\Exceptions\StorageException;
use SupabaseLaravel\Storage\Support\UrlSigner;

/**
 * Step 7: the files, the object prefix, the signed URLs and the backups of a
 * project are its own. Both projects share the database of the tests; the
 * disks live in a directory of the test, removed in tearDown.
 */
class ProjectStorageTest extends ProjectsTestCase
{
    private const HOST_A = 'a.projects.test';

    private const HOST_B = 'b.projects.test';

    private string $root;

    private Project $a;

    private Project $b;

    private Project $installation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = storage_path('framework/testing/project-storage-'.bin2hex(random_bytes(6)));

        config([
            'projects.storage_base_root' => $this->root,
            'filesystems.disks.tenant' => ['driver' => 'local', 'root' => $this->root.DIRECTORY_SEPARATOR.'objects', 'throw' => true],
            'filesystems.disks.bucket' => [
                'driver' => 's3', 'key' => 'test', 'secret' => 'test', 'region' => 'us-east-1',
                'bucket' => 'shared', 'endpoint' => 'http://127.0.0.1:9', 'root' => 'tenants', 'throw' => false,
            ],
            'backup.backup.temporary_directory' => $this->root.DIRECTORY_SEPARATOR.'backup-temp',
            'backup.backup.source.files.include' => [base_path()],
        ]);

        $this->installPlatform();
        config(['projects.mode' => 'registry']);

        $registry = app(ProjectRegistry::class);
        $this->a = $registry->toProject($this->registerProject('a', self::HOST_A));
        $this->b = $registry->toProject($this->registerProject('b', self::HOST_B));
        $this->installation = $registry->findByRef($this->context()->base()->ref) ?? $this->fail('the installation is registered');
    }

    protected function tearDown(): void
    {
        Storage::forgetDisk(['tenant', 'bucket']);
        (new Filesystem)->deleteDirectory($this->root);

        parent::tearDown();
    }

    private function context(): ProjectContext
    {
        return app(ProjectContext::class);
    }

    public function test_a_file_of_a_project_is_not_in_another(): void
    {
        $this->context()->run($this->a, fn () => Storage::disk('tenant')->put('report.txt', 'of A'));

        $this->assertFileExists($this->root.'/projects/'.$this->a->ref.'/objects/report.txt');
        $this->assertTrue($this->context()->run($this->a, fn (): bool => Storage::disk('tenant')->exists('report.txt')));
        $this->assertFalse($this->context()->run($this->b, fn (): bool => Storage::disk('tenant')->exists('report.txt')));
        $this->assertFalse($this->context()->run($this->installation, fn (): bool => Storage::disk('tenant')->exists('report.txt')));
        $this->assertFalse(Storage::disk('tenant')->exists('report.txt'));

        // The installation keeps its directories.
        $this->context()->run($this->installation, fn () => Storage::disk('tenant')->put('mine.txt', 'x'));
        $this->assertFileExists($this->root.'/objects/mine.txt');
    }

    public function test_an_object_store_gets_one_prefix_per_project(): void
    {
        $path = static fn (): string => str_replace('\\', '/', Storage::disk('bucket')->path('file.txt'));

        $this->assertSame('tenants/file.txt', $path());
        $this->assertSame('tenants/projects/'.$this->a->ref.'/file.txt', $this->context()->run($this->a, $path));
        $this->assertSame('tenants/projects/'.$this->b->ref.'/file.txt', $this->context()->run($this->b, $path));
        $this->assertSame('tenants/file.txt', $this->context()->run($this->installation, $path));
        $this->assertSame('tenants/file.txt', $path(), 'the disk is rebuilt without the prefix once the project is left');
        $this->assertSame('tenants', config('filesystems.disks.bucket.root'));
    }

    public function test_a_signed_url_of_a_project_is_refused_by_another(): void
    {
        $signer = app(UrlSigner::class);
        $sign = static fn (): string => $signer->sign('private', 'report.pdf', 60);
        $verify = static function (string $token) use ($signer): bool {
            try {
                $signer->verify($token, 'private', 'report.pdf');

                return true;
            } catch (StorageException) {
                return false;
            }
        };

        $ofA = $this->context()->run($this->a, $sign);
        $ofInstallation = $this->context()->run($this->installation, $sign);
        $claims = json_decode((string) base64_decode(strtr(explode('.', $ofA)[1], '-_', '+/')), true);

        $this->assertSame($this->a->ref, $claims['ref']);
        $this->assertTrue($this->context()->run($this->a, fn (): bool => $verify($ofA)));
        $this->assertFalse($this->context()->run($this->b, fn (): bool => $verify($ofA)), 'same bucket, same object name, other project');
        $this->assertFalse($this->context()->run($this->installation, fn (): bool => $verify($ofA)));
        $this->assertFalse($verify($ofA));

        // What the installation signed before it was a project stays valid there, and only there.
        $this->assertTrue($verify($ofInstallation));
        $this->assertTrue($this->context()->run($this->installation, fn (): bool => $verify($ofInstallation)));
        $this->assertFalse($this->context()->run($this->a, fn (): bool => $verify($ofInstallation)));

        // Over HTTP: B refuses the signature, A accepts it and looks for the object.
        $url = '/storage/v1/object/sign/private/report.pdf?token='.$ofA;
        $this->atHost(self::HOST_B)->getJson($url)->assertStatus(400)->assertJsonPath('error', 'invalid_signature');
        $this->assertNotSame('invalid_signature', $this->atHost(self::HOST_A)->getJson($url)->json('error'));
    }

    public function test_a_claim_copied_from_another_project_does_not_help(): void
    {
        $signer = app(UrlSigner::class);
        $ofA = $this->context()->run($this->a, fn (): string => $signer->sign('private', 'report.pdf', 60, ['ref' => $this->b->ref]));
        $claims = json_decode((string) base64_decode(strtr(explode('.', $ofA)[1], '-_', '+/')), true);

        $this->assertSame($this->a->ref, $claims['ref'], 'the claim is the one of the project that signs');

        $this->expectException(StorageException::class);
        $this->context()->run($this->b, fn () => $signer->verify($ofA, 'private', 'report.pdf'));
    }

    public function test_a_project_that_shares_the_directories_of_the_installation_still_has_its_prefix_and_its_key(): void
    {
        $shared = new Project(
            id: $this->a->id, ref: $this->a->ref, name: $this->a->name, status: $this->a->status,
            dbHost: $this->a->dbHost, dbPort: $this->a->dbPort, dbName: $this->a->dbName,
            dbUsername: $this->a->dbUsername, dbPassword: $this->a->dbPassword,
            storageRoot: $this->root,
        );

        [$path, $scope] = $this->context()->run($shared, fn (): array => [
            str_replace('\\', '/', Storage::disk('bucket')->path('file.txt')),
            config('supabase-storage.signing_scope'),
        ]);

        $this->assertSame('tenants/projects/'.$this->a->ref.'/file.txt', $path);
        $this->assertSame($this->a->ref, $scope);
        $this->assertNull(config('supabase-storage.signing_scope'));
        $this->assertNull($this->context()->run($this->installation, fn () => config('supabase-storage.signing_scope')));
    }

    public function test_the_backups_of_a_project_stay_under_its_root(): void
    {
        $root = $this->root.DIRECTORY_SEPARATOR.'projects'.DIRECTORY_SEPARATOR.$this->a->ref;

        [$temporary, $include] = $this->context()->run($this->a, fn (): array => [
            config('backup.backup.temporary_directory'),
            config('backup.backup.source.files.include'),
        ]);

        $this->assertSame($root.DIRECTORY_SEPARATOR.'backup-temp', $temporary);
        $this->assertSame([$root], $include);
        $this->assertSame([base_path()], config('backup.backup.source.files.include'));
        $this->assertSame([base_path()], $this->context()->run($this->installation, fn () => config('backup.backup.source.files.include')));
    }

    public function test_the_archive_of_the_installation_never_holds_the_projects(): void
    {
        // config/backup.php is read once, from PROJECTS_STORAGE_BASE_ROOT or
        // its default (this test moves the base root afterwards).
        $projects = rtrim(storage_path('app'), '/\\').DIRECTORY_SEPARATOR.'projects';

        // The installation backs up base_path(): the files and the own backups
        // of every hosted project are under <base>/projects and must stay out.
        $this->assertContains($projects, config('backup.backup.source.files.exclude'));
        $this->assertContains($projects, $this->context()->run($this->installation, fn () => config('backup.backup.source.files.exclude')));
    }
}
