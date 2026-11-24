<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use App\Models\Platform\PlatformProject;
use App\Models\Platform\ProjectOperation;

class PlatformProvisioningApiTest extends ProvisioningTestCase
{
    public function test_post_projects_queues_the_creation_and_answers_the_operation(): void
    {
        $response = $this->api('POST', '/projects', ['ref' => self::REF, 'name' => 'New project', 'host' => 'new.projects.test'])
            ->assertStatus(202)
            ->assertJsonPath('data.project', self::REF)
            ->assertJsonPath('data.type', 'provision');

        $id = (int) $response->json('data.id');
        $project = PlatformProject::query()->where('ref', self::REF)->firstOrFail();

        // The queue of the tests is synchronous: the operation already ran.
        $state = $this->api('GET', "/operations/{$id}")->assertOk()
            ->assertJsonPath('data.status', 'done')
            ->assertJsonPath('data.step', 'activate')
            ->assertJsonPath('data.project', self::REF)
            ->assertJsonPath('data.requested_by', 'platform_key:'.substr($this->key, 0, 15));

        $this->assertSame('active', $project->refresh()->status);
        $this->assertArrayHasKey('p_'.self::REF, $this->cluster->databases);

        foreach ([$response->getContent(), $state->getContent(), $this->api('GET', '/projects/'.self::REF)->assertOk()->getContent()] as $body) {
            $this->assertStringNotContainsString((string) $project->db_password, (string) $body);
            $this->assertStringNotContainsString('password', strtolower((string) $body));
        }

        // Without a reference, a random one.
        $other = $this->api('POST', '/projects', ['name' => 'Other', 'host' => 'other.projects.test'])->assertStatus(202);
        $this->assertMatchesRegularExpression('/^[a-z0-9]{20}$/', (string) $other->json('data.project'));
        $this->assertNotSame(self::REF, $other->json('data.project'));
    }

    public function test_a_failed_creation_is_reported_by_the_operation_without_any_secret(): void
    {
        $this->cluster->failOn = 'ensureRole';
        $this->cluster->failWith = 'boom '.config('database.connections.pgsql.password');

        $id = (int) $this->api('POST', '/projects', ['ref' => self::REF, 'name' => 'New project', 'host' => 'new.projects.test'])
            ->assertStatus(202)->json('data.id');

        $body = $this->api('GET', "/operations/{$id}")->assertOk()->assertJsonPath('data.status', 'failed')->getContent();
        $this->assertStringNotContainsString((string) config('database.connections.pgsql.password'), (string) $body);
        $this->api('GET', '/projects/'.self::REF)->assertOk()->assertJsonPath('data.status', 'failed');
    }

    public function test_post_projects_validates_and_refuses_what_is_taken(): void
    {
        $this->api('POST', '/projects', ['host' => 'new.projects.test'])->assertStatus(422)->assertJsonPath('error', 'validation_failed');
        $this->api('POST', '/projects', ['name' => 'x', 'host' => 'new.projects.test', 'ref' => 'p_x"; drop'])->assertStatus(422);
        $this->api('POST', '/projects', ['name' => 'x', 'host' => 'bad host'])->assertStatus(422)->assertJsonPath('error', 'invalid_host');
        $this->api('POST', '/projects', ['name' => 'x', 'host' => self::CONSOLE])->assertStatus(422);

        $this->registerProject('a', 'a.projects.test');
        $this->api('POST', '/projects', ['name' => 'x', 'host' => 'a.projects.test'])->assertStatus(409)->assertJsonPath('error', 'host_taken');
        $this->api('POST', '/projects', ['name' => 'x', 'host' => 'new.projects.test', 'ref' => str_repeat('a', 20)])->assertStatus(409)->assertJsonPath('error', 'ref_taken');

        $this->cluster->databases['p_'.self::REF] = 'someone';
        $this->api('POST', '/projects', ['name' => 'x', 'host' => 'new.projects.test', 'ref' => self::REF])->assertStatus(409)->assertJsonPath('error', 'database_exists');

        $this->assertSame(['role' => 0, 'database' => 0], $this->cluster->created);
        $this->assertSame(0, ProjectOperation::query()->where('type', 'provision')->count());
    }

