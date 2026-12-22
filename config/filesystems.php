<?php

/*
 * STORAGE_TYPE: where uploaded task files go (the 'spaces' disk used across the app).
 *   space = the live DigitalOcean Spaces bucket (default)
 *   local = a folder on this machine (storage/app/spaces); the bucket is only read, never changed
 */
$storageType = match (strtolower(trim((string) env('STORAGE_TYPE', 'space')))) {
    '', 'space', 'spaces' => 'space',
    'local' => 'local',
    default => throw new InvalidArgumentException('STORAGE_TYPE in .env must be "space" or "local".'),
};

$bucket = [
    'driver' => 's3',
    'key' => env('DO_SPACES_KEY'),
    'secret' => env('DO_SPACES_SECRET'),
    'region' => env('DO_SPACES_REGION'),
    'bucket' => env('DO_SPACES_BUCKET'),
    'endpoint' => env('DO_SPACES_ENDPOINT'),
    'url' => env('DO_SPACES_CDN_URL'),
    'use_path_style_endpoint' => false,
    'visibility' => 'public',
    'throw' => true,
];

return [

    'storage_type' => $storageType,

    'default' => env('FILESYSTEM_DISK', 'local'),

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => true,
            'throw' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => env('APP_URL').'/storage',
            'visibility' => 'public',
            'throw' => false,
        ],

        'spaces' => $storageType === 'local' ? [
            'driver' => 'local-spaces',
            'root' => storage_path('app/spaces'),
            'bucket' => env('DO_SPACES_BUCKET') ? $bucket : null,
            'visibility' => 'public',
            'throw' => true,
        ] : $bucket,

    ],

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];