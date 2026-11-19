<?php

declare(strict_types=1);

namespace App\Services\Studio\Advisor\Rules;

use App\Services\Studio\Advisor\Finding;

/**
 * The server does not accept encrypted connections (`ssl` off). The
 * database stack switches it on with POSTGRES_SSL.
 */
final class SslOffRule extends BaseRule
{
    public function id(): string
    {
        return 'ssl_off';
    }

    public function category(): string
    {
        return self::SECURITY;
    }

    public function run(): array
    {
        $row = $this->rows("select current_setting('ssl') as ssl")[0] ?? null;

        if ($row === null || $row->ssl !== 'off') {
            return [];
        }

        return [new Finding(
            Finding::WARNING,
            'server',
            ['setting' => 'POSTGRES_SSL'],
            "-- On the database stack (production/postgres-ha) set POSTGRES_SSL=on and restart postgres.\n-- By hand, with a certificate and a key already in place:\nalter system set ssl = 'on';\nselect pg_reload_conf();",
        )];
    }
}
