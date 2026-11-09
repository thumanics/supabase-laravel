<?php

use App\Models\JobStatus;
use App\Services\Jobs\NullJobStatusEventManager;

return [
    'model' => JobStatus::class,
    // The package listeners are silenced: every job, Trackable ones included,
    // is recorded by App\Listeners\RecordJobHistory on the default connection.
    'event_manager' => NullJobStatusEventManager::class,
    'database_connection' => env('DB_CONNECTION', 'pgsql'),
];
