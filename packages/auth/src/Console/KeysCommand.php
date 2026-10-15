<?php

namespace SupabaseLaravel\Auth\Console;

use Illuminate\Console\Command;
use SupabaseLaravel\Auth\Models\SigningKey;
use SupabaseLaravel\Auth\Services\KeyManager;

class KeysCommand extends Command
{
    protected $signature = 'supabase-auth:keys {action=list : list | generate | rotate}';

    protected $description = 'Manage the ES256 signing keys (standby -> current -> previous -> retired)';

    public function handle(KeyManager $keys): int
    {
        switch ($this->argument('action')) {
            case 'generate':
                $key = $keys->generateStandby();
                $this->info("Standby key {$key->id} generated (published in the JWKS, not signing yet).");
                break;
            case 'rotate':
                $key = $keys->rotate();
                $this->info("Key {$key->id} is now current; the previous one still verifies.");
                break;
            case 'list':
                break;
            default:
                $this->error('Unknown action: use list, generate or rotate.');

                return self::FAILURE;
        }

        $this->table(
            ['kid', 'status', 'alg', 'activated', 'retired'],
            SigningKey::query()->orderByDesc('created_at')->get()->map(fn (SigningKey $key) => [
                $key->id, $key->status, $key->algorithm,
                $key->activated_at?->toDateTimeString() ?? '-',
                $key->retired_at?->toDateTimeString() ?? '-',
            ])->all(),
        );

        return self::SUCCESS;
    }
}
