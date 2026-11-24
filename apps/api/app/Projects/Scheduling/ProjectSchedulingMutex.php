<?php

declare(strict_types=1);

namespace App\Projects\Scheduling;

use DateTimeInterface;
use Illuminate\Console\Scheduling\CacheSchedulingMutex;
use Illuminate\Console\Scheduling\Event;

/**
 * `onOneServer` locks, one name per project (see ProjectMutexName).
 */
class ProjectSchedulingMutex extends CacheSchedulingMutex
{
    public function create(Event $event, DateTimeInterface $time)
    {
        return parent::create(ProjectMutexName::scope($event), $time);
    }

    public function exists(Event $event, DateTimeInterface $time)
    {
        return parent::exists(ProjectMutexName::scope($event), $time);
    }
}
