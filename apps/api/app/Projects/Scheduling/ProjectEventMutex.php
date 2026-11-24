<?php

declare(strict_types=1);

namespace App\Projects\Scheduling;

use Illuminate\Console\Scheduling\CacheEventMutex;
use Illuminate\Console\Scheduling\Event;

/**
 * `withoutOverlapping` locks, one name per project (see ProjectMutexName).
 */
class ProjectEventMutex extends CacheEventMutex
{
    public function create(Event $event)
    {
        return parent::create(ProjectMutexName::scope($event));
    }

    public function exists(Event $event)
    {
        return parent::exists(ProjectMutexName::scope($event));
    }

    public function forget(Event $event)
    {
        parent::forget(ProjectMutexName::scope($event));
    }
}
