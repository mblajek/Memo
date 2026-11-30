<?php

use Illuminate\Support\Env;

return [
    'default' => 'mariadb',
    'migrations' => 'migrations',
    'connections' => [
        'db_dumps' => [
            'driver' => 'sqlite',
            'database' => Env::get('APP_DB_DUMP_PATH')
                ? (Env::getOrFail('APP_DB_DUMP_PATH') . '/db_dumps.db') : null,
        ],
        // The queue of dumps and restores, see DatabaseQueue.
        'queue' => [
            'driver' => 'sqlite',
            'database' => Env::get('APP_DB_DUMP_PATH')
                ? (Env::getOrFail('APP_DB_DUMP_PATH') . '/queue.db') : null,
            'busy_timeout' => 10_000,
        ],
        'integration_events' => [
            'driver' => 'sqlite',
            'database' => Env::get('APP_EVENTS_DB_PATH')
                ? (Env::getOrFail('APP_EVENTS_DB_PATH') . '/integration_events.db') : null,
        ],
        'mariadb' => [
            'driver' => 'mariadb',
            'host' => Env::get('DB_HOST', 'localhost'),
            'port' => Env::get('DB_PORT'),
            'database' => Env::getOrFail('DB_DATABASE'),
            'username' => Env::getOrFail('DB_USERNAME'),
            'password' => Env::getOrFail('DB_PASSWORD'),
            'unix_socket' => Env::get('DB_SOCKET'),
            'charset' => 'utf8mb4',
            'collation' => Env::get('DB_COLLATION', 'utf8mb4_0900_ai_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => (Env::get('DB_HOST') && extension_loaded('pdo_mysql')) ? [ // no array_filter
                \Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT => (bool)Env::get('DB_SSL_VERIFY', true),
                \Pdo\Mysql::ATTR_SSL_CA => null,
            ] : [/* no encryption for unix socket connection */],
        ],
    ],
];
