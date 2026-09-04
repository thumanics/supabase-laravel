<?php

namespace App\Services\Metrics;

use RuntimeException;

/**
 * The file itself cannot be turned into rows: unreadable, empty, or missing a
 * mandatory column. Anything narrower (a bad date, an unknown metric) is a row
 * rejection, not a file failure.
 */
class UnreadableMetricFileException extends RuntimeException {}
