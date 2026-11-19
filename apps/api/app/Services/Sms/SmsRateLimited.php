<?php

declare(strict_types=1);

namespace App\Services\Sms;

use RuntimeException;

/**
 * The per-number or the global hourly cap of the SMS log is reached: nothing
 * was sent.
 */
class SmsRateLimited extends RuntimeException {}
