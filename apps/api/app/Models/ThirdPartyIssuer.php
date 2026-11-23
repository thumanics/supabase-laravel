<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A token issuer an administrator trusts (Firebase, Auth0, Clerk, Cognito,
 * or any issuer of asymmetric JWTs): Studio > Fournisseurs d'identité >
 * Jetons tiers.
 *
 * @property string $id
 * @property string $name
 * @property string $issuer
 * @property string $jwks_url
 * @property list<string> $audiences
 * @property array{sub?: string, email?: ?string, role?: ?string} $claims
 * @property list<string> $allowed_roles
 * @property list<string> $tables
 * @property bool $storage
 * @property bool $enabled
 * @property ?int $updated_by
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 */
class ThirdPartyIssuer extends Model
{
    use HasUuids;

    protected $table = 'auth_third_party_issuers';

    protected $fillable = ['name', 'issuer', 'jwks_url', 'audiences', 'claims', 'allowed_roles', 'tables', 'storage', 'enabled', 'updated_by'];

    protected function casts(): array
    {
        return [
            'audiences' => 'array',
            'claims' => 'array',
            'allowed_roles' => 'array',
            'tables' => 'array',
            'storage' => 'boolean',
            'enabled' => 'boolean',
            'updated_by' => 'integer',
        ];
    }

    /** Name of the claim holding the subject, the e-mail or the role. */
    public function claimName(string $field, ?string $default = null): ?string
    {
        $name = $this->claims[$field] ?? null;

        return is_string($name) && $name !== '' ? $name : $default;
    }
}
