<?php

use App\Modules\Shared\Support\ReleaseStamp;
use Illuminate\Filesystem\Filesystem;

/* The value kept pages carry for the code that drew them: it follows the content of the files, nothing else. */

it('changes with the content and the name of a file, and with nothing else', function (): void {
    $dir = sys_get_temp_dir().'/release-stamp-'.bin2hex(random_bytes(6));
    $files = new Filesystem;
    $files->ensureDirectoryExists($dir.'/lang');
    try {
        file_put_contents($dir.'/a.php', 'one');
        file_put_contents($dir.'/lang/vi.json', '{}');
        $first = ReleaseStamp::of([$dir]);

        touch($dir.'/a.php', time() + 60);
        expect(ReleaseStamp::of([$dir]))->toBe($first)->and(ReleaseStamp::of([$dir, $dir.'/missing']))->toBe($first);

        file_put_contents($dir.'/lang/vi.json', '{"a":"b"}');
        $second = ReleaseStamp::of([$dir]);
        rename($dir.'/a.php', $dir.'/b.php');
        expect($second)->not->toBe($first)->and(ReleaseStamp::of([$dir]))->not->toBe($second);
    } finally {
        $files->deleteDirectory($dir);
    }
});
