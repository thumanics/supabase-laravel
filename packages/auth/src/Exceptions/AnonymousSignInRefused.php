<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Exceptions;

use RuntimeException;

/**
 * The anonymous account cannot be created: the application refused it (its
 * "before user created" hook), or its users are not Eloquent models. The
 * message may be shown to the person.
 */
class AnonymousSignInRefused extends RuntimeException {}
