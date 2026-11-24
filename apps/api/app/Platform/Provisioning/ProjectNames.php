<?php

declare(strict_types=1);

namespace App\Platform\Provisioning;

use App\Projects\Project;
use Illuminate\Contracts\Config\Repository as Config;

/**
 * Names of what a project owns in the cluster. Both the database and the
 * login role are <prefix><ref>, derived from the validated reference: a
 * caller never chooses them, so a project cannot aim at the database of the
 * platform or of another project.
 */
class ProjectNames
{
    private const ALPHABET = 'abcdefghijklmnopqrstuvwxyz0123456789';

    public function __construct(private readonly Config $config) {}

    public function database(string $ref): string
    {
        return $this->derive($ref);
    }

    public function role(string $ref): string
    {
        return $this->derive($ref);
    }

    public static function randomRef(): string
    {
        $ref = '';

        for ($i = 0; $i < 20; $i++) {
            $ref .= self::ALPHABET[random_int(0, 35)];
        }

        return $ref;
    }

    public static function isIdentifier(string $name): bool
    {
        return preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $name) === 1;
    }

    private function derive(string $ref): string
    {
        if (! Project::isValidRef($ref)) {
            throw new ProvisioningException('invalid_ref', 'The reference must be 20 characters a-z0-9.');
        }

        $prefix = (string) $this->config->get('projects.provisioning.name_prefix', 'p_');

        if (preg_match('/^[a-z_][a-z0-9_]{0,30}$/', $prefix) !== 1) {
            throw new ProvisioningException('invalid_prefix', 'projects.provisioning.name_prefix must be a short lower case identifier.');
        }

        return $prefix.$ref;
    }
}
