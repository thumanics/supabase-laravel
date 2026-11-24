<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Platform\PlatformSession;
use App\Models\Platform\PlatformUser;
use App\Platform\Console\PlatformAuth;
use App\Projects\RegistryDatabase;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Creates an administrator of the platform (console only, never a user of a
 * project). The password is generated and shown once; the authenticator
 * (TOTP, mandatory) is enrolled at the first sign-in.
 *
 * `--reset`: new password for an existing administrator, its authenticator
 * forgotten, its lock lifted and its sessions ended.
 */
class PlatformAdminCreate extends Command
{
    protected $signature = 'platform:admin:create {email : E-mail of the administrator} {--name= : Display name} {--reset : Reset the password and the authenticator of an existing administrator}';

    protected $description = 'Create a platform administrator (password shown once, TOTP enrolled at first sign-in)';

    public function handle(PlatformAuth $auth): int
    {
        if (! app(RegistryDatabase::class)->isSafe()) {
            $this->error(RegistryDatabase::refusal());

            return self::FAILURE;
        }

        $email = PlatformAuth::normalizeEmail((string) $this->argument('email'));

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || mb_strlen($email) > 255) {
            $this->error('The e-mail is not valid.');

            return self::FAILURE;
        }

        $name = trim((string) ($this->option('name') ?: Str::before($email, '@')));
        $password = Str::password(24, symbols: false);
        $existing = PlatformUser::query()->where('email', $email)->first();

        if ($existing !== null && ! (bool) $this->option('reset')) {
            $this->error('This administrator already exists (use --reset to give it a new password).');

            return self::FAILURE;
        }

        if ($existing !== null) {
            $existing->forceFill([
                'password' => $password,
                'totp_secret' => null,
                'totp_confirmed_at' => null,
                'totp_last_counter' => null,
                'failed_attempts' => 0,
                'locked_until' => null,
                'disabled_at' => null,
            ])->save();
            PlatformSession::query()->where('platform_user_id', $existing->id)->delete();
        } else {
            $auth->createUser($email, mb_substr($name, 0, 255), $password);
        }

        $this->line('Platform administrator '.$email.($existing !== null ? ' reset' : ' created').'. The password is shown once, store it now:');
        $this->line($password);
        $this->line('The authenticator app is enrolled at the first sign-in on the console.');

        return self::SUCCESS;
    }
}
