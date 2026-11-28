<?php

declare(strict_types=1);

namespace Tests\Feature\Backup;

use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Tests\TestCase;

/**
 * `backup:run` without an archive password still runs (existing installs),
 * but production is told at every run that the zip is not encrypted.
 */
class UnencryptedBackupWarningTest extends TestCase
{
    public function test_production_without_a_password_is_warned(): void
    {
        $this->app['env'] = 'production';
        config(['backup.backup.password' => null]);
        Log::spy();

        $this->starting('backup:run');

        Log::shouldHaveReceived('warning')->once()
            ->withArgs(fn (string $message): bool => str_contains($message, 'BACKUP_ARCHIVE_PASSWORD'));
    }

    public function test_a_password_silences_the_warning(): void
    {
        $this->app['env'] = 'production';
        config(['backup.backup.password' => 'a-secret']);
        Log::spy();

        $this->starting('backup:run');

        Log::shouldNotHaveReceived('warning');
    }

    public function test_other_environments_and_other_commands_are_not_warned(): void
    {
        config(['backup.backup.password' => null]);
        Log::spy();

        $this->starting('backup:run');

        $this->app['env'] = 'production';
        $this->starting('backup:clean');

        Log::shouldNotHaveReceived('warning');
    }

    private function starting(string $command): void
    {
        event(new CommandStarting($command, new ArrayInput([]), new NullOutput));
    }
}
