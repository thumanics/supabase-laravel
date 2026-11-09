<?php

declare(strict_types=1);

namespace Tests\Feature\Vector;

use App\Models\Category;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use SupabaseLaravel\Rest\Support\SchemaInspector;
use SupabaseLaravel\Vector\Facades\Vector;
use Tests\TestCase;

/**
 * The pgvector extension and the migration helpers:
 * https://supabase.com/docs/guides/ai/vector-columns
 * https://supabase.com/docs/guides/ai/vector-indexes
 */
class VectorSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_migration_installs_the_extension_when_the_server_ships_it(): void
    {
        if (! Vector::isAvailable()) {
            $this->assertFalse(Vector::isInstalled());
            $this->assertNull(Vector::installedVersion());
            $this->assertFalse(Vector::install());
            $this->markTestSkipped('pgvector is not available on this PostgreSQL server.');
        }

        $this->assertTrue(Vector::isInstalled(), 'the package migration ran create extension if not exists vector');
        $this->assertNotNull(Vector::installedVersion());
        $this->assertTrue(Vector::install(), 'idempotent');
    }

    public function test_vector_columns_and_indexes_compile_to_pgvector_sql(): void
    {
        $connection = DB::connection();
        $connection->getSchemaBuilder();
        $blueprint = new Blueprint($connection, 'documents', function (Blueprint $table): void {
            $table->vector('embedding', 1536);
            $table->hnswIndex('embedding');
            $table->hnswIndex('embedding', 'l2', name: 'documents_l2', m: 16, efConstruction: 64);
            $table->ivfflatIndex('embedding', 'inner_product', lists: 100);
        });

        $sql = $blueprint->toSql();

        $this->assertStringContainsString('"embedding" vector(1536)', $sql[0]);
        $this->assertSame('create index "documents_embedding_hnsw_index" on "documents" using hnsw ("embedding" vector_cosine_ops)', $sql[1]);
        $this->assertSame('create index "documents_l2" on "documents" using hnsw ("embedding" vector_l2_ops) with (m = 16, ef_construction = 64)', $sql[2]);
        $this->assertSame('create index "documents_embedding_ivfflat_index" on "documents" using ivfflat ("embedding" vector_ip_ops) with (lists = 100)', $sql[3]);

        $this->expectException(\InvalidArgumentException::class);
        (new Blueprint($connection, 'documents', fn (Blueprint $table) => $table->hnswIndex('embedding', 'manhattan')))->toSql();
    }

    public function test_the_schema_inspector_reads_vector_columns_and_their_dimensions(): void
    {
        if (! Vector::isInstalled()) {
            $this->markTestSkipped('pgvector is not installed on this PostgreSQL server.');
        }

        $inspector = app(SchemaInspector::class);
        $this->assertSame([], $inspector->vectorColumns(new Category));

        DB::statement('create table vector_probe (id bigserial primary key, typed vector(3), untyped vector, label text)');
        $model = new class extends Model
        {
            protected $table = 'vector_probe';
        };

        $columns = $inspector->vectorColumns($model);

        $this->assertSame(['typed', 'untyped'], array_keys($columns));
        $this->assertSame(3, $columns['typed']->dimensions);
        $this->assertNull($columns['untyped']->dimensions);
    }
}
