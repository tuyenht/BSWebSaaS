<?php

declare(strict_types=1);

/*
 * platform_notifications has no RLS, so only the code decides whose notices a query reads. One reader
 * (PlatformNotificationFeed), one sender (PlatformNotify) and the daily clean-up may query it; any other
 * file may only hold a notice the reader gave it.
 */

it('lets only the reader, the sender and the clean-up query the console\'s notices', function (): void {
    $root = dirname(__DIR__, 2);
    $may = [
        'app/Modules/Notifications/Console/PrunePlatformNotifications.php',
        'app/Modules/Notifications/Support/PlatformNotificationFeed.php',
        'app/Modules/Notifications/Support/PlatformNotify.php',
    ];
    $hits = [];
    foreach (['app', 'routes', 'bootstrap/app.php', 'database/seeders'] as $where) {
        $files = is_file("{$root}/{$where}") ? [new SplFileInfo("{$root}/{$where}")]
            : new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/{$where}", FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (! str_ends_with($file->getPathname(), '.php')) {
                continue;
            }
            $code = '';
            foreach (token_get_all((string) file_get_contents($file->getPathname())) as $token) {
                $code .= is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $token[1]) : $token;
            }
            if (preg_match('/\bPlatformNotification::(?!class)|new PlatformNotification\b|platform_notifications/', $code) === 1
                || (preg_match('/\bPlatformNotification::class/', $code) === 1)) {
                $hits[] = substr($file->getPathname(), strlen($root) + 1);
            }
        }
    }
    sort($hits);

    expect($hits)->toBe($may);
});
