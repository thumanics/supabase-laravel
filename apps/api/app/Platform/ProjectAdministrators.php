<?php

declare(strict_types=1);

namespace App\Platform;

use App\Models\Platform\PlatformProject;
use App\Models\User;
use App\Platform\Provisioning\ProvisioningException;
use App\Projects\Project;
use App\Projects\ProjectContext;
use App\Projects\ProjectLimitReached;
use App\Projects\ProjectRegistry;
use App\Projects\ProjectUserGuard;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * The administrators of a project, created from the platform: a user with
 * the `admin` role in the database of the project (never a platform
 * administrator, never an account of another project). The password is
 * generated here and returned once; nothing keeps or logs it.
 *
 * The account is created through Eloquent inside the project, so the limit
 * of accounts of the project (App\Projects\ProjectLimits, and the trigger of
 * ProjectUserGuard) applies as it does to every other creation.
 */
class ProjectAdministrators
{
    /** Role of App\Models\User the administrator receives (RoleSeeder). */
    public const ROLE = 'admin';

    public function __construct(
        private readonly ProjectContext $context,
        private readonly ProjectRegistry $registry,
    ) {}

    public static function normalizeEmail(string $email): string
    {
        return strtolower(trim($email));
    }

    public static function isValidEmail(string $email): bool
    {
        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false && mb_strlen($email) <= 255;
    }

    /**
     * Creates the administrator and returns its password, shown once by the
     * caller.
     *
     * @throws ProvisioningException invalid_email, invalid_transition, project_protected, project_not_seeded, email_taken, project_limit_reached
     */
    public function create(PlatformProject $project, string $email, ?string $name = null): string
    {
        if (! $this->context->isRegistry()) {
            throw new ProvisioningException('registry_mode_required', 'Creating the administrator of a project needs PROJECTS_MODE=registry.');
        }

        $email = self::normalizeEmail($email);

        if (! self::isValidEmail($email)) {
            throw new ProvisioningException('invalid_email', 'The e-mail is not valid.');
        }

        if (! in_array($project->status, [Project::STATUS_ACTIVE, Project::STATUS_SUSPENDED], true)) {
            throw new ProvisioningException('invalid_transition', "A project that is {$project->status} has no database to create an administrator in.");
        }

        $project->unsetRelation('domains')->unsetRelation('origins');

        // The accounts of the installation come from its own initialisation (app:init), never from here.
        if ($this->context->isInstallation($this->registry->toProject($project))) {
            throw new ProvisioningException('project_protected', 'The installation is not a hosted project: its administrator is created by its own initialisation.');
        }

        [$firstName, $lastName] = $this->names($name);
        $password = Str::password(24, symbols: false);

        try {
            $this->context->run($this->registry->toProject($project), function () use ($email, $firstName, $lastName, $password): void {
                $this->insert($email, $firstName, $lastName, $password);
            });
        } catch (ProjectLimitReached) {
            throw $this->limitReached();
        } catch (QueryException $e) {
            if (ProjectUserGuard::translate($e) instanceof ProjectLimitReached) {
                throw $this->limitReached();
            }

            throw $e;
        }

        return $password;
    }

    /** On the database of the project being served. */
    private function insert(string $email, string $firstName, string $lastName, string $password): void
    {
        $registrar = app(PermissionRegistrar::class);
        $registrar->forgetCachedPermissions();

        $role = Role::query()->where('name', self::ROLE)->where('guard_name', 'api')->first();

        if ($role === null) {
            throw new ProvisioningException('project_not_seeded', 'The project has no admin role: run php artisan projects:migrate on it first (it brings the reference data).');
        }

        (new User)->getConnection()->transaction(function () use ($email, $firstName, $lastName, $password, $role): void {
            if (User::query()->whereRaw('lower(email) = ?', [$email])->exists()) {
                throw new ProvisioningException('email_taken', 'A user of this project already has this e-mail.');
            }

            // The cast of the model hashes the password, once.
            $user = new User([
                'first_name' => $firstName,
                'last_name' => $lastName,
                'photo' => '',
                'email' => $email,
                'password' => $password,
            ]);
            // A guarded column: the sign-in refuses an unverified account.
            $user->forceFill(['email_verified_at' => Carbon::now()])->save();
            $user->assignRole($role);
        });

        $registrar->forgetCachedPermissions();
    }

    /**
     * `users.first_name` and `last_name` are required (50 characters each).
     *
     * @return array{string, string}
     */
    private function names(?string $name): array
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', (string) $name));

        if ($name === '') {
            return ['Admin', 'Administrator'];
        }

        $first = Str::before($name, ' ');
        $last = Str::contains($name, ' ') ? Str::after($name, ' ') : 'Administrator';

        return [mb_substr($first, 0, 50), mb_substr($last, 0, 50)];
    }

    private function limitReached(): ProvisioningException
    {
        return new ProvisioningException('project_limit_reached', 'The limit of accounts of this project (max_users) is reached.');
    }
}
