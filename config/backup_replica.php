<?php

return [
    'local_view' => (bool) env('BACKUP_REPLICA_LOCAL_VIEW', false),
    'publish' => (bool) env('BACKUP_REPLICA_PUBLISH', false),
    'pull' => (bool) env('BACKUP_REPLICA_PULL', false),
    'source_url' => env('BACKUP_REPLICA_SOURCE_URL'),
    'token' => env('BACKUP_REPLICA_TOKEN'),
    'root' => env('BACKUP_REPLICA_PATH', storage_path('app/backup-replica')),
    'timeout' => (int) env('BACKUP_REPLICA_TIMEOUT', 600),
    'source_keep' => 3,
    'private_directories' => [
        'storage/app/private/customer-debt',
        'storage/app/private/customer-debt-vouchers',
        'storage/app/private/customer-debt-cycles',
        'storage/app/private/supplier-debt',
        'storage/app/private/company-assets',
        'storage/app/private/asset-contracts',
    ],
    'database_keep' => (int) env('BACKUP_REPLICA_DATABASE_KEEP', 120),
    'full_keep' => (int) env('BACKUP_REPLICA_FULL_KEEP', 14),
];
