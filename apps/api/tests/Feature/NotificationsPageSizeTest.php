<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * GET /api/notifications: `per_page` comes from the query string and went
 * straight to paginate(), so one request could ask for every row of the
 * account at once (or for a size that is not a number).
 */
class NotificationsPageSizeTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return iterable<string, array{mixed, int}>
     */
    public static function sizes(): iterable
    {
        yield 'default' => [null, 10];
        yield 'asked' => [25, 25];
        yield 'too large' => [100000, 100];
        yield 'zero' => [0, 1];
        yield 'negative' => [-5, 1];
        yield 'not a number' => ['all', 10];
    }

    #[DataProvider('sizes')]
    public function test_the_page_size_is_bounded(mixed $asked, int $expected): void
    {
        Sanctum::actingAs(User::factory()->create());

        $response = $this->getJson('/api/notifications'.($asked === null ? '' : '?per_page='.$asked))->assertOk();

        $this->assertSame($expected, (int) $response->json('meta.per_page'));
    }
}
