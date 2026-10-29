<?php

namespace App\Providers;

use App\Listeners\RecordJobHistory;
use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;

class EventServiceProvider extends ServiceProvider
{
    /**
     * Queue events → job_statuses history of every job.
     *
     * @var list<class-string>
     */
    protected $subscribe = [
        RecordJobHistory::class,
    ];
}
