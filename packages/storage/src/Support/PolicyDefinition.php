<?php

declare(strict_types=1);

namespace SupabaseLaravel\Storage\Support;

/**
 * One row of pg_policies on a storage table, as the Studio shows it.
 */
final readonly class PolicyDefinition
{
    /**
     * @param  list<string>  $roles
     */
    public function __construct(
        public string $table,
        public string $name,
        public string $command,
        public bool $permissive,
        public array $roles,
        public ?string $using,
        public ?string $withCheck,
    ) {}

    /**
     * @return array{table: string, name: string, command: string, permissive: bool, roles: list<string>, using: string|null, with_check: string|null}
     */
    public function toApi(): array
    {
        return [
            'table' => $this->table,
            'name' => $this->name,
            'command' => $this->command,
            'permissive' => $this->permissive,
            'roles' => $this->roles,
            'using' => $this->using,
            'with_check' => $this->withCheck,
        ];
    }
}
