<?php

declare(strict_types=1);

namespace App\Services\Accounting;

use RuntimeException;

/**
 * A refusal of the accounting engine, with a stable `reason` the API and the
 * front translate (never a message to show as is).
 */
class AccountingException extends RuntimeException
{
    public const UNBALANCED = 'unbalanced';

    public const PERIOD_CLOSED = 'period_closed';

    public const INVALID_ACCOUNT = 'invalid_account';

    public const INVALID_ENTRY = 'invalid_entry';

    public const INVALID_JOURNAL = 'invalid_journal';

    public const NOT_VALIDATED = 'not_validated';

    public const ALREADY_VALIDATED = 'already_validated';

    public const ALREADY_REVERSED = 'already_reversed';

    public const NOT_REVERSIBLE = 'not_reversible';

    public function __construct(public readonly string $reason, string $message = '')
    {
        parent::__construct($message !== '' ? $message : $reason);
    }
}
