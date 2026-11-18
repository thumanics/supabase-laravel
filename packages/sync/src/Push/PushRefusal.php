<?php

declare(strict_types=1);

namespace SupabaseLaravel\Sync\Push;

use SupabaseLaravel\Rest\Exceptions\RestException;

/**
 * A refusal decided from the mutation alone (a column that may not change, a
 * base that is missing), before the database is asked anything: the same
 * mutation always gets the same answer, so it is never ledgered.
 */
class PushRefusal extends RestException {}
