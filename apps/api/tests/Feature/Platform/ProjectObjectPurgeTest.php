<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use App\Models\Platform\ProjectApiKey;
use App\Models\Platform\ProjectSecret;
use App\Platform\ProjectApiKeys;
use App\Projects\ProjectSecrets;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;

/**
 * What steps 7 to 9 add to the life of a project: its secrets are created
 * with it, and its purge removes its objects (only its prefix), its secrets
 * and its API keys.
 */
class ProjectObjectPurgeTest extends ProvisioningTestCase
{
    public function test_a_new_project_gets_its_issuer_its_keyring_and_its_realtime_secret(): void
    {
        $project = $this->created();

        $this->assertSame('new.projects.test', parse_url((string) $project->jwt_issuer, PHP_URL_HOST));
        $this->assertNull($project->realtime_tenant, 'no realtime before its tenant exists');

        $keys = ProjectSecret::query()->where('project_id', $project->id)->pluck('ciphertext', 'key');
        $this->assertEqualsCanonicalizing([ProjectSecrets::JWT_KEYS, ProjectSecrets::REALTIME_JWT_SECRET], $keys->keys()->all());
        $this->assertSame('current', json_decode((string) $keys[ProjectSecrets::JWT_KEYS], true)[0]['status']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $keys[ProjectSecrets::REALTIME_JWT_SECRET]);

        // Encrypted at rest.
        $stored = (string) ProjectSecret::query()->getConnection()->table('project_secrets')->where('project_id', $project->id)->where('key', ProjectSecrets::REALTIME_JWT_SECRET)->value('ciphertext');
        $this->assertStringNotContainsString((string) $keys[ProjectSecrets::REALTIME_JWT_SECRET], $stored);
    }

    public function test_the_purge_removes_the_objects_the_secrets_and_the_keys_of_that_project_only(): void
    {
        $project = $this->created();
        $other = $this->created('q3x9a7q2m5z8w1c4v6b1', 'other.projects.test');
        app(ProjectApiKeys::class)->create($project->id, ProjectApiKey::PUBLISHABLE, 'web');
        app(ProjectApiKeys::class)->create($other->id, ProjectApiKey::PUBLISHABLE, 'web');

        // An object store shared by every project (a directory stands for the bucket).
        config(['filesystems.disks.bucket' => ['driver' => 's3', 'bucket' => 'shared', 'key' => 'k', 'secret' => 's', 'region' => 'us-east-1']]);
        $bucket = Storage::build(['driver' => 'local', 'root' => $this->storageRoot.'/bucket', 'throw' => true]);
        Storage::set('bucket', $bucket);
        $bucket->put('projects/'.$project->ref.'/a/file.txt', 'x');
        $bucket->put('projects/'.$other->ref.'/file.txt', 'x');
        $bucket->put('installation.txt', 'x');

        try {
            $this->assertSame(0, Artisan::call('projects:delete', ['ref' => $project->ref, '--days' => 0]), Artisan::output());
            $this->travel(1)->minutes();
            $this->assertSame(0, Artisan::call('projects:purge'), Artisan::output());
        } finally {
            Storage::forgetDisk('bucket');
        }

        $this->assertSame('deleted', $project->refresh()->status);
        $this->assertFalse($bucket->exists('projects/'.$project->ref.'/a/file.txt'));
        $this->assertTrue($bucket->exists('projects/'.$other->ref.'/file.txt'));
        $this->assertTrue($bucket->exists('installation.txt'));
        $this->assertSame(0, ProjectSecret::query()->where('project_id', $project->id)->count());
        $this->assertSame(0, ProjectApiKey::query()->where('project_id', $project->id)->count());
        $this->assertSame(2, ProjectSecret::query()->where('project_id', $other->id)->count());
        $this->assertSame(1, ProjectApiKey::query()->where('project_id', $other->id)->count());
    }
}
