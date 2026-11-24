<?php

declare(strict_types=1);

namespace App\Projects\Scheduling;

use App\Projects\ProjectContext;
use Illuminate\Console\Scheduling\Event;

/**
 * The lock name of a scheduled event inside a project: prefixed by the
 * reference of the project, so `withoutOverlapping` / `onOneServer` of one
 * project never block another one, whatever the cache store (the key prefix
 * of the project comes on top where the store has one). Outside a project,
 * and in single mode, the event is returned untouched.
 */
final class ProjectMutexName
{
    public static function scope(Event $event): Event
    {
        $context = app(ProjectContext::class);

        if (! $context->isRegistry() || $context->depth() === 0) {
            return $event;
        }

        $name = 'project-'.$context->current()->ref.DIRECTORY_SEPARATOR.$event->mutexName();

        return (clone $event)->createMutexNameUsing($name);
    }
}
