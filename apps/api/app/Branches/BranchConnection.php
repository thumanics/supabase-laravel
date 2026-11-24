<?php

declare(strict_types=1);

namespace App\Branches;

use App\Models\DatabaseBranch;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;

/**
 * The branch the Studio request works on, if any (scoped: one per request).
 *
 * A branch never replaces the default connection: accounts, sessions and the
 * activity log stay in the main database. It is one more connection
 * (`studio_branch`: the coordinates of the main one, with the database and
 * the role of the branch), which only the SQL editor, the schema designer
 * and the row policies ask for. Everything else (Data API included) never
 * hears of it.
 */
class BranchConnection
{
    public const NAME = 'studio_branch';

    private ?DatabaseBranch $branch = null;

    public function __construct(
        private readonly DatabaseManager $db,
        private readonly Config $config,
    ) {}

    public function activate(DatabaseBranch $branch): void
    {
        $this->configure($branch);
        $this->branch = $branch;
    }

    public function deactivate(): void
    {
        if ($this->branch === null) {
            return;
        }

        $this->branch = null;
        $this->db->purge(self::NAME);
        $this->config->offsetUnset('database.connections.'.self::NAME);
    }

    public function branch(): ?DatabaseBranch
    {
        return $this->branch;
    }

    public function active(): bool
    {
        return $this->branch !== null;
    }

    /** Name of the connection the Studio writes to: null (the default one) without a branch. */
    public function name(): ?string
    {
        return $this->branch === null ? null : self::NAME;
    }

    /** The connection the Studio works on: the branch, or the main database. */
    public function connection(?string $fallback = null): Connection
    {
        return $this->db->connection($this->name() ?? $fallback);
    }

    /**
     * Opens a connection to a branch outside a Studio request (diff, merge),
     * runs the callback, and closes it.
     *
     * @template T
     *
     * @param  callable(Connection): T  $callback
     * @return T
     */
    public function using(DatabaseBranch $branch, callable $callback): mixed
    {
        $name = self::NAME.'_work';
        $this->configure($branch, $name);

        try {
            return $callback($this->db->connection($name));
        } finally {
            $this->db->purge($name);
            $this->config->offsetUnset('database.connections.'.$name);
        }
    }

    private function configure(DatabaseBranch $branch, string $name = self::NAME): void
    {
        $main = (array) $this->config->get('database.connections.'.$this->config->get('database.default'));

        $this->config->set('database.connections.'.$name, array_merge($main, [
            'url' => null,
            'database' => $branch->db_name,
            'username' => $branch->db_username,
            'password' => $branch->db_password,
            'application_name' => 'studio-branch',
        ]));
        $this->db->purge($name);
    }
}
