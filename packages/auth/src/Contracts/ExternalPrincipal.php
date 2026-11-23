<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Contracts;

/**
 * Marks an authenticated caller that is not an account of this application
 * (the bearer of a token signed by a trusted third-party issuer). It has no
 * device session, no factor and no ban here: the session middleware lets it
 * through at aal1 without looking any of them up.
 */
interface ExternalPrincipal {}