    public function test_the_new_routes_have_the_protections_of_the_others(): void
    {
        $payload = ['ref' => self::REF, 'name' => 'x', 'host' => 'new.projects.test'];
        $this->registerProject('a', 'a.projects.test');
        $ref = str_repeat('a', 20);

        foreach ([['POST', '/projects', $payload], ['DELETE', "/projects/{$ref}", []], ['POST', "/projects/{$ref}/migrate", []], ['GET', '/operations/1', []]] as [$method, $path, $data]) {
            // No key, a personal token, a project host: nothing.
            $this->api($method, $path, $data, 'sl_plk_'.str_repeat('0', 40))->assertStatus(401);
            $this->api($method, $path, $data, 'sl_pat_'.str_repeat('0', 40))->assertStatus(401);
            $this->api($method, $path, $data, null, 'a.projects.test')->assertStatus(404);
        }

        config(['projects.api_rate_limit' => 2]);
        $this->api('GET', '/operations/999999')->assertStatus(404)->assertJsonPath('error', 'operation_not_found');
        $this->api('GET', '/operations/abc')->assertStatus(404);
        $this->api('GET', '/operations/1')->assertStatus(429);

        $this->assertSame(0, PlatformProject::query()->where('ref', self::REF)->count());
        $this->assertSame('active', PlatformProject::query()->where('ref', $ref)->firstOrFail()->status);
    }

    public function test_delete_is_deferred_and_protects_the_installation(): void
    {
        $this->created();

        $this->api('DELETE', '/projects/'.self::REF)->assertStatus(202)->assertJsonPath('data.status', 'deleting');

        $project = PlatformProject::query()->where('ref', self::REF)->firstOrFail();
        $this->assertNotNull($project->purge_after);
        $this->assertSame(1, PlatformProject::query()->where('ref', self::REF)
            ->where('purge_after', '>', now()->addDays(30)->subMinute())->where('purge_after', '<=', now()->addDays(30))->count(), 'purge in 30 days');
        $this->assertArrayHasKey('p_'.self::REF, $this->cluster->databases, 'data kept');
        $this->atHost('new.projects.test')->getJson('/up')->assertNotFound();

        $operation = ProjectOperation::query()->where('type', 'delete')->firstOrFail();
        $this->assertSame(['done', 'platform_key:'.substr($this->key, 0, 15)], [$operation->status, $operation->requested_by]);

        $this->api('DELETE', '/projects/'.self::REF)->assertStatus(409)->assertJsonPath('error', 'invalid_transition');
        $this->api('DELETE', '/projects/'.str_repeat('z', 20))->assertNotFound();
        $this->api('POST', '/projects/'.self::REF.'/migrate')->assertStatus(409);

        $installation = PlatformProject::query()->orderBy('id')->firstOrFail();
        $this->api('DELETE', '/projects/'.$installation->ref)->assertStatus(409)->assertJsonPath('error', 'project_protected');
        $this->assertSame('active', $installation->refresh()->status);
    }

    public function test_post_migrate_queues_the_migration_of_one_project(): void
    {
        $a = $this->registerProject('a', 'a.projects.test');
        $b = $this->registerProject('b', 'b.projects.test');

        $id = (int) $this->api('POST', "/projects/{$a->ref}/migrate")->assertStatus(202)->assertJsonPath('data.type', 'migrate')->json('data.id');

        $this->api('GET', "/operations/{$id}")->assertOk()->assertJsonPath('data.status', 'done')->assertJsonPath('data.project', $a->ref);
        $this->assertSame([$a->ref], $this->migrator->migrated);
        $this->assertSame($this->migrator->last, $a->refresh()->last_migration);
        $this->assertNull($b->refresh()->last_migration);

        $this->migrator->failFor = [$b->ref];
        $id = (int) $this->api('POST', "/projects/{$b->ref}/migrate")->assertStatus(202)->json('data.id');
        $this->api('GET', "/operations/{$id}")->assertOk()->assertJsonPath('data.status', 'failed');
        $this->api('GET', "/projects/{$b->ref}")->assertJsonPath('data.status', 'active');

        $this->api('POST', '/projects/'.str_repeat('z', 20).'/migrate')->assertNotFound();
    }
}
