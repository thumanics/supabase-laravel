<?php

declare(strict_types=1);

namespace Tests\Feature\Vector;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use SupabaseLaravel\Vector\Facades\Vector;
use SupabaseLaravel\Vector\Indexing\EmbeddedTableRegistry;
use SupabaseLaravel\Vector\Jobs\RefreshEmbedding;
use Tests\TestCase;

/**
 * /vector/v1/admin: the Studio screen of the vector package. It must work
 * on a PostgreSQL server without pgvector (the state says so, re-indexing
 * answers 409), so the fixture table has a plain text `embedding` column.
 */
class VectorAdminTest extends TestCase
{
    use RefreshDatabase;

    private const TABLE = 'vector_admin_notes';

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['admin', 'user'] as $name) {
            Role::findOrCreate($name, 'api');
        }

        Schema::create(self::TABLE, function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->text('embedding')->nullable();
            $table->string('embedding_hash', 64)->nullable();
        });
        DB::table(self::TABLE)->insert([
            ['title' => 'one', 'embedding' => '[0.1]'],
            ['title' => 'two', 'embedding' => null],
            ['title' => 'three', 'embedding' => null],
        ]);

        config([
            'vector.default' => 'openai',
            'vector.drivers.openai.key' => 'sk-secret-key',
            'vector.drivers.openai.dimensions' => 256,
            'vector.tables' => [
                self::TABLE => ['sources' => ['title'], 'dimensions' => 256],
                'vector_missing_table' => ['sources' => ['name']],
            ],
        ]);
        app(EmbeddedTableRegistry::class)->flush();
    }

    public function test_a_guest_is_refused(): void
    {
        $this->getJson('/vector/v1/admin/status')->assertUnauthorized();
        $this->postJson('/vector/v1/admin/tables/'.self::TABLE.'/reindex')->assertUnauthorized();
    }

    public function test_a_member_is_refused_and_nothing_is_queued(): void
    {
        Queue::fake();
        Sanctum::actingAs($this->makeUser('user'));

        $this->getJson('/vector/v1/admin/status')->assertForbidden();
        $this->postJson('/vector/v1/admin/tables/'.self::TABLE.'/reindex')->assertForbidden();

        Queue::assertNothingPushed();
    }

    public function test_the_status_reports_the_extension_the_provider_and_the_tables(): void
    {
        Sanctum::actingAs($this->makeUser('admin'));

        $response = $this->getJson('/vector/v1/admin/status')
            ->assertOk()
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.extension.postgres', true)
            ->assertJsonPath('data.extension.installed', Vector::isInstalled())
            ->assertJsonPath('data.provider.name', 'openai')
            ->assertJsonPath('data.provider.driver', 'openai')
            ->assertJsonPath('data.provider.dimensions', 256)
            ->assertJsonPath('data.queue.queue', 'embeddings')
            ->assertJsonPath('data.tables.0.table', self::TABLE)
            ->assertJsonPath('data.tables.0.sources', ['title'])
            ->assertJsonPath('data.tables.0.column', 'embedding')
            ->assertJsonPath('data.tables.0.exists', true)
            ->assertJsonPath('data.tables.0.rows', 3)
            ->assertJsonPath('data.tables.0.embedded', 1)
            ->assertJsonPath('data.tables.0.missing', 2)
            ->assertJsonPath('data.tables.0.searchable', false)
            ->assertJsonPath('data.tables.1.table', 'vector_missing_table')
            ->assertJsonPath('data.tables.1.exists', false)
            ->assertJsonPath('data.tables.1.rows', null);

        $this->assertStringNotContainsString('sk-secret-key', (string) $response->getContent());
    }

    public function test_reindexing_an_unknown_table_is_refused(): void
    {
        Queue::fake();
        Sanctum::actingAs($this->makeUser('admin'));

        $this->postJson('/vector/v1/admin/tables/users/reindex')->assertNotFound();
        $this->postJson('/vector/v1/admin/tables/'.self::TABLE.'/reindex', ['force' => 'maybe'])->assertUnprocessable();

        Queue::assertNothingPushed();
    }

    public function test_reindexing_queues_one_job_per_row_when_pgvector_is_installed(): void
    {
        Queue::fake();
        Sanctum::actingAs($this->makeUser('admin'));

        $response = $this->postJson('/vector/v1/admin/tables/'.self::TABLE.'/reindex', ['force' => true]);

        if (! Vector::isInstalled()) {
            // The local PostgreSQL has no pgvector: refused, nothing queued.
            $response->assertStatus(409);
            Queue::assertNothingPushed();

            return;
        }

        $response->assertStatus(202)->assertJsonPath('data.queued', 3)->assertJsonPath('data.force', true);
        Queue::assertPushed(RefreshEmbedding::class, 3);
        Queue::assertPushed(RefreshEmbedding::class, fn (RefreshEmbedding $job): bool => $job->table === self::TABLE && $job->force);
    }

    public function test_reindexing_is_refused_while_the_package_is_disabled(): void
    {
        Queue::fake();
        config(['vector.enabled' => false]);
        Sanctum::actingAs($this->makeUser('admin'));

        $this->postJson('/vector/v1/admin/tables/'.self::TABLE.'/reindex')->assertStatus(409);

        Queue::assertNothingPushed();
    }

    private function makeUser(string $role): User
    {
        $user = User::factory()->create(['email_verified_at' => now(), 'is_blocked' => false, 'otp_enabled' => false]);
        $user->assignRole($role);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }
}
