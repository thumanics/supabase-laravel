<?php

declare(strict_types=1);

namespace App\Services\Mail;

use RuntimeException;

/**
 * A template that cannot be saved or rendered: `errors()` lists every problem
 * found (unknown variable, unclosed tag, invalid URL...).
 */
class TemplateException extends RuntimeException
{
    /**
     * @param  list<string>  $errors
     */
    public function __construct(private readonly array $errors)
    {
        parent::__construct(implode(' ', $errors));
    }

    /**
     * @return list<string>
     */
    public function errors(): array
    {
        return $this->errors;
    }
}
