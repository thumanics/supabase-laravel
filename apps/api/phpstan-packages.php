<?php

/*
 * Paths for phpstan-packages.neon: every ../../packages/<name>/src that exists.
 * `composer analyse:packages` skips the run when there is none yet.
 */

$paths = glob(__DIR__.'/../../packages/*/src', GLOB_ONLYDIR) ?: [];

return [
    'parameters' => [
        'paths' => array_values($paths),
    ],
];
