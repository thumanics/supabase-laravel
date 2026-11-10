<?php

declare(strict_types=1);

namespace Tests\Feature\Cron;

use Illuminate\Support\Carbon;

/**
 * POST /api/cron/preview: the next runs of a cron expression for the
 * administration form (nothing is stored), administrators only.
 */
class CronPreviewTest extends CronTestCase
{
    public function test_a_guest_and_a_member_are_refused(): void
    {
        $this->postJson('/api/cron/preview', ['schedule' => '* * * * *'])->assertStatus(401);

        $this->actAs($this->member);
        $this->postJson('/api/cron/preview', ['schedule' => '* * * * *'])
            ->assertStatus(403)
            ->assertJsonPath('error', 'forbidden');
    }

    public function test_an_administrator_previews_the_next_runs_in_the_timezone_of_the_job(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-10 12:00:00', 'UTC'));
        $this->actAs($this->admin);

        $this->postJson('/api/cron/preview', ['schedule' => '30 2 * * *', 'timezone' => 'Europe/Paris', 'count' => 3])
            ->assertOk()
            ->assertJsonPath('data.schedule', '30 2 * * *')
            ->assertJsonPath('data.timezone', 'Europe/Paris')
            ->assertJsonPath('data.next_runs', [
                '2026-11-11T01:30:00+00:00',
                '2026-11-12T01:30:00+00:00',
                '2026-11-13T01:30:00+00:00',
            ]);

        // Five runs by default, in the default timezone of the package.
        $this->postJson('/api/cron/preview', ['schedule' => '*/15 * * * *'])
            ->assertOk()
            ->assertJsonCount(5, 'data.next_runs')
            ->assertJsonPath('data.next_runs.0', '2026-11-10T12:15:00+00:00');

        $this->assertDatabaseCount('cron_jobs', 0);
    }

    public function test_the_expression_the_timezone_and_the_count_are_validated(): void
    {
        $this->actAs($this->admin);

        $this->postJson('/api/cron/preview', [])->assertStatus(422)->assertJsonValidationErrors(['schedule']);
        $this->postJson('/api/cron/preview', ['schedule' => '61 * * * *'])->assertStatus(422)->assertJsonValidationErrors(['schedule']);
        $this->postJson('/api/cron/preview', ['schedule' => '* * * * *', 'timezone' => 'Mars/Olympus', 'count' => 50])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['timezone', 'count']);
    }
}
