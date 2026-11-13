<?php

declare(strict_types=1);

namespace App\Services\Chat;

use Illuminate\Support\Facades\DB;

/**
 * Names of the accounts the chat shows (authors, members, people picker).
 *
 * `users` only lets a member read its own row, so the names come from the
 * SECURITY DEFINER functions chat.profiles() / chat.search_profiles() of
 * the migration create_chat_tables: id, first and last name, and whether
 * the account can still be talked to. Nothing else leaves the table.
 *
 * Scoped to the request: a profile is read once.
 *
 * @phpstan-type Profile array{id: int, first_name: string|null, last_name: string|null, active: bool}
 */
class ChatProfiles
{
    /** @var array<int, Profile|null> */
    private array $known = [];

    /**
     * @param  iterable<int|string|null>  $ids
     * @return array<int, Profile> keyed by id, unknown accounts left out
     */
    public function forIds(iterable $ids): array
    {
        $wanted = [];
        foreach ($ids as $id) {
            if ($id !== null && (int) $id > 0) {
                $wanted[(int) $id] = true;
            }
        }
        $wanted = array_keys($wanted);
        $missing = array_values(array_filter($wanted, fn (int $id): bool => ! array_key_exists($id, $this->known)));

        if ($missing !== []) {
            foreach ($missing as $id) {
                $this->known[$id] = null;
            }
            $rows = DB::select('select id, first_name, last_name, active from chat.profiles(?::bigint[])', [$this->pgArray($missing)]);
            foreach ($rows as $row) {
                $this->known[(int) $row->id] = $this->toProfile($row);
            }
        }

        $profiles = [];
        foreach ($wanted as $id) {
            if ($this->known[$id] !== null) {
                $profiles[$id] = $this->known[$id];
            }
        }

        return $profiles;
    }

    /**
     * @return Profile|null
     */
    public function find(?int $id): ?array
    {
        return $id === null ? null : ($this->forIds([$id])[$id] ?? null);
    }

    /**
     * The ids, among those given, of accounts that can be talked to
     * (verified, neither blocked nor banned).
     *
     * @param  iterable<int|string|null>  $ids
     * @return list<int>
     */
    public function activeIds(iterable $ids): array
    {
        return array_keys(array_filter($this->forIds($ids), fn (array $profile): bool => $profile['active']));
    }

    /**
     * Active accounts, the caller left out, whose name contains the term.
     *
     * @return list<Profile>
     */
    public function search(string $term, int $limit = 20): array
    {
        $rows = DB::select('select id, first_name, last_name, active from chat.search_profiles(?, ?)', [trim($term), $limit]);

        return array_map(fn (object $row): array => $this->toProfile($row), $rows);
    }

    /**
     * @return Profile
     */
    private function toProfile(object $row): array
    {
        return [
            'id' => (int) $row->id,
            'first_name' => $row->first_name,
            'last_name' => $row->last_name,
            'active' => (bool) $row->active,
        ];
    }

    /**
     * @param  list<int>  $ids
     */
    private function pgArray(array $ids): string
    {
        return '{'.implode(',', $ids).'}';
    }
}
