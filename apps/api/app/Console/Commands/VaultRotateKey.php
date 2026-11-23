<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Vault\MasterKeys;
use App\Services\Vault\Vault;
use Illuminate\Console\Command;

/**
 * Master key rotation of the vault: re-wraps every data key (current and kept
 * versions) under the current master key. Values are never decrypted nor
 * rewritten. Set the new VAULT_KEY (or APP_KEY) first and keep the former one
 * in VAULT_PREVIOUS_KEYS (or APP_PREVIOUS_KEYS) until this command succeeded.
 */
class VaultRotateKey extends Command
{
    protected $signature = 'vault:rotate-key';

    protected $description = 'Re-wrap the data keys of the secrets vault under the current master key';

    public function handle(Vault $vault, MasterKeys $keys): int
    {
        $result = $vault->rewrapAll();

        $this->info(sprintf('Master key %s: %d re-wrapped, %d already current, %d failed.', $keys->current()['id'], $result['rewrapped'], $result['current'], $result['failed']));

        if ($result['failed'] > 0) {
            $this->error('Some data keys could not be opened: add the former master key to VAULT_PREVIOUS_KEYS (or APP_PREVIOUS_KEYS) and run the command again.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
