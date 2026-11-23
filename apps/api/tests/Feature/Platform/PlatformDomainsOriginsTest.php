<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use App\Models\Platform\ProjectDomain;
use Illuminate\Support\Facades\DB;

class PlatformDomainsOriginsTest extends PlatformApiTestCase
{
    private string $ref;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registerProject('a', 'a.projects.test');
        $this->registerProject('b', 'b.projects.test');
        $this->ref = str_repeat('a', 20);
    }

    public function test_a_domain_is_added_served_and_removed(): void
    {
        $this->api('GET', "/projects/{$this->ref}/domains")->assertOk()->assertJsonCount(1, 'data');

        $id = $this->api('POST', "/projects/{$this->ref}/domains", ['host' => 'www.customer.test', 'kind' => 'custom'])
            ->assertCreated()->assertJsonPath('data.is_primary', false)->json('data.id');

        $this->atHost('www.customer.test')->get('/up')->assertOk();

        $this->api('DELETE', "/projects/{$this->ref}/domains/{$id}")->assertOk();
        $this->atHost('www.customer.test')->getJson('/up')->assertNotFound()->assertJsonPath('code', 'project_not_found');
    }

    public function test_hosts_are_validated(): void
    {
        foreach (['Upper.Customer.test', 'nodot', '-bad.test', 'bad_host.test', 'a.b.c.123', 'with space.test', 'x.test/path'] as $host) {
            $this->api('POST', "/projects/{$this->ref}/domains", ['host' => $host])->assertStatus(422);
        }

        $this->api('POST', "/projects/{$this->ref}/domains", ['host' => 'ok.test', 'kind' => 'other'])->assertStatus(422);
    }

    public function test_a_host_is_unique_and_the_console_host_is_refused(): void
    {
        $this->api('POST', "/projects/{$this->ref}/domains", ['host' => 'b.projects.test'])->assertStatus(409)->assertJsonPath('error', 'host_taken');
        $this->api('POST', "/projects/{$this->ref}/domains", ['host' => self::CONSOLE])->assertStatus(422)->assertJsonPath('error', 'host_reserved');
    }

    public function test_the_last_primary_domain_of_an_active_project_is_kept(): void
    {
        $primary = ProjectDomain::query()->where('host', 'a.projects.test')->firstOrFail();

        $this->api('DELETE', "/projects/{$this->ref}/domains/{$primary->id}")->assertStatus(409)->assertJsonPath('error', 'last_primary_domain');

        $this->api('POST', "/projects/{$this->ref}/domains", ['host' => 'second.customer.test', 'is_primary' => true])->assertCreated();
        // The new primary replaced the old one: the old one may go, the new one may not.
        $this->api('DELETE', "/projects/{$this->ref}/domains/{$primary->id}")->assertOk();
        $new = ProjectDomain::query()->where('host', 'second.customer.test')->firstOrFail();
        $this->api('DELETE', "/projects/{$this->ref}/domains/{$new->id}")->assertStatus(409);

        $this->assertSame(1, ProjectDomain::query()->where('project_id', $new->project_id)->count());
    }

    public function test_a_domain_of_another_project_is_not_reachable(): void
    {
        $other = ProjectDomain::query()->where('host', 'b.projects.test')->firstOrFail();

        $this->api('DELETE', "/projects/{$this->ref}/domains/{$other->id}")->assertNotFound();
    }

    public function test_origins_are_validated_added_and_removed(): void
    {
        $this->api('POST', "/projects/{$this->ref}/origins", ['kind' => 'cors', 'origin' => 'https://app.customer.test:8443'])->assertCreated();
        $this->api('POST', "/projects/{$this->ref}/origins", ['kind' => 'cors', 'origin' => 'https://app.customer.test:8443'])->assertStatus(409);
        $id = $this->api('POST', "/projects/{$this->ref}/origins", ['kind' => 'stateful', 'origin' => 'app.customer.test:3000'])->assertCreated()->json('data.id');

        foreach (['app.customer.test', 'ftp://x.test', 'https://x.test/path', 'https://x.test/', 'HTTPS://X.test', 'https://x.test:99999', 'https://user@x.test', 'https://x.test?q=1'] as $origin) {
            $this->api('POST', "/projects/{$this->ref}/origins", ['kind' => 'cors', 'origin' => $origin])->assertStatus(422);
        }

        foreach (['https://x.test', 'x.test/path', 'X.test', 'x.test:0x'] as $origin) {
            $this->api('POST', "/projects/{$this->ref}/origins", ['kind' => 'stateful', 'origin' => $origin])->assertStatus(422);
        }

        $this->api('POST', "/projects/{$this->ref}/origins", ['kind' => 'other', 'origin' => 'x.test'])->assertStatus(422);

        $this->api('GET', "/projects/{$this->ref}/origins")->assertOk()->assertJsonCount(2, 'data');
        $this->api('DELETE', "/projects/{$this->ref}/origins/{$id}")->assertOk();
        $this->api('GET', "/projects/{$this->ref}/origins")->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_a_new_origin_is_honoured_by_the_cors_of_the_project_at_once(): void
    {
        $preflight = fn () => $this->call('OPTIONS', 'http://a.projects.test/api/anything', [], [], [], [
            'HTTP_HOST' => 'a.projects.test',
            'HTTP_ORIGIN' => 'https://new.customer.test',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
        ])->headers->get('Access-Control-Allow-Origin');

        $this->assertNotSame('https://new.customer.test', $preflight());

        $this->api('POST', "/projects/{$this->ref}/origins", ['kind' => 'cors', 'origin' => 'https://new.customer.test'])->assertCreated();

        $this->assertSame('https://new.customer.test', $preflight());
        $this->assertGreaterThan(0, DB::connection('platform')->table('project_operations')->where('type', 'origin.add')->count());
    }
}
