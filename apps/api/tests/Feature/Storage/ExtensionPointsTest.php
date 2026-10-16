<?php

namespace Tests\Feature\Storage;

use App\Services\Storage\RlsDatabaseContext;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use SupabaseLaravel\Storage\Authorization\DirectDatabaseContext;
use SupabaseLaravel\Storage\Authorization\PolicyAuthorizer;
use SupabaseLaravel\Storage\Authorization\RlsAuthorizer;
use SupabaseLaravel\Storage\Contracts\DatabaseContext;
use SupabaseLaravel\Storage\Contracts\StorageAuthorizer;
use SupabaseLaravel\Storage\Models\Bucket;
use SupabaseLaravel\Storage\Models\StorageObject;
use SupabaseLaravel\Storage\Policies\StorageObjectPolicy;

/**
 * The authorization layer can be swapped: Laravel policies (package default)
 * or Postgres RLS (apps/api, config/supabase-storage.php).
 */
class ExtensionPointsTest extends StorageTestCase
{
    /** apps/api default (asserted below), whatever SUPABASE_STORAGE_RLS says. */
    protected ?bool $storageRlsMode = true;

    public function test_apps_api_runs_the_rls_mode_and_the_policy_mode_stays_available(): void
    {
        $this->assertInstanceOf(RlsAuthorizer::class, app(StorageAuthorizer::class));
        $this->assertInstanceOf(RlsDatabaseContext::class, app(DatabaseContext::class));
        $this->assertContains('rls', Route::getRoutes()->getByName('supabase-storage.object.download')?->gatherMiddleware() ?? []);
        $this->assertNotContains('rls', Route::getRoutes()->getByName('supabase-storage.object.public')?->gatherMiddleware() ?? []);

        config(['supabase-storage.rls.enabled' => false]);
        $this->assertInstanceOf(PolicyAuthorizer::class, app(StorageAuthorizer::class));
        $this->assertInstanceOf(DirectDatabaseContext::class, app(DatabaseContext::class));
    }

    public function test_an_application_policy_overrides_the_default_rules(): void
    {
        // Policy mode: the rls middleware becomes a pass-through and the
        // Laravel policies decide (in RLS mode, SQL policies do).
        config(['rls.enabled' => false, 'supabase-storage.rls.enabled' => false]);

        $this->openBucket('docs');
        $this->actAs($this->owner);
        $this->rawUpload('docs', 'shared.txt', 'shared', 'text/plain')->assertOk();

        $this->actAs($this->other);
        $this->get('/storage/v1/object/docs/shared.txt')->assertNotFound();

        Gate::policy(StorageObject::class, ReadEverythingPolicy::class);

        $this->assertSame('shared', $this->get('/storage/v1/object/docs/shared.txt')->assertOk()->streamedContent());
        $this->assertSame(['shared.txt'], array_column($this->postJson('/storage/v1/object/list/docs')->assertOk()->json(), 'name'));
        $this->deleteJson('/storage/v1/object/docs/shared.txt')->assertForbidden();
    }
}

/**
 * Example override: every signed-in user reads every object.
 */
class ReadEverythingPolicy extends StorageObjectPolicy
{
    public function view(?Authenticatable $user, StorageObject $object): bool
    {
        return $user !== null;
    }

    public function scopeReadable(Builder $query, ?Authenticatable $user, Bucket $bucket): Builder
    {
        return $query;
    }
}
