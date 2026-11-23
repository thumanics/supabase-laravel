<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use App\Models\Platform\ProjectOperation;
use App\Projects\ProjectContext;

class PlatformProjectsTest extends PlatformApiTestCase
{
    public function test_the_list_and_the_detail_carry_no_secret(): void
    {
        $this->registerProject('a', 'a.projects.test');

        $list = $this->api('GET', '/projects')->assertOk()->assertJsonFragment(['ref' => str_repeat('a', 20)])
            ->assertJsonFragment(['host' => 'a.projects.test']);
        $detail = $this->api('GET', '/projects/'.str_repeat('a', 20))->assertOk();

        foreach ([$list->getContent(), $detail->getContent()] as $body) {
            $this->assertStringNotContainsString('db_password', (string) $body);
            $this->assertStringNotContainsString('password', strtolower((string) $body));
            $this->assertStringNotContainsString((string) config('database.connections.pgsql.password') ?: 'no-such-secret-value', (string) $body);
        }

        $this->api('GET', '/projects/'.str_repeat('z', 20))->assertNotFound()->assertJsonPath('error', 'project_not_found');
    }

    public function test_a_suspension_takes_effect_on_the_very_next_request_and_resume_restores_it(): void
    {
        $this->registerProject('a', 'a.projects.test');
        $ref = str_repeat('a', 20);

        // Warms the host -> project cache.
        $this->atHost('a.projects.test')->get('/up')->assertOk();

        $this->api('POST', "/projects/{$ref}/suspend", ['reason' => 'Unpaid invoice'])
            ->assertOk()
            ->assertJsonPath('data.status', 'suspended')
            ->assertJsonPath('data.suspension_reason', 'Unpaid invoice');

        $this->atHost('a.projects.test')->getJson('/up')->assertStatus(503)->assertJsonPath('code', 'project_suspended');

        $operation = ProjectOperation::query()->where('type', 'suspend')->firstOrFail();
        $this->assertSame('done', $operation->status);
        $this->assertSame('platform_key:'.substr($this->key, 0, 15), $operation->requested_by);

        $this->api('POST', "/projects/{$ref}/resume")->assertOk()->assertJsonPath('data.status', 'active')->assertJsonPath('data.suspended_at', null);

        $this->atHost('a.projects.test')->get('/up')->assertOk();
        $this->assertSame(0, $this->app->make(ProjectContext::class)->depth());
    }

    public function test_the_reason_is_required_and_bounded(): void
    {
        $this->registerProject('a', 'a.projects.test');
        $ref = str_repeat('a', 20);

        $this->api('POST', "/projects/{$ref}/suspend")->assertStatus(422)->assertJsonPath('error', 'validation_failed');
        $this->api('POST', "/projects/{$ref}/suspend", ['reason' => str_repeat('x', 501)])->assertStatus(422);
        $this->api('POST', "/projects/{$ref}/suspend", ['reason' => str_repeat('x', 500)])->assertOk();
    }

    public function test_invalid_transitions_are_a_409(): void
    {
        $this->registerProject('a', 'a.projects.test');
        $this->registerProject('b', 'b.projects.test', status: 'provisioning');
        $this->registerProject('c', 'c.projects.test', status: 'deleting');
        $this->registerProject('d', 'd.projects.test', status: 'deleted');

        $this->api('POST', '/projects/'.str_repeat('a', 20).'/resume')->assertStatus(409)->assertJsonPath('error', 'invalid_transition');

        foreach (['b', 'c', 'd'] as $letter) {
            $ref = str_repeat($letter, 20);
            $this->api('POST', "/projects/{$ref}/resume")->assertStatus(409);
            $this->api('POST', "/projects/{$ref}/suspend", ['reason' => 'x'])->assertStatus(409);
        }

        $this->api('POST', '/projects/'.str_repeat('a', 20).'/suspend', ['reason' => 'x'])->assertOk();
        $this->api('POST', '/projects/'.str_repeat('a', 20).'/suspend', ['reason' => 'x'])->assertStatus(409);
    }
}
