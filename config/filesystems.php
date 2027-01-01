<?php

// The time limits of every call to the R2 disks below. None holds the whole call: a large file on a slow line
// takes as long as it needs while it moves.
//  - connect_timeout: seconds to reach the storage, its name lookup included;
//  - LOW_SPEED: a call over which nothing moved, either way, for $still seconds is given up, the wait for an
//    answer included. cURL takes its speed over the last few seconds, so a call that had moved something first
//    (an upload) is given up some 6 seconds later than that.
// A call given up is tried once more (the SDK's own number is three times). Pages use the media and the lead
// files: 8 seconds are far more than the storage needs to take or copy one of them, and a call that stands still
// twice still ends after 2 × 14 seconds, within what a page may take (octane.max_execution_time). Only jobs and
// commands call the disk of the exports: its files are large, and putting their parts together may take longer.
$storageHttp = static fn (int $still): array => [
    'connect_timeout' => 3,
    'curl' => [CURLOPT_LOW_SPEED_LIMIT => 1, CURLOPT_LOW_SPEED_TIME => $still],
];
$storageRetries = 1;

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => true,
            'throw' => false,
            'report' => false,
        ],

        // Livewire's temporary uploads (config/livewire.php): the files a screen receives before it
        // reads them (the redirect import's CSV), on this server and apart from every other file, so
        // the hourly `uploads:purge-temporary` empties only them. Never served.
        'livewire-tmp' => [
            'driver' => 'local',
            'root' => storage_path('app/livewire-tmp'),
            'throw' => false,
            'report' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => rtrim(env('APP_URL', 'http://localhost'), '/').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => false,
            'report' => false,
        ],

        // Cloudflare R2 (S3-compatible) — media storage; assets served via the R2 public URL.
        'r2' => [
            'driver' => 's3',
            'key' => env('R2_ACCESS_KEY_ID'),
            'secret' => env('R2_SECRET_ACCESS_KEY'),
            'region' => env('R2_REGION', 'auto'),
            'bucket' => env('R2_BUCKET'),
            'endpoint' => env('R2_ENDPOINT'),
            'url' => env('R2_PUBLIC_URL'),
            'use_path_style_endpoint' => true,
            // aws-sdk-php 3.337+ adds a default CRC32 checksum to PutObject. On a PRESIGNED PUT the
            // browser supplies the body, so the SDK cannot compute the checksum at sign time and R2
            // rejects the upload. Only checksum when the operation actually requires it (the upload
            // is still authenticated by the presigned signature); also covers server-side puts.
            'request_checksum_calculation' => 'when_required',
            'response_checksum_validation' => 'when_required',
            'http' => $storageHttp(8),
            'retries' => $storageRetries,
            'throw' => false,
            'report' => false,
        ],

        // The files visitors send with a lead (CVs, drawings): PRIVATE, never served by the public
        // media Worker on files.baoson.net. Same R2 account as media; its own bucket when
        // FORMS_FILES_BUCKET is set, else the media bucket under the `_private/` root, a first
        // segment the Worker never serves (keys starting with "_", deploy/media-worker/src/keys.js),
        // and the keys carry no extension, which it never serves either. Read only through a
        // 60-second signed link, after the permission check and the audit row
        // (LeadFileDownloadController).
        'leads' => [
            'driver' => 's3',
            'key' => env('R2_ACCESS_KEY_ID'),
            'secret' => env('R2_SECRET_ACCESS_KEY'),
            'region' => env('R2_REGION', 'auto'),
            'bucket' => env('FORMS_FILES_BUCKET', env('R2_BUCKET')),
            'endpoint' => env('R2_ENDPOINT'),
            'root' => env('FORMS_FILES_ROOT', '_private'),
            'visibility' => 'private',
            'use_path_style_endpoint' => true,
            'request_checksum_calculation' => 'when_required',
            'response_checksum_validation' => 'when_required',
            'http' => $storageHttp(8),
            'retries' => $storageRetries,
            'throw' => false,
            'report' => false,
        ],

        // The files a website takes its own content out with, each kept 24 hours: PRIVATE, in the same place as
        // the visitors' files above and under a prefix of its own (`exports/`, SiteExportStorage).
        'exports' => [
            'driver' => 's3',
            'key' => env('R2_ACCESS_KEY_ID'),
            'secret' => env('R2_SECRET_ACCESS_KEY'),
            'region' => env('R2_REGION', 'auto'),
            'bucket' => env('FORMS_FILES_BUCKET', env('R2_BUCKET')),
            'endpoint' => env('R2_ENDPOINT'),
            'root' => env('FORMS_FILES_ROOT', '_private'),
            'visibility' => 'private',
            'use_path_style_endpoint' => true,
            'request_checksum_calculation' => 'when_required',
            'response_checksum_validation' => 'when_required',
            'http' => $storageHttp(30),
            'retries' => $storageRetries,
            'throw' => false,
            'report' => false,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
