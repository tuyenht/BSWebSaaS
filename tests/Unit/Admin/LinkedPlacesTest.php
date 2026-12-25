<?php

use App\Modules\Admin\Livewire\WebsiteAppearanceSettings;
use App\Modules\Storefront\Tracking\TrackingProviders;

/*
 * A link that carries a fragment names a place of the screen it leads to (resources/js/admin-jump.js).
 * A place that is renamed or removed would leave the link landing at the top of the screen with nothing
 * said, so every fragment of a link in the modules is held against the Blade of its screen. No database.
 */

/** The Blade of each screen a fragment leads to. */
const LINKED_SCREENS = [
    'account' => ['account'],
    'menus.index' => ['menus/index'],
    'settings.appearance' => ['website-appearance-settings'],
    'settings.catalog' => ['catalog-settings'],
    'settings.domains' => ['settings/domains-body'],
    'settings.general' => ['general-settings'],
    'settings.integrations' => ['integrations-settings', 'integrations/tool-row'],
    'settings.languages' => ['language-settings'],
    'settings.plan-usage' => ['settings/plan-usage'],
    'settings.seo' => ['seo-settings'],
];

/** The tab of the account page that draws each card a fragment leads to. */
const LINKED_ACCOUNT_TABS = ['ac-h-tfa' => 'security', 'ac-h-pk' => 'security', 'ac-h-ntf' => 'prefs'];

function linkedRoot(): string
{
    return dirname(__DIR__, 3).'/app/Modules';
}

/**
 * Every «route + #fragment» written on one line, the route named there or held by a variable of the file.
 *
 * @return list<array{route: string, tab: string|null, fragment: string, file: string}>
 */
function linkedFragments(): array
{
    $route = '~(?:AdminPlane::route\(\s*\'|route\(\s*(?:AdminPlane::prefix\(\)\s*\.\s*\'\.|\'(?:admin|platform)\.))([a-z][a-z0-9._-]*)\'~';
    $found = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(linkedRoot(), FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if (! str_ends_with((string) $file, '.php')) {
            continue;
        }
        $vars = [];
        foreach (file((string) $file) ?: [] as $line) {
            $named = preg_match($route, $line, $m) === 1 ? $m[1] : null;
            if ($named !== null && preg_match('~^\s*(\$\w+)\s*=\s*~', $line, $v) === 1) {
                $vars[$v[1]] = $named;
            }
            foreach ($vars as $var => $to) {
                if ($named === null && preg_match('~'.preg_quote($var, '~').'(?!\w)~', $line) === 1) {
                    $named = $to;
                }
            }
            if ($named === null || preg_match_all('~#([a-z][a-z0-9-]*)(?=[\'"])~', $line, $f) === 0) {
                continue;
            }
            $tab = preg_match('~\btab(?:=|\' => \')([a-z]+)~', $line, $t) === 1 ? $t[1] : null;
            foreach ($f[1] as $fragment) {
                $found[] = ['route' => $named, 'tab' => $tab, 'fragment' => $fragment, 'file' => substr((string) $file, strlen(linkedRoot()) + 1)];
            }
        }
    }

    return $found;
}

/** @return list<string> the places a screen's Blade marks: written out, or built from a list it or its class holds */
function linkedPlaces(string $route): array
{
    $blade = '';
    foreach (LINKED_SCREENS[$route] as $view) {
        $blade .= file_get_contents(linkedRoot()."/Admin/resources/views/livewire/{$view}.blade.php");
    }
    preg_match_all('~data-jump="([a-z][a-z0-9-]*)"~', $blade, $written);
    $places = $written[1];

    // `$jumps = ['key' => 'place', …]`, once a `data-jump` prints what it holds
    preg_match_all('~(\$\w*[jJ]umps) = \[(.*?)\];~s', $blade, $maps, PREG_SET_ORDER);
    foreach ($maps as [, $list, $map]) {
        if (! str_contains($blade, 'data-jump="{{ '.$list.'[')) {
            continue;
        }
        preg_match_all('~=>\s*\'([a-z0-9-]+)\'~', $map, $named);
        $places = [...$places, ...$named[1]];
    }
    if (str_contains($blade, 'data-jump="{{ str_replace(\'_\', \'-\', $key) }}"')) {
        $keys = match ($route) {
            'settings.integrations' => array_keys(TrackingProviders::all()),
            'settings.appearance' => WebsiteAppearanceSettings::SLOTS,
            default => [],
        };
        $places = [...$places, ...array_map(fn (string $key): string => str_replace('_', '-', $key), $keys)];
    }

    return $places;
}

it('finds the links that name a place', function (): void {
    $links = array_map(fn (array $l): string => $l['route'].'#'.$l['fragment'], linkedFragments());

    expect($links)->toContain(
        'settings.integrations#google-search-console', 'settings.integrations#bing-webmaster', 'settings.integrations#tools-analytics',
        'settings.seo#google-indexing', 'settings.seo#sitemap', 'settings.seo#share-image', 'settings.appearance#logo',
        'settings.general#phone', 'settings.general#address', 'settings.languages#add-language', 'menus.index#menu-areas',
        'settings.domains#add-domain', 'settings.catalog#selling-mode', 'settings.catalog#products-tab',
        'settings.plan-usage#pu-plans', 'settings.plan-usage#pu-words', 'account#ac-h-tfa', 'account#ac-h-pk', 'account#ac-h-ntf',
    );
});

it('leads every fragment to a place its screen marks', function (): void {
    $lost = [];
    foreach (linkedFragments() as ['route' => $route, 'tab' => $tab, 'fragment' => $fragment, 'file' => $file]) {
        // the list of settings sections on a phone, not a place of one screen (SettingsMenu::LIST_HASH)
        if ($fragment === 'settings-menu') {
            continue;
        }
        if (! isset(LINKED_SCREENS[$route]) || ! in_array($fragment, linkedPlaces($route), true)) {
            $lost[] = "{$route}#{$fragment} ({$file})";
        } elseif ($route === 'account' && $tab !== null && $tab !== (LINKED_ACCOUNT_TABS[$fragment] ?? null)) {
            $lost[] = "{$route}#{$fragment} on the tab «{$tab}» ({$file})";
        }
    }

    expect($lost)->toBe([]);
});

it('writes the tabindex of a heading that takes the focus', function (): void {
    // one set by the script would go with the screen's next answer, and the focus with it
    $bare = [];
    foreach (array_unique(array_merge(...array_values(LINKED_SCREENS))) as $view) {
        preg_match_all('~<(?:h[1-6]|div|section|p|span)\b(?:[^>]|(?<=[-=])>)*?\sdata-jump-focus\b(?:[^>]|(?<=[-=])>)*>~', (string) file_get_contents(linkedRoot()."/Admin/resources/views/livewire/{$view}.blade.php"), $tags);
        foreach ($tags[0] as $tag) {
            if (! str_contains($tag, 'tabindex="-1"')) {
                $bare[] = "{$view}: {$tag}";
            }
        }
    }

    expect($bare)->toBe([]);
});
