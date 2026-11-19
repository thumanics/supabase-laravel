<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\SmsMessage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Deletes the entries of the SMS log (Studio > SMS) older than
 * studio.sms.retention_days. Scheduled daily (routes/console.php).
 */
class PruneSmsMessages extends Command
{
    protected $signature = 'sms:prune';

    protected $description = 'Purge the SMS log older than the retention period';

    public function handle(): int
    {
        if (! Schema::hasTable('sms_messages')) {
            return self::SUCCESS;
        }

        $days = max(1, (int) config('studio.sms.retention_days', 30));
        $deleted = SmsMessage::query()->where('created_at', '<', now()->subDays($days))->delete();

        $this->components->info("{$deleted} SMS log entrie(s) older than {$days} day(s) purged.");

        return self::SUCCESS;
    }
}
