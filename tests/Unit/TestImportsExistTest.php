<?php

declare(strict_types=1);

/*
 * A test that imports a class which does not exist either stops when it reaches the name, or, where the name is
 * only compared (`X::class` in an assertion that something was not sent), passes without checking anything.
 * Larastan does not read tests/, so the names are checked here: `App\…` maps to app/… (PSR-4).
 */

/** @return list<string> the imported App names of $source that have no file under $app */
function tieMissing(string $source, string $app): array
{
    preg_match_all('/^use (?:function |const )?App\\\\([A-Za-z0-9_\\\\]+)(\{)?/m', $source, $found, PREG_SET_ORDER);

    return array_values(array_map(
        fn (array $use): string => 'App\\'.$use[1],
        array_filter($found, function (array $use) use ($app): bool {
            $path = $app.'/'.str_replace('\\', '/', $use[1]);

            // a group import names a namespace; a namespace may also be imported by itself
            return ! isset($use[2]) && ! is_file($path.'.php') && ! is_dir($path);
        }),
    ));
}

it('finds an import without a file, and leaves real ones, groups and namespaces alone', function (): void {
    $source = "<?php\n\nuse App\\Modules\\Tenancy\\Nowhere\\Missing;\nuse App\\Modules\\Tenancy\\Models\\Site;\nuse App\\Modules\\Tenancy\\Models\\{Site, Tenant};\nuse App\\Modules\\Tenancy\\Models;\nuse Illuminate\\Support\\Str;\n";

    expect(tieMissing($source, dirname(__DIR__, 2).'/app'))->toBe(['App\\Modules\\Tenancy\\Nowhere\\Missing']);
});

it('imports only classes that exist, in every test file', function (): void {
    $root = dirname(__DIR__);
    $missing = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        foreach (tieMissing((string) file_get_contents($file->getPathname()), dirname($root).'/app') as $class) {
            $missing[] = substr($file->getPathname(), strlen($root) + 1).': '.$class;
        }
    }

    expect($missing)->toBe([]);
});
