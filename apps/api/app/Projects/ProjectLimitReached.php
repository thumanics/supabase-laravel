<?php

declare(strict_types=1);

namespace App\Projects;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * The project reached a limit set by the platform: the action is refused
 * (403 `project_limit_reached`), whoever asks.
 */
class ProjectLimitReached extends RuntimeException
{
    public function __construct(public readonly string $limit)
    {
        parent::__construct('Project limit reached: '.$limit);
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'message' => __('projects.limit_'.$this->limit),
            'code' => 'project_limit_reached',
            'limit' => $this->limit,
        ], 403);
    }
}
