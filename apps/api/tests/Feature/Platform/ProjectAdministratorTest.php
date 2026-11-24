<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use App\Models\Category;
use App\Models\Country;
use App\Models\Language;
use App\Models\Menu;
use App\Models\Platform\PlatformProject;
use App\Models\Platform\ProjectOperation;
use App\Models\User;
use App\Platform\Provisioning\ArtisanProjectSeeder;
use App\Projects\Auth\ProjectKeyManager;
use App\Projects\ProjectContext;
use App\Projects\ProjectRegistry;
use App\Projects\ProjectSecrets;
use Database\Seeders\MenuDescriptionSeeder;
use Illuminate\Database\Seeder;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * The reference data of a project and its first administrator, on a project
 * that uses the database of the tests (everything is rolled back with the
 * test): what the real seeder writes, that it can run again, that it never
 * creates an account, and the `projects:admin:create` command with its
 * management API twin. ProjectFirstAdminRealTest does it once on a real
 * project database, where two projects really are two databases.
 */
class ProjectAdministratorTest extends PlatformApiTestCase
{
    private const HOST = 'a.projects.test';

    private const EMAIL = 'owner@customer.test';

    private PlatformProject $project;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();

        $this->project = $this->registerProject('a', self::HOST);
        app(ProjectSecrets::class)->put($this->project->id, ProjectSecrets::JWT_KEYS, app(ProjectKeyManager::class)->newKeyring());
    }

    protected function tearDown(): void
    {
        $this->app['env'] = 'testing';

        parent::tearDown();
    }

    private function seedProject(bool $onlyWhenMissing = false): bool
    {
        $seeded = $this->app->make(ArtisanProjectSeeder::class)->seed(
            $this->app->make(ProjectRegistry::class)->toProject($this->project->refresh()->unsetRelations()),
            $onlyWhenMissing,
        );
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $seeded;
    }

    /** @return array<string, int|string> */
    private function referenceData(): array
    {
        return [
            'roles' => Role::query()->count(),
            'permissions' => Permission::query()->count(),
            'role_permissions' => (string) DB::table('role_has_permissions')->selectRaw("coalesce(string_agg(role_id || ':' || permission_id, ',' order by role_id, permission_id), '') as pairs")->value('pairs'),
            'categories' => Category::query()->count(),
            'menus' => Menu::query()->count(),
            'countries' => Country::query()->count(),
            'languages' => Language::query()->count(),
            'translations' => DB::table('language_lines')->count(),
            'preferences' => DB::table('preferences')->count(),
            'users' => User::query()->count(),
        ];
    }

    /** @return array{int, string} exit code and output */
    private function createAdmin(string $email = self::EMAIL, ?string $name = null): array
    {
        $exit = Artisan::call('projects:admin:create', ['ref' => $this->project->ref, 'email' => $email] + ($name === null ? [] : ['--name' => $name]));

        return [$exit, Artisan::output()];
    }

    private function passwordIn(string $output): string
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $output)), static fn (string $line): bool => $line !== ''));
        $this->assertCount(3, $lines, $output);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{24}$/', $lines[1]);

        return $lines[1];
    }

    private function token(string $email, string $password): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('api');

        return $this->atHost(self::HOST)->json('POST', '/auth/v1/token?grant_type=password', [
            'email' => $email,
            'password' => $password,
            'device_name' => 'tests',
        ]);
    }

    public function test_the_seeding_gives_a_project_its_reference_data_and_can_run_again(): void
    {
        $this->assertSame(0, Role::query()->count());

        $this->assertTrue($this->seedProject());
        $first = $this->referenceData();

        $this->assertSame(['admin', 'user'], Role::query()->orderBy('name')->pluck('name')->all());
        $this->assertSame(4, $first['permissions']);
        $this->assertSame(4, Role::findByName('admin', 'api')->permissions()->count());
        $this->assertSame(['browse_admin_read'], Role::findByName('user', 'api')->permissions()->pluck('name')->all());
        $this->assertSame(5, $first['categories']);
        $this->assertTrue(Menu::query()->where('slug', 'home')->exists());
        $this->assertGreaterThan(20, $first['menus']);
        $this->assertGreaterThan(100, $first['countries']);
        $this->assertSame(3, $first['languages']);
        $this->assertGreaterThan(0, $first['translations']);
        $this->assertGreaterThan(0, $first['preferences']);
        $this->assertSame(0, $first['users'], 'reference data only: no account');

        // Replayed (a resumed provisioning): nothing more, nothing less.
        $this->assertTrue($this->seedProject());
        $this->assertSame($first, $this->referenceData());

        // What a migration asks: nothing for a project that has its roles.
        $this->assertFalse($this->seedProject(onlyWhenMissing: true));
        $this->assertSame($first, $this->referenceData());
    }

    public function test_the_admin_of_the_installation_is_never_created_in_a_project(): void
    {
        // What makes DatabaseSeeder create the admin of the installation.
        config(['services.admin.email' => 'installation-admin@example.test', 'services.admin.password' => 'Installation-Admin-1!']);
        $this->app['env'] = 'production';

        $this->assertTrue($this->seedProject());

        $this->assertSame(2, Role::query()->count());
        $this->assertSame(0, User::query()->count());
        $this->assertFalse(User::query()->where('email', 'installation-admin@example.test')->exists());
    }

    public function test_a_seeding_that_stops_half_way_leaves_nothing_and_is_done_in_full_the_next_time(): void
    {
        // The last seeder of the list fails: roles, permissions and menus were already written.
        $this->app->bind(MenuDescriptionSeeder::class, fn (): Seeder => new class extends Seeder
        {
            public function run(): void
            {
                throw new RuntimeException('the seeding stopped here');
            }
        });

        try {
            $this->seedProject();
            $this->fail('The seeding must fail.');
        } catch (RuntimeException $e) {
            $this->assertSame('the seeding stopped here', $e->getMessage());
        }

        $this->assertSame(0, Role::query()->count(), 'no role: the project still reads as never seeded');
        $this->assertSame(0, Menu::query()->count());

        // What the next `projects:migrate` asks.
        unset($this->app[MenuDescriptionSeeder::class]);
        $this->assertTrue($this->seedProject(onlyWhenMissing: true));
        $this->assertSame(2, Role::query()->count());
        $this->assertGreaterThan(20, Menu::query()->count());
        $this->assertSame(4, Role::findByName('admin', 'api')->permissions()->count());
    }

    public function test_the_command_creates_one_administrator_and_shows_its_password_once(): void
    {
        $this->seedProject();

        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event->message.' '.json_encode($event->context);
        });

        [$exit, $output] = $this->createAdmin(' Owner@Customer.test ', 'Awa  Ndiaye Diop');
        $this->assertSame(0, $exit, $output);

        $password = $this->passwordIn($output);
        $this->assertStringContainsString(self::EMAIL, $output);
        $this->assertStringContainsString($this->project->ref, $output);
        $this->assertStringContainsString(self::HOST, $output);
        $this->assertSame(1, substr_count($output, $password));

        $user = User::query()->where('email', self::EMAIL)->firstOrFail();
        $this->assertSame(1, User::query()->count());
        $this->assertSame(['Awa', 'Ndiaye Diop'], [$user->first_name, $user->last_name]);
        $this->assertTrue(Hash::check($password, (string) $user->password));
        $this->assertTrue($user->hasVerifiedEmail());
        $this->assertFalse((bool) $user->is_blocked);
        $this->assertSame(['admin'], $user->getRoleNames()->all());
        $this->assertTrue($user->hasPermissionTo('browse_admin_delete', 'api'));

        // Shown on the output, kept nowhere: neither a log nor the registry.
        foreach ($logged as $line) {
            $this->assertStringNotContainsString($password, $line);
        }
        $this->assertStringNotContainsString($password, (string) json_encode(ProjectOperation::query()->get()->toArray()));

        // The account signs in on the host of its project.
        $this->token(self::EMAIL, $password)->assertOk()->assertJsonPath('user.email', self::EMAIL)->assertJsonStructure(['access_token']);
        $this->token(self::EMAIL, 'not-the-password')->assertJsonMissingPath('access_token');
    }

    public function test_an_email_that_already_exists_in_the_project_is_refused(): void
    {
        $this->seedProject();

        [$exit, $first] = $this->createAdmin();
        $this->assertSame(0, $exit, $first);
        $password = $this->passwordIn($first);

        foreach ([self::EMAIL, 'OWNER@customer.test'] as $email) {
            [$exit, $output] = $this->createAdmin($email);
            $this->assertSame(1, $exit);
            $this->assertStringContainsString('already has this e-mail', $output);
        }

        $this->assertSame(1, User::query()->count());
        $this->assertTrue(Hash::check($password, (string) User::query()->firstOrFail()->password), 'the existing account keeps its password');
    }

    public function test_what_cannot_get_an_administrator_is_refused_with_a_reason(): void
    {
        [$exit, $output] = $this->createAdmin();
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('projects:migrate', $output, 'a project without its reference data has no admin role');

        $this->seedProject();

        [$exit, $output] = $this->createAdmin('not-an-email');
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('not valid', $output);

        $this->assertSame(1, Artisan::call('projects:admin:create', ['ref' => str_repeat('z', 20), 'email' => self::EMAIL]));
        $this->assertStringContainsString('No such project', Artisan::output());

        $this->project->forceFill(['status' => 'deleting'])->save();
        [$exit, $output] = $this->createAdmin();
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('deleting', $output);

        config(['projects.mode' => 'single']);
        $this->assertSame(1, $this->createAdmin()[0]);

        $this->assertSame(0, User::query()->count());
    }

    public function test_the_installation_never_gets_an_administrator_this_way(): void
    {
        $this->seedProject();
        $installation = app(ProjectContext::class)->base()->ref;
        $this->assertTrue(PlatformProject::query()->where('ref', $installation)->exists(), 'platform:install registered it');

        $exit = Artisan::call('projects:admin:create', ['ref' => $installation, 'email' => self::EMAIL]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('installation', Artisan::output());
        $this->assertSame(0, User::query()->where('email', self::EMAIL)->count());
    }

    public function test_the_limit_of_accounts_of_the_project_applies_to_its_administrators(): void
    {
        $this->seedProject();
        $this->api('PUT', "/projects/{$this->project->ref}/limits", ['limits' => ['max_users' => 1]])->assertOk();

        [$exit, $output] = $this->createAdmin();
        $this->assertSame(0, $exit, $output);

        [$exit, $output] = $this->createAdmin('second@customer.test');
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('max_users', $output);
        $this->assertSame(1, User::query()->count());

        $this->api('POST', "/projects/{$this->project->ref}/admins", ['email' => 'second@customer.test'])
            ->assertStatus(403)
            ->assertJsonPath('error', 'project_limit_reached');
    }

    public function test_the_management_api_creates_an_administrator_and_answers_its_password_once(): void
    {
        $this->seedProject();

        $response = $this->api('POST', "/projects/{$this->project->ref}/admins", ['email' => 'Owner@Customer.test', 'name' => 'Awa Ndiaye'])
            ->assertStatus(201)
            ->assertJsonPath('data.email', self::EMAIL);
        $password = (string) $response->json('data.password');

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{24}$/', $password);
        $this->assertTrue(User::query()->where('email', self::EMAIL)->firstOrFail()->hasRole('admin'));
        $this->token(self::EMAIL, $password)->assertOk();

        // Journal of the project: the change, never the password.
        $operation = ProjectOperation::query()->where('project_id', $this->project->id)->where('type', 'admin_create')->firstOrFail();
        $this->assertSame('done', $operation->status);
        $this->assertStringNotContainsString($password, $this->api('GET', "/projects/{$this->project->ref}/operations")->assertOk()->getContent());

        $this->api('POST', "/projects/{$this->project->ref}/admins", ['email' => self::EMAIL])->assertStatus(409)->assertJsonPath('error', 'email_taken');
        $this->api('POST', "/projects/{$this->project->ref}/admins", ['email' => 'nope'])->assertStatus(422)->assertJsonPath('error', 'validation_failed');
        $this->api('POST', '/projects/'.str_repeat('z', 20).'/admins', ['email' => self::EMAIL])->assertNotFound();
        $this->atHost(self::HOST)->postJson("/platform/v1/projects/{$this->project->ref}/admins", ['email' => 'x@customer.test'])->assertNotFound();
        $this->assertSame(1, User::query()->count());
    }
}
