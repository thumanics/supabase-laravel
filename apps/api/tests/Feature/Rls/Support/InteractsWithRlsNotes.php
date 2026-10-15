<?php

namespace Tests\Feature\Rls\Support;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use SupabaseLaravel\Rls\Facades\Rls;

/**
 * Shared fixture: an `rls_notes` table protected by owner policies, created
 * inside the test transaction (RefreshDatabase rolls the DDL back).
 */
trait InteractsWithRlsNotes
{
    public const READ_ALL_PERMISSION = 'rls_notes.read-all';

    protected function createNotesTable(): void
    {
        Schema::create('rls_notes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('title');
            $table->boolean('is_public')->default(false);

            $table->enableRowLevelSecurity();
            $table->grantTo(['anon', 'authenticated']);
            $table->policy('rls_notes_owner')
                ->for('all')
                ->to('authenticated')
                ->usingAndCheck('(select auth.uid()) = user_id');
        });

        Rls::policy('rls_notes', 'rls_notes_read_all')
            ->for('select')
            ->to('authenticated')
            ->using("auth.has_permission('".self::READ_ALL_PERMISSION."')")
            ->create();
    }

    protected function makeUser(): User
    {
        return User::factory()->create([
            'email_verified_at' => now(),
            'is_blocked' => false,
            'otp_enabled' => false,
        ]);
    }

    protected function grantReadAll(User $user): void
    {
        Permission::findOrCreate(self::READ_ALL_PERMISSION, 'api');
        $user->givePermissionTo(self::READ_ALL_PERMISSION);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $user->unsetRelation('permissions');
    }

    protected function note(User $owner, string $title, bool $public = false): RlsNote
    {
        return RlsNote::create(['user_id' => $owner->id, 'title' => $title, 'is_public' => $public]);
    }

    /**
     * Ids visible to the service role (= every row), to assert on persistence.
     *
     * @return list<int>
     */
    protected function allNoteIds(): array
    {
        return Rls::asService(fn () => RlsNote::orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all());
    }
}
