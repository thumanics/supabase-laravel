<?php

declare(strict_types=1);

namespace App\Services\OAuth;

use App\Models\OAuthClient;

/**
 * A validated authorization request: the client, the exact redirect_uri it
 * registered (or its loopback variant), the scopes still grantable and the PKCE challenge.
 */
final class AuthorizationRequest
{
    /**
     * @param  list<string>  $scopes
     */
    public function __construct(
        public readonly OAuthClient $client,
        public readonly string $redirectUri,
        public readonly array $scopes,
        public readonly ?string $state,
        public readonly string $codeChallenge,
    ) {}
}
