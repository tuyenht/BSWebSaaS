<?php

/*
 * An SVG is only ever a contact channel's icon. A screen or an action that takes a picture asks for
 * Media::pictures(); the older filter `mime like 'image/%'` lets an SVG through and may stay only where a
 * picture already stored is read back.
 */

it('takes a picture through the rule that leaves SVG out, on every screen and in every action', function (): void {
    $root = dirname(__DIR__, 3).'/app/';
    $found = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() === 'php') {
            $times = preg_match_all('~[\'"]mime[\'"]\s*,\s*[\'"]like[\'"]\s*,\s*[\'"]image/%~i', (string) file_get_contents($file->getPathname()));
            if ($times > 0) {
                $found[str_replace($root, '', $file->getPathname())] = $times;
            }
        }
    }
    ksort($found);

    expect($found)->toBe([
        'Modules/Admin/Livewire/Concerns/WithMediaDetailDrawer.php' => 1, // the words of a picture in the library
        'Modules/Admin/Livewire/Concerns/WithMediaLibraryPicker.php' => 1, // a kind, on a list already without SVG
        'Modules/Admin/Livewire/EmailSettings.php' => 1, // the stored logo
        'Modules/Admin/Livewire/SeoSettings.php' => 1, // the stored share image
        'Modules/Admin/Livewire/WebsiteAppearanceSettings.php' => 1, // the stored brand images
        'Modules/Admin/Support/Settings/BranchList.php' => 1, // the stored branch pictures
        'Modules/Media/Models/Media.php' => 1, // the rule itself
        'Modules/Provisioning/ContentPack/Planner.php' => 2, // what the website holds now
    ]);
});
