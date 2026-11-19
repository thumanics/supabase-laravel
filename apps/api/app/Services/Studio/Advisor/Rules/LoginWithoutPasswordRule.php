<?php

declare(strict_types=1);

namespace App\Services\Studio\Advisor\Rules;

use App\Services\Studio\Advisor\Finding;

/**
 * Roles that may log in and have no password. Reading the password column
 * needs a superuser (pg_authid): without one the rule is unavailable.
 */
final class LoginWithoutPasswordRule extends BaseRule
{
    public function id(): string
    {
        return 'login_without_password';
    }

    public function category(): string
    {
        return self::SECURITY;
    }

    public function run(): array
    {
        $rows = $this->rows(<<<'SQL'
            select rolname as name
            from pg_authid
            where rolcanlogin and rolpassword is null and rolname not like 'pg\_%'
            order by rolname
            SQL);

        return array_map(function (object $row): Finding {
            $name = $this->quote($row->name);

            return new Finding(
                Finding::WARNING,
                $row->name,
                ['role' => $row->name],
                "alter role {$name} nologin;\n-- or give it a password:\n-- alter role {$name} with password '<a long random password>';",
            );
        }, $rows);
    }
}
