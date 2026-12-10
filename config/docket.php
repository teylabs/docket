<?php

return [
    'connection' => null,
    'ttl' => 86400,
    'stale_after' => 3600,
    'poll_after_ms' => 2000,
    // The cache store that throttles polls (the run and the runs list). Null uses the app's default store; on a database
    // cache that is several queries per poll, so point it at redis; array turns throttling off (it lasts one request).
    'limiter_store' => env('DOCKET_LIMITER_STORE'),
    'output_link_ttl' => 600,
    'settle_seconds' => 30,
    'stream' => [
        'seconds' => 60,
        'heartbeat_seconds' => 15,
        'check_ms' => 1000,
    ],
    'runs' => [
        'limit' => 10,
        'max_limit' => 50,
        'scan' => 200,
        'linger_seconds' => 30,
        'max_linger_seconds' => 3600,
        'failed_linger_seconds' => 600,
        'slow_after' => 120,
        'timeout_after' => null,
        'idle_poll_ms' => 15000,
        'help_url' => null,
        'labels' => [],
        'reasons' => [
            'run.stalled' => 'It stopped responding.',
        ],
        'copy' => [
            'queued' => 'Waiting to start…',
            'running' => 'Working…',
            'slow' => 'Taking longer than usual',
            'timed_out' => 'Timed out',
            'finishing' => 'Finishing…',
            'succeeded' => 'Done',
            'partial' => 'Finished with some problems',
            'failed' => 'Something went wrong',
            'cancelled' => 'Cancelled',
            'reason' => 'Something went wrong.',
            'timed_out_reason' => 'This is taking much longer than expected. It may have stopped.',
            'empty' => 'Nothing running.',
            'output' => 'Open',
            'help' => 'Get help',
        ],
    ],
    // Notify a run's initiator in inertiaui/notifications' inbox when the run finishes (when that package is installed).
    // `default` turns it on for every top-level run; a run opts in or out with notify(). `category` is the inbox category.
    'notifications' => [
        'default' => false,
        'category' => 'runs',
    ],
    'max_depth' => 10,
    'expired_link' => [
        'url' => null,
        'label' => 'Back',
    ],
    'routes' => [
        'enabled' => true,
        'prefix' => 'docket',
        'middleware' => ['web'],
    ],
];
