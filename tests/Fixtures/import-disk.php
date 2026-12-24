<?php

namespace App\Modules\Import\Actions;

/*
 * The disk an import writes its downloads to, full for a test that binds `test.disk-full` in the container.
 * Loaded by the test file, so before the import's first write in the process.
 */

function file_put_contents(string $path, string $bytes): int|false
{
    return app()->bound('test.disk-full') ? false : \file_put_contents($path, $bytes);
}
