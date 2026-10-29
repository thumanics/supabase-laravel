<?php

return [
    'model' => App\Models\JobStatus::class,
    // The package listeners are silenced: every job, Trackable ones included,
    // is recorded by App\Listeners\RecordJobHistory on the default connection.
    'event_manager' => App\Services\Jobs\NullJobStatusEventManager::class,
    'database_connection' => env('DB_CONNECTION', 'pgsql'),
];
