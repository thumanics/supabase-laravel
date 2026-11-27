<?php

declare(strict_types=1);

namespace Tests\Feature;

use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The sidebar draws each entry with a file of the two-tone Material set the
 * front ships: an icon that is not in the set is a 404 and an error in the
 * browser console on every page.
 */
class MenuIconsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_every_menu_icon_is_a_file_of_the_front(): void
    {
        $icons = base_path('../web/src/assets/img/icons/material-design-icons/two-tone');

        if (! is_dir($icons)) {
            $this->markTestSkipped('The front is not next to the API here.');
        }

        $this->seed(ReferenceDataSeeder::class);

        $missing = DB::table('menus')
            ->whereNotNull('icon')
            ->pluck('icon', 'slug')
            ->reject(static fn (string $icon): bool => is_file($icons.'/'.$icon.'.svg'))
            ->all();

        $this->assertSame([], $missing, 'menu entries whose icon the front does not ship');
    }
}
