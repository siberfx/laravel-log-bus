<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Default Log Store
    |--------------------------------------------------------------------------
    |
    | The store every log record is written to. MongoDB is the primary store
    | of this package; "sqlite" and "array" (in-memory, for tests) ship as
    | well, and you can register your own with LogBus::extend().
    |
    */

    'store' => env('LOG_BUS_STORE', 'mongodb'),

    /*
    |--------------------------------------------------------------------------
    | Fallback Store
    |--------------------------------------------------------------------------
    |
    | When the default store is unreachable, records are written to this
    | store instead so nothing is lost. Set to null to disable the fallback.
    |
    */

    'fallback' => env('LOG_BUS_FALLBACK', 'sqlite'),

    /*
    |--------------------------------------------------------------------------
    | Last Resort
    |--------------------------------------------------------------------------
    |
    | What happens when every store failed. "stderr" prints the records to
    | the process error stream (never to a file); "null" silently drops them.
    | You may also register a callback with LogBus::onFailure().
    |
    */

    'last_resort' => env('LOG_BUS_LAST_RESORT', 'stderr'),

    /*
    |--------------------------------------------------------------------------
    | Retry After (seconds)
    |--------------------------------------------------------------------------
    |
    | A store that just failed is skipped for this many seconds within the
    | same process, so a dead server does not slow down every write of a
    | long-running worker. Use 0 to retry on every write.
    |
    */

    'retry_after' => (int) env('LOG_BUS_RETRY_AFTER', 30),

    /*
    |--------------------------------------------------------------------------
    | Log Channel
    |--------------------------------------------------------------------------
    |
    | The package registers a ready-to-use logging channel, so the only thing
    | left to do is LOG_CHANNEL=log-bus. With "emergency_to_stderr" enabled,
    | Laravel's emergency logger (used when a channel cannot be built) also
    | stops writing storage/logs/laravel.log and prints to stderr instead.
    |
    */

    'channel' => [
        'register' => true,
        'name' => 'log-bus',
        'level' => env('LOG_BUS_LEVEL', env('LOG_LEVEL', 'debug')),
        'replace_placeholders' => true,
        'emergency_to_stderr' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Buffer
    |--------------------------------------------------------------------------
    |
    | Records are collected in memory and written in one batch: when the
    | buffer holds "size" records, when a record at or above "flush_level"
    | arrives, and always at the end of the request, command or queued job.
    | Use a size of 1 to write every record immediately.
    |
    */

    'buffer' => [
        'size' => (int) env('LOG_BUS_BUFFER_SIZE', 50),
        'flush_level' => env('LOG_BUS_FLUSH_LEVEL', 'error'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Queue
    |--------------------------------------------------------------------------
    |
    | Enable this to hand batches to a queued job instead of writing them
    | during the request. If dispatching fails, the batch is written directly.
    |
    */

    'queue' => [
        'enabled' => (bool) env('LOG_BUS_QUEUE', false),
        'connection' => env('LOG_BUS_QUEUE_CONNECTION'),
        'queue' => env('LOG_BUS_QUEUE_NAME'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Retention
    |--------------------------------------------------------------------------
    |
    | The "log-bus:prune" command deletes records older than this many days.
    | Schedule it daily. Set to null to keep records forever.
    |
    */

    'retention_days' => env('LOG_BUS_RETENTION_DAYS', 30),

    /*
    |--------------------------------------------------------------------------
    | Stores
    |--------------------------------------------------------------------------
    */

    'stores' => [

        'mongodb' => [
            'driver' => 'mongodb',
            'uri' => env('LOG_BUS_MONGODB_URI', 'mongodb://127.0.0.1:27017'),
            'database' => env('LOG_BUS_MONGODB_DATABASE', 'logs'),
            'collection' => env('LOG_BUS_MONGODB_COLLECTION', 'logs'),
            'options' => [
                'serverSelectionTimeoutMS' => 2000,
                'connectTimeoutMS' => 2000,
            ],
            'driver_options' => [],
        ],

        'sqlite' => [
            'driver' => 'sqlite',
            'database' => env('LOG_BUS_SQLITE_DATABASE', database_path('log-bus.sqlite')),
            'table' => env('LOG_BUS_SQLITE_TABLE', 'logs'),
            'busy_timeout' => 5000,
        ],

        'array' => [
            'driver' => 'array',
        ],

    ],

];
