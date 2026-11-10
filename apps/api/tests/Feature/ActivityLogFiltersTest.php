<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * GET /api/activity-logs for the studio journal: an administrator filters
 * by author, event and page size; a member only ever sees its own actions,
 * whatever `causer_id` it sends.
 */
class ActivityLogFiltersTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['admin', 'user'] as $name) {
            Role::findOrCreate($name, 'api');
        }
        $this->admin = $this->makeUser('admin');
        $this->member = $this->makeUser('user');

        Activity::query()->delete();
        activity()->event('login')->causedBy($this->admin)->log('admin logged in');
        activity()->event('login')->causedBy($this->member)->log('member logged in');
        activity()->event('updated')->causedBy($this->member)->log('member updated a profile');
    }

    private function makeUser(string $role): User
    {
        $user = User::factory()->create(['email_verified_at' => now(), 'is_blocked' => false, 'otp_enabled' => false]);
        $user->assignRole($role);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }

    public function test_an_administrator_filters_by_author_event_and_page_size(): void
    {
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/activity-logs')->assertOk()->assertJsonCount(3, 'data');
        $this->getJson('/api/activity-logs?causer_id='.$this->member->id)->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/activity-logs?event=login')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/activity-logs?event=updated&causer_id='.$this->member->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.description', 'member updated a profile');
        $this->getJson('/api/activity-logs?per_page=2')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('pagination.total', 3)
            ->assertJsonPath('pagination.per_page', 2);
    }

    public function test_a_member_cannot_read_the_actions_of_somebody_else(): void
    {
        Sanctum::actingAs($this->member);

        $this->getJson('/api/activity-logs?causer_id='.$this->admin->id)
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonMissing(['description' => 'admin logged in']);
    }

    public function test_the_filters_are_validated(): void
    {
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/activity-logs?per_page=1000&causer_id=abc&date_debut=not-a-date')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['per_page', 'causer_id', 'date_debut']);
    }
}
