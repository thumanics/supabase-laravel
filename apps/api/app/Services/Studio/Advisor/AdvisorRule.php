<?php

declare(strict_types=1);

namespace App\Services\Studio\Advisor;

/**
 * One check of the Studio advisor. A rule only reads: it returns findings,
 * and the suggested fix it puts in a finding is text that is never run.
 * A rule that cannot run (missing privilege, missing extension) throws
 * RuleUnavailable, or any Throwable: the advisor then reports the rule as
 * unavailable instead of failing.
 */
interface AdvisorRule
{
    public const SECURITY = 'security';

    public const PERFORMANCE = 'performance';

    /** Stable identifier, also the key of the texts of the page and of the dismissals. */
    public function id(): string;

    /** `security` or `performance`. */
    public function category(): string;

    /**
     * @return list<Finding>
     *
     * @throws RuleUnavailable
     */
    public function run(): array;
}
