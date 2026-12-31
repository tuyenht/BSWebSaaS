<?php

return [

    // Single switch point for media URLs (ADR-17 L0). cloudflare | imgproxy | static.
    // Under Octane, changing this env needs `config:clear` + `octane:reload` (config is boot-cached).
    'driver' => env('MEDIA_DRIVER', 'cloudflare'),

    // Storage disk media is written to (filesystems.php). r2/s3 → presigned direct upload;
    // local → upload proxied through Laravel (dev). The action reads this, not a hardcoded 'r2'.
    'disk' => env('MEDIA_DISK', 'r2'),

    // Whether the storage key starts with the website's permanent code ({code}/{slug}-{hash}.{ext},
    // ADR-17). True in multi-tenant SaaS: codes are unique over every website, so two websites never
    // share a key. False for a standalone exported single site: {collection}/{slug}-{hash}.{ext}.
    'tenant_prefix' => (bool) env('MEDIA_TENANT_PREFIX', true),

    // Opaque content-hash length embedded in the storage key (cache-bust + uniqueness; NOT the dedup
    // hash — that is the full 64-hex media.hash column). Media is public, so anti-enumerate is waived;
    // a collision only extends this length. Never below 4 (smaller values count as 4). Default 4.
    'url_hash_length' => (int) env('MEDIA_URL_HASH_LENGTH', 4),

    // Cloudflare Worker plane (cf.image reads ?w). Also the base for the `static` raw-master driver.
    'cloudflare' => [
        'base' => env('MEDIA_CF_BASE', 'https://files.baoson.net'),
    ],

    // Self-hosted imgproxy failover plane (L4, cold). key/salt are hex; verify the URL format
    // against the imgproxy version when this driver is activated (PR-5).
    'imgproxy' => [
        'base' => env('MEDIA_IMGPROXY_BASE'),
        'key' => env('IMGPROXY_KEY'),
        'salt' => env('IMGPROXY_SALT'),
        'source_bucket' => env('MEDIA_SOURCE_BUCKET', 's3://baoson-media'),
    ],

    // Google Drive's files (API v3): what is known of a chosen file and its bytes are asked for here alone
    // (GoogleDriveFiles). The person's access token goes with each request, so this is no setting.
    'google_drive_files_url' => 'https://www.googleapis.com/drive/v3/files',

    // Responsive width whitelist: the Worker rejects a width outside its own list, so a new one is deployed
    // there first (docs/runbooks/media-worker-deploy.md). Drives srcset. 768 serves a phone's full-width
    // picture (about 380 CSS px on a 1.75x to 2x screen), which would else take the 960 file.
    'widths' => [320, 640, 768, 960, 1280, 1600, 2048],

    // Days a soft-deleted (Thùng rác) master survives before media:purge-trash permanently deletes
    // it (row + R2 object). Manual "empty trash" / "delete permanently" purge immediately regardless.
    'trash_retention_days' => (int) env('MEDIA_TRASH_RETENTION_DAYS', 30),

    // The platform switch that refuses an upload once a website's library would pass its plan's
    // `media.storage_mb`. OFF until the plans' numbers are settled: every upload is still counted
    // (site_counters `media.bytes`) and the library shows the figure, but none is refused, and a
    // website above its plan sees the «Sắp đầy» card, never «hết dung lượng». Nothing is deleted.
    'storage_enforce' => (bool) env('MEDIA_STORAGE_ENFORCE', false),

    // A folder delete keeps what Hoàn tác needs (the files' ids) for a few minutes; a folder with
    // more files than this (Trash included) is deleted without Hoàn tác, and the question says so.
    'folder_undo_max_files' => (int) env('MEDIA_FOLDER_UNDO_MAX_FILES', 100000),

    // A folder with more files than this (Trash included) is not deleted inside the web request: a
    // queued job moves its files back to no folder in batches of folder_delete_batch_files (one
    // short tenant transaction each), then deletes it; such a delete has no Hoàn tác either (so the
    // lower of this and folder_undo_max_files is where Hoàn tác stops).
    'folder_delete_inline_max_files' => (int) env('MEDIA_FOLDER_DELETE_INLINE_MAX_FILES', 20000),
    'folder_delete_batch_files' => (int) env('MEDIA_FOLDER_DELETE_BATCH_FILES', 2000),

    // Demo seed sources: first folders of shared seed files the repository's seeders copy into
    // whichever website they seed. No website may delete an object under one of them, whichever
    // row or field names it (a permanent delete, or a moved row's old key), since every later
    // seeding needs it. Listed here so Media code names no website.
    'seed_folders' => ['an-vinh'],

];
