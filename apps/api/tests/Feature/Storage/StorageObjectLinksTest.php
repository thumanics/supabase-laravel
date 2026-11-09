<?php

namespace Tests\Feature\Storage;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use SupabaseLaravel\Rls\Facades\Rls;
use SupabaseLaravel\Storage\Models\StorageObject;
use SupabaseLaravel\Storage\Models\StorageObjectLink;

/**
 * Object references consumed by the API (packages/storage README,
 * "Références d'objets"): the profile photo of a user is a `{bucket, path}`
 * reference to an object the caller uploaded, validated by
 * Rules\StorageObjectRef, attached through storage_object_links
 * (Concerns\HasStorageObjects), replaced (the former object becomes an
 * orphan) and pruned by `storage:prune-orphans`. Through /api/users and
 * /rest/v1/users, plus the row policies of the links in direct SQL.
 */
class StorageObjectLinksTest extends StorageTestCase
{
    protected ?bool $storageRlsMode = true;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();

        $this->openBucket('avatars');
        $this->openBucket('scratch');
        config(['supabase-storage.links.pruned_buckets' => ['avatars'], 'supabase-storage.links.orphan_ttl_hours' => 1]);
    }

    public function test_api_update_attaches_an_owned_object_as_the_photo(): void
    {
        $this->upload($this->owner, 'avatars', 'me.png');

        $response = $this->patchProfile($this->owner, ['photo' => $this->ref('avatars', 'me.png')])->assertOk();

        $object = StorageObject::query()->where('name', 'me.png')->firstOrFail();
        $this->assertSame('avatars/me.png', $this->owner->fresh()?->photo);
        $this->assertSame(url('storage/v1/object/authenticated/avatars/me.png'), $response->json('data.photo'));
        $this->assertSame(['bucket' => 'avatars', 'path' => 'me.png', 'name' => 'me.png', 'size' => $object->size(), 'type' => 'image/png'], $response->json('data.photo_ref'));
        $this->assertSame(1, $this->activeLinks($this->owner, $object)->count());
        $this->assertSame($object->id, $this->owner->storageObject('photo')?->id);
    }

    public function test_api_update_rejects_a_foreign_unknown_or_non_image_reference(): void
    {
        $this->upload($this->owner, 'avatars', 'me.png');
        $this->upload($this->other, 'avatars', 'notes.txt', "plain text\n", 'text/plain');

        // Someone else's object (the other account sees nothing of it), an
        // unknown path, a malformed reference and an own non-image: 422 on photo.
        foreach ([
            $this->ref('avatars', 'me.png'),
            $this->ref('avatars', 'nope.png'),
            ['bucket' => 'avatars'],
            $this->ref('avatars', 'notes.txt'),
        ] as $photo) {
            $this->patchProfile($this->other, ['photo' => $photo])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['photo']);
        }

        // An administrator sees every object but attaches only their own.
        $this->patchProfile($this->admin, ['photo' => $this->ref('avatars', 'me.png')])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['photo']);

        $this->assertSame(0, StorageObjectLink::query()->count());
        $this->assertNull($this->other->fresh()?->photo ?: null);
    }

    public function test_rest_update_attaches_an_owned_object_and_refuses_a_foreign_one(): void
    {
        $this->upload($this->owner, 'avatars', 'me.png');
        $this->upload($this->other, 'avatars', 'you.png');
        $me = StorageObject::query()->where('name', 'me.png')->firstOrFail();

        $this->rest($this->owner, "users?id=eq.{$this->owner->id}", ['photo' => $this->ref('avatars', 'me.png')])->assertNoContent();
        $this->assertSame('avatars/me.png', $this->owner->fresh()?->photo);
        $this->assertSame(1, $this->activeLinks($this->owner, $me)->count());

        $this->rest($this->other, "users?id=eq.{$this->other->id}", ['photo' => $this->ref('avatars', 'me.png')])
            ->assertStatus(422)
            ->assertJsonPath('code', 'PT422')
            ->assertJsonPath('details', fn (string $details): bool => array_key_exists('photo', (array) json_decode($details, true)));

        $this->assertSame(1, StorageObjectLink::query()->count());
        $this->assertNotSame('avatars/me.png', $this->other->fresh()?->photo);

        // Read back: the resource gives the URL and the reference.
        $this->actAs($this->owner)->getJson('/api/users/'.$this->owner->slug)
            ->assertOk()
            ->assertJsonPath('data.photo_ref.path', 'me.png');
    }

    public function test_replacing_the_photo_detaches_the_former_object_which_is_pruned_after_the_delay(): void
    {
        $this->upload($this->owner, 'avatars', 'first.png');
        $this->upload($this->owner, 'avatars', 'second.png');
        $first = StorageObject::query()->where('name', 'first.png')->firstOrFail();
        $second = StorageObject::query()->where('name', 'second.png')->firstOrFail();

        $this->patchProfile($this->owner, ['photo' => $this->ref('avatars', 'first.png')])->assertOk();
        $this->travel(2)->hours();
        $this->patchProfile($this->owner, ['photo' => $this->ref('avatars', 'second.png')])->assertOk();

        $this->assertSame('avatars/second.png', $this->owner->fresh()?->photo);
        $this->assertSame(0, $this->activeLinks($this->owner, $first)->count());
        $this->assertNotNull(StorageObjectLink::query()->where('object_id', $first->id)->firstOrFail()->detached_at);
        $this->assertSame(1, $this->activeLinks($this->owner, $second)->count());

        // Detached just now: kept until the delay has passed.
        $this->artisan('storage:prune-orphans')->expectsOutputToContain('0 orphan object(s) removed.')->assertSuccessful();
        $this->assertTrue($this->disk()->exists($first->diskKey()));

        $this->travel(2)->hours();
        $this->artisan('storage:prune-orphans')->expectsOutputToContain('1 orphan object(s) removed.')->assertSuccessful();

        $this->assertDatabaseMissing('storage_objects', ['id' => $first->id]);
        $this->assertDatabaseMissing('storage_object_links', ['object_id' => $first->id]);
        $this->assertFalse($this->disk()->exists($first->diskKey()));
        $this->assertDatabaseHas('storage_objects', ['id' => $second->id]);
        $this->assertTrue($this->disk()->exists($second->diskKey()));
    }

    public function test_replacing_a_photo_set_by_an_administrator_detaches_their_object(): void
    {
        // The administrator sets the member's photo with their own object
        // (through /rest/v1, under their row context); the member, who does
        // not see that object nor its link, replaces it: the former link is
        // detached all the same (ObjectLinker runs as the service role),
        // the object becomes an orphan and is pruned after the delay.
        $this->upload($this->admin, 'avatars', 'official.png');
        $this->upload($this->owner, 'avatars', 'mine.png');
        $official = StorageObject::query()->where('name', 'official.png')->firstOrFail();
        $mine = StorageObject::query()->where('name', 'mine.png')->firstOrFail();

        $this->rest($this->admin, "users?id=eq.{$this->owner->id}", ['photo' => $this->ref('avatars', 'official.png')], $this->owner)->assertNoContent();
        $this->assertSame('avatars/official.png', $this->owner->fresh()?->photo);
        $this->assertSame(1, $this->activeLinks($this->owner, $official)->count());

        $this->travel(2)->hours();
        $this->rest($this->owner, "users?id=eq.{$this->owner->id}", ['photo' => $this->ref('avatars', 'mine.png')])->assertNoContent();

        $this->assertSame('avatars/mine.png', $this->owner->fresh()?->photo);
        $this->assertSame(0, $this->activeLinks($this->owner, $official)->count());
        $this->assertNotNull(StorageObjectLink::query()->where('object_id', $official->id)->firstOrFail()->detached_at);
        $this->assertSame(1, $this->activeLinks($this->owner, $mine)->count());
        $this->assertSame(1, StorageObjectLink::query()->whereNull('detached_at')->where('linkable_id', (string) $this->owner->id)->count());

        $this->actAs($this->owner)->getJson('/api/users/'.$this->owner->slug)
            ->assertOk()
            ->assertJsonPath('data.photo_ref.path', 'mine.png')
            ->assertJsonPath('data.photo', url('storage/v1/object/authenticated/avatars/mine.png'));

        $this->artisan('storage:prune-orphans')->expectsOutputToContain('0 orphan object(s) removed.')->assertSuccessful();
        $this->travel(2)->hours();
        $this->artisan('storage:prune-orphans')->expectsOutputToContain('1 orphan object(s) removed.')->assertSuccessful();

        $this->assertDatabaseMissing('storage_objects', ['id' => $official->id]);
        $this->assertFalse($this->disk()->exists($official->diskKey()));
        $this->assertDatabaseHas('storage_objects', ['id' => $mine->id]);
    }

    public function test_a_listing_loads_the_photos_in_three_queries(): void
    {
        $members = [$this->owner, $this->other, $this->makeUser('user')];

        foreach ($members as $index => $member) {
            $this->upload($member, 'avatars', "photo-{$index}.png");
            $this->patchProfile($member, ['photo' => $this->ref('avatars', "photo-{$index}.png")])->assertOk();
        }

        DB::enableQueryLog();
        $response = $this->actAs($this->admin)->getJson('/api/users?per_page=50')->assertOk();
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $photos = collect($response->json('data'))->pluck('photo_ref.path')->filter()->sort()->values()->all();
        $this->assertSame(['photo-0.png', 'photo-1.png', 'photo-2.png'], $photos);

        foreach (['storage_object_links', 'storage_objects', 'storage_buckets'] as $table) {
            $count = count(array_filter($queries, static fn (string $sql): bool => str_contains($sql, "\"{$table}\"")));
            $this->assertLessThanOrEqual(1, $count, "{$count} queries on {$table}:\n".implode("\n", $queries));
        }
    }

    public function test_clearing_the_photo_detaches_the_object(): void
    {
        $this->upload($this->owner, 'avatars', 'me.png');
        $me = StorageObject::query()->where('name', 'me.png')->firstOrFail();

        $this->patchProfile($this->owner, ['photo' => $this->ref('avatars', 'me.png')])->assertOk();
        $this->patchProfile($this->owner, ['photo' => null])->assertOk()->assertJsonPath('data.photo_ref', null);

        $this->assertNull($this->owner->fresh()?->photo);
        $this->assertSame(0, $this->activeLinks($this->owner, $me)->count());
        $this->assertDatabaseHas('storage_objects', ['id' => $me->id]);
    }

    public function test_prune_removes_only_the_old_unlinked_objects_of_the_listed_buckets(): void
    {
        $this->upload($this->owner, 'avatars', 'stale.png');
        $this->upload($this->owner, 'avatars', 'linked.png');
        $this->upload($this->owner, 'scratch', 'free.png');
        $this->patchProfile($this->owner, ['photo' => $this->ref('avatars', 'linked.png')])->assertOk();

        $this->travel(2)->hours();
        $this->upload($this->owner, 'avatars', 'fresh.png');

        $this->artisan('storage:prune-orphans', ['--dry-run' => true])
            ->expectsOutputToContain('orphan: avatars/stale.png')
            ->expectsOutputToContain('1 orphan object(s) found.')
            ->assertSuccessful();
        $this->assertSame(4, StorageObject::query()->count());

        $this->artisan('storage:prune-orphans')->expectsOutputToContain('1 orphan object(s) removed.')->assertSuccessful();

        $this->assertSame(['free.png', 'fresh.png', 'linked.png'], StorageObject::query()->orderBy('name')->pluck('name')->all());

        // A bucket passed explicitly is scanned whatever the configuration.
        $this->artisan('storage:prune-orphans', ['--bucket' => ['scratch'], '--hours' => '0'])
            ->expectsOutputToContain('1 orphan object(s) removed.')
            ->assertSuccessful();
        $this->assertSame(['fresh.png', 'linked.png'], StorageObject::query()->orderBy('name')->pluck('name')->all());

        config(['supabase-storage.links.pruned_buckets' => []]);
        $this->artisan('storage:prune-orphans')->expectsOutputToContain('No bucket to scan')->assertSuccessful();
    }

    public function test_deleting_the_user_detaches_the_photo(): void
    {
        $this->upload($this->owner, 'avatars', 'me.png');
        $me = StorageObject::query()->where('name', 'me.png')->firstOrFail();
        $this->patchProfile($this->owner, ['photo' => $this->ref('avatars', 'me.png')])->assertOk();

        $this->owner->delete();

        $this->assertSame(0, StorageObjectLink::query()->whereNull('detached_at')->count());
        $this->assertNotNull(StorageObjectLink::query()->where('object_id', $me->id)->firstOrFail()->detached_at);
    }

    public function test_links_follow_their_object_in_direct_sql(): void
    {
        $this->upload($this->owner, 'avatars', 'me.png');
        $this->upload($this->other, 'avatars', 'you.png');
        $me = StorageObject::query()->where('name', 'me.png')->firstOrFail();
        $you = StorageObject::query()->where('name', 'you.png')->firstOrFail();
        $this->patchProfile($this->owner, ['photo' => $this->ref('avatars', 'me.png')])->assertOk();

        $count = 'select count(*)::int as n from storage_object_links where object_id = ?';
        $this->assertSame(1, $this->asRole($this->owner, fn () => DB::selectOne($count, [$me->id])->n));
        $this->assertSame(0, $this->asRole($this->other, fn () => DB::selectOne($count, [$me->id])->n));
        $this->assertSame(1, $this->asRole($this->admin, fn () => DB::selectOne($count, [$me->id])->n));

        // Another account neither detaches the owner's link nor links the owner's object.
        $this->assertSame(0, $this->asRole($this->other, fn () => DB::update('update storage_object_links set detached_at = now() where object_id = ?', [$me->id])));
        $insert = "insert into storage_object_links (object_id, linkable_type, linkable_id, field, position, created_at) values (?, ?, ?, 'photo', 0, now())";
        $forged = $this->failureAs($this->other, $insert, [$me->id, User::class, (string) $this->other->id]);
        $this->assertSame('42501', $forged?->errorInfo[0]);

        // Their own object: allowed.
        $this->assertNull($this->failureAs($this->other, $insert, [$you->id, User::class, (string) $this->other->id]));
        $this->assertSame(1, StorageObjectLink::query()->where('object_id', $me->id)->whereNull('detached_at')->count());
        $this->assertSame(1, StorageObjectLink::query()->where('object_id', $you->id)->count());
    }

    /**
     * @param  list<mixed>  $bindings
     */
    private function failureAs(User $user, string $sql, array $bindings = []): ?QueryException
    {
        try {
            $this->asRole($user, fn (): bool => DB::statement($sql, $bindings));
        } catch (QueryException $exception) {
            return $exception;
        }

        return null;
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $callback
     * @return T
     */
    private function asRole(User $user, \Closure $callback): mixed
    {
        return Rls::asUser($user, $callback);
    }

    private function upload(User $user, string $bucket, string $path, ?string $content = null, string $contentType = 'image/png'): void
    {
        $this->actAs($user)->rawUpload($bucket, $path, $content ?? (string) base64_decode(self::PNG, true), $contentType)->assertOk();
    }

    /**
     * @return array{bucket: string, path: string, name: string, size: int, type: string}
     */
    private function ref(string $bucket, string $path): array
    {
        return ['bucket' => $bucket, 'path' => $path, 'name' => basename($path), 'size' => 70, 'type' => 'image/png'];
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function patchProfile(User $user, array $changes): TestResponse
    {
        return $this->actAs($user)->patchJson('/api/users/'.$user->slug, array_merge([
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'email' => $user->email,
        ], $changes));
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function rest(User $user, string $path, array $body, ?User $target = null): TestResponse
    {
        $target ??= $user;

        return $this->actAs($user)->patchJson('/rest/v1/'.$path, array_merge([
            'first_name' => $target->first_name,
            'last_name' => $target->last_name,
            'email' => $target->email,
        ], $body));
    }

    /**
     * @return Builder<StorageObjectLink>
     */
    private function activeLinks(User $user, StorageObject $object)
    {
        return StorageObjectLink::query()
            ->whereNull('detached_at')
            ->where('object_id', $object->id)
            ->where('linkable_type', $user->getMorphClass())
            ->where('linkable_id', (string) $user->id)
            ->where('field', 'photo');
    }
}
