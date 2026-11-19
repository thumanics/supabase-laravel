<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Exceptions;

use RuntimeException;

/**
 * The CAPTCHA provider could not give an answer (outage, timeout, missing or
 * refused secret): neither a pass nor a failure of the person.
 */
class CaptchaUnavailable extends RuntimeException {}
