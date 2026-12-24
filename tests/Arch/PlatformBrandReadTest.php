<?php

use App\Modules\Shared\Support\PlatformBrand;

/*
 * The platform's name, tagline and support channels can be changed on the console, so what the server's
 * configuration says is only their fallback. A direct read of the configuration would keep showing the
 * old value: every file asks Shared\Support\PlatformBrand instead, blade included. (The
 * configuration's other `admin.brand` and `support` keys are not editable and may be read directly.)
 */

/** @return list<string> the direct reads of an editable value in $source */
function directPlatformBrandReads(string $source): array
{
    // the key itself, or a whole array that holds it (config('admin.brand'), config('support')…)
    preg_match_all('/([\'"])(?:admin\.brand\.(?:name|tagline)|support\.(?:mailbox|phone|zalo))\1|config\(\s*([\'"])(?:admin|admin\.brand|support)\2/', $source, $found);

    return $found[0];
}

it('asks the one reader for the platform\'s name, tagline and support channels', function (): void {
    $reader = (new ReflectionClass(PlatformBrand::class))->getFileName();
    $offenders = [];
    foreach (['app', 'resources', 'routes', 'themes'] as $root) {
        if (! is_dir(base_path($root))) {
            continue;
        }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path($root), FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php' || $file->getPathname() === $reader) {
                continue;
            }
            foreach (directPlatformBrandReads((string) file_get_contents($file->getPathname())) as $read) {
                $offenders[] = str_replace(base_path().'/', '', $file->getPathname()).' reads '.$read;
            }
        }
    }

    expect($offenders)->toBe([], 'Staff can change these on the console, so do not read the configuration: use app('.PlatformBrand::class.'::class)'
        .'->name(), tagline(), supportEmail(), supportPhone() or supportZalo(), and helpMailbox() for where a request for help is sent. '
        .'Ask only where the value is shown: a storefront page that shows none must read nothing.');
});

it('sees a direct read in either quote style, in blade and as a whole array, and leaves the other keys alone', function (string $source, int $reads): void {
    expect(directPlatformBrandReads($source))->toHaveCount($reads);
})->with([
    'single quotes' => ["config('admin.brand.name')", 1],
    'double quotes' => ['Config::string("admin.brand.tagline")', 1],
    'blade' => ["<a href=\"mailto:{{ config('support.mailbox') }}\">", 1],
    'phone and Zalo' => ["config('support.phone').config('support.zalo')", 2],
    'the whole array' => ["config('admin.brand')['name']", 1],
    'another key' => ["config('admin.brand.company_url').config('support.help_requests_per_hour')", 0],
]);
