<?php

declare(strict_types=1);

namespace App\Services\Studio\Advisor\Rules;

use App\Services\Studio\Advisor\Finding;

/**
 * Superuser roles other than the expected ones (config
 * studio.advisor.expected_superusers).
 */
final class SuperuserRolesRule extends BaseRule
{
    public function id(): string
    {
        return 'superuser_roles';
    }

    public function category(): string
    {
        return self::SECURITY;
    }

    public function run(): array
    {
        /** @var list<string> $expected */
        $expected = array_values(array_map('strval', (array) $this->setting('expected_superusers', ['postgres'])));
        $not = $expected === [] ? '' : 'and rolname not in ('.$this->placeholders(count($expected)).')';

        $rows = $this->rows("select rolname as name, rolcanlogin as can_login from pg_roles where rolsuper {$not} order by rolname", $expected);

        return array_map(fn (object $row): Finding => new Finding(
            $row->can_login ? Finding::CRITICAL : Finding::WARNING,
            $row->name,
            ['role' => $row->name, 'login' => (bool) $row->can_login],
            'alter role '.$this->quote($row->name).' nosuperuser;',
        ), $rows);
    }
}
