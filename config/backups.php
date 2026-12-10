<?php

return [
    'database_connection' => env('BACKUP_DATABASE_CONNECTION'),
    'mysql_dump_binary' => env('BACKUP_MYSQL_DUMP_BINARY', 'mysqldump'),
    'postgres_dump_binary' => env('BACKUP_POSTGRES_DUMP_BINARY', 'pg_dump'),
    'mysql_client_binary' => env('BACKUP_MYSQL_CLIENT_BINARY', 'mysql'),
    'postgres_client_binary' => env('BACKUP_POSTGRES_CLIENT_BINARY', 'psql'),
    'encryption_key' => env('BACKUP_ENCRYPTION_KEY'),
    'storage_roots' => [
        'storage/app/private/businesses' => 'app/private/businesses',
        'storage/app/private/admin' => 'app/private/admin',
        'storage/app/private/member' => 'app/private/member',
        'storage/app/public' => 'app/public',
    ],
    's3' => [
        'key' => env('BACKUP_S3_ACCESS_KEY'),
        'secret' => env('BACKUP_S3_SECRET_KEY'),
        'region' => env('BACKUP_S3_REGION'),
        'bucket' => env('BACKUP_S3_BUCKET'),
        'endpoint' => env('BACKUP_S3_ENDPOINT'),
        'use_path_style_endpoint' => (bool) env('BACKUP_S3_USE_PATH_STYLE_ENDPOINT', false),
    ],
];
