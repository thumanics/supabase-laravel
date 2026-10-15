<?php

namespace Tests\Feature\Storage;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use SupabaseLaravel\Storage\Authorization\PolicyAuthorizer;
use SupabaseLaravel\Storage\Authorization\RlsAuthorizer;
use SupabaseLaravel\Storage\Contracts\StorageAuthorizer;
use SupabaseLaravel\Storage\Models\Bucket;
use SupabaseLaravel\Storage\Models\StorageObject;
use SupabaseLaravel\Storage\Policies\StorageObjectPolicy;

/**
 * The authorization layer can be swapped: policy override now, RLS later.
 */
class ExtensionPointsTest extends StorageTestCase
{
    public function test_the_policy_authorizer_is_the_default_and_rls_mode_swaps_it(): void
    {
        $this->assertInstanceOf(PolicyAuthorizer::class, app(StorageAuthorizer::class));

        config(['supabase-storage.rls.enabled' => true]);
        $this->assertInstanceOf(RlsAuthorizer::class, app(StorageAuthorizer::class));
    }

    public function test_an_application_policy_overrides_the_default_rules(): void
    {
        $this->bucket('docs');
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
