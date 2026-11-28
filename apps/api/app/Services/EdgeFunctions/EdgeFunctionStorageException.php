<?php

declare(strict_types=1);

namespace App\Services\EdgeFunctions;

use RuntimeException;

/**
 * The directory of the functions cannot be written (missing, not writable,
 * a rename refused): the deployment did not happen.
 */
class EdgeFunctionStorageException extends RuntimeException {}
