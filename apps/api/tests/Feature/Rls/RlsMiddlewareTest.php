<?php

namespace Tests\Feature\Rls;

use App\Http\Controllers\DocumentController;
use App\Models\Document;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Orion\Facades\Orion;
use SupabaseLaravel\Rls\Facades\Rls;
use Tests\Feature\Rls\Support\InteractsWithRlsNotes;
use Tests\Feature\Rls\Support\RlsNote;
use Tests\TestCase;

/**
 * The `rls` middleware: one transaction per request, SET LOCAL ROLE + claims,
 * applied to a throw-away route group (nothing in routes/api.php is touched).
 */
class RlsMiddlewareTest extends TestCase
{
    use InteractsWithRlsNotes;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createNotesTable();
        $this->registerRoutes();
    }

    protected function registerRoutes(): void
    {
        Route::middleware(['rls'])->prefix('_rls')->group(function () {
            Route::get('notes', fn () => RlsNote::orderBy('id')->pluck('id'));
            Route::post('notes', fn (Request $request) => RlsNote::create($request->only('user_id', 'title')));
            Route::put('notes/{id}', function (Request $request, int $id) {
                $note = RlsNote::findOrFail($id);
                $note->update(['title' => $request->input('title')]);

                return $note;
            });
            Route::delete('notes/{id}', function (int $id) {
                RlsNote::findOrFail($id)->delete();

                return response()->noContent();
            });
            Route::patch('notes/{id}/mass', fn (Request $request, int $id) => [
                'updated' => RlsNote::where('id', $id)->update(['title' => 'hacked']),
                'deleted' => RlsNote::where('id', $id)->delete(),
            ]);
            Route::get('context', fn () => (array) DB::selectOne(
                "select current_user as pg_user, auth.uid() as uid, auth.role() as role, auth.jwt() ->> 'email' as email, auth.aal() as aal"
            ));
            Route::post('fail', function (Request $request) {
                RlsNote::create(['user_id' => $request->user()->id, 'title' => 'should be rolled back']);

                abort((int) $request->input('status', 422), 'nope');
            });
        });

        Route::middleware(['auth:sanctum', 'user.is.blocked', 'rls'])->prefix('_rls')->group(function () {
            Orion::resource('documents', DocumentController::class);
        });
    }

    public function test_a_user_only_sees_and_touches_their_own_rows_through_eloquent(): void
    {
        $a = $this->makeUser();
        $b = $this->makeUser();
        $a1 = $this->note($a, 'a1');
        $a2 = $this->note($a, 'a2');
        $b1 = $this->note($b, 'b1');

        $this->actingAs($a);

        $this->getJson('/_rls/notes')->assertOk()->assertExactJson([$a1->id, $a2->id]);

        $this->putJson("/_rls/notes/{$a1->id}", ['title' => 'mine'])->assertOk()->assertJsonPath('title', 'mine');
        $this->putJson("/_rls/notes/{$b1->id}", ['title' => 'stolen'])->assertNotFound();
        $this->deleteJson("/_rls/notes/{$b1->id}")->assertNotFound();
        $this->patchJson("/_rls/notes/{$b1->id}/mass")->assertOk()->assertExactJson(['updated' => 0, 'deleted' => 0]);

        $this->deleteJson("/_rls/notes/{$a2->id}")->assertNoContent();

        $titles = Rls::asService(fn () => RlsNote::orderBy('id')->pluck('title', 'id')->all());
        $this->assertSame([$a1->id => 'mine', $b1->id => 'b1'], $titles);
    }

    public function test_inserting_a_row_for_another_user_is_refused_and_rolled_back(): void
    {
        $a = $this->makeUser();
        $b = $this->makeUser();

        $this->actingAs($a);

        $this->postJson('/_rls/notes', ['user_id' => $a->id, 'title' => 'ok'])->assertCreated();
        $this->postJson('/_rls/notes', ['user_id' => $b->id, 'title' => 'forged'])->assertStatus(500);

        $this->assertSame(['ok'], Rls::asService(fn () => RlsNote::pluck('title')->all()));
    }

    public function test_anonymous_requests_run_as_anon_and_see_nothing_without_a_policy(): void
    {
        $this->note($this->makeUser(), 'private');
        $this->note($this->makeUser(), 'public', public: true);

        $this->getJson('/_rls/notes')->assertOk()->assertExactJson([]);
        $this->getJson('/_rls/context')->assertOk()
            ->assertJsonPath('pg_user', 'anon')
            ->assertJsonPath('role', 'anon')
            ->assertJsonPath('uid', null);

        Rls::policy('rls_notes')->for('select')->to('anon')->using('is_public')->create();

        $this->getJson('/_rls/notes')->assertOk()->assertJsonCount(1);
    }

    public function test_claims_carry_the_user_identity_and_auth_package_attributes(): void
    {
        $user = $this->makeUser();
        $this->actingAs($user);

        $this->getJson('/_rls/context')->assertOk()
            ->assertJsonPath('pg_user', 'authenticated')
            ->assertJsonPath('role', 'authenticated')
            ->assertJsonPath('uid', $user->id)
            ->assertJsonPath('email', $user->email)
            ->assertJsonPath('aal', 'aal1');
    }

    public function test_the_context_does_not_leak_between_requests_or_to_the_test_connection(): void
    {
        $a = $this->makeUser();
        $b = $this->makeUser();
        $a1 = $this->note($a, 'a1');
        $b1 = $this->note($b, 'b1');

        $this->actingAs($a);
        $this->getJson('/_rls/notes')->assertExactJson([$a1->id]);

        // Same PDO connection, no context: back to the connection role, claims cleared.
        $row = DB::selectOne("select current_user as pg_user, auth.uid() as uid, current_setting('request.jwt.claims', true) as claims");
        $this->assertSame('postgres', $row->pg_user);
        $this->assertNull($row->uid);
        $this->assertSame('', (string) $row->claims);
        $this->assertSame(1, DB::transactionLevel());
        $this->assertSame(2, RlsNote::count(), 'owner connection is not filtered');

        $this->actingAs($b);
        $this->getJson('/_rls/notes')->assertExactJson([$b1->id]);

        $this->app['auth']->forgetGuards();
        $this->getJson('/_rls/notes')->assertExactJson([]);
    }

    public function test_the_request_transaction_is_rolled_back_on_error_responses(): void
    {
        $user = $this->makeUser();
        $this->actingAs($user);

        $this->postJson('/_rls/fail', ['status' => 422])->assertStatus(422);
        $this->postJson('/_rls/fail', ['status' => 500])->assertStatus(500);

        $this->assertSame([], $this->allNoteIds());
        $this->assertSame(1, DB::transactionLevel());
    }

    public function test_an_existing_orion_resource_keeps_working_under_the_middleware(): void
    {
        Rls::expose('documents', 'authenticated');
        Rls::enable('documents');
        Rls::policy('documents', 'documents_owner')->for('all')->to('authenticated')
            ->usingAndCheck('(select auth.uid()) = user_id')->create();

        $me = $this->makeUser();
        $other = $this->makeUser();
        $mine = $this->document($me, 'mine');
        $theirs = $this->document($other, 'theirs');

        Sanctum::actingAs($me);

        $this->getJson('/_rls/documents', ['Accept-Language' => 'fr'])->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.slug', $mine->slug);

        $this->deleteJson("/_rls/documents/{$theirs->slug}", [], ['Accept-Language' => 'fr'])->assertNotFound();
        $this->assertNotNull(Rls::asService(fn () => Document::find($theirs->id)));

        $this->deleteJson("/_rls/documents/{$mine->slug}", [], ['Accept-Language' => 'fr'])->assertOk();
        $this->assertSame([$theirs->id], Rls::asService(fn () => Document::pluck('id')->all()));
    }

    private function document(User $owner, string $alias): Document
    {
        return Document::create([
            'user_id' => $owner->id,
            'name' => $alias,
            'description' => $alias,
            'allias_name' => $alias,
        ]);
    }
}
