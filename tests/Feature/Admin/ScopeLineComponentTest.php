<?php

use Illuminate\Support\Facades\Blade;

/*
 * The scope line of a member's or invitation's row: the whole list is printed on the server, escaped, and
 * Alpine folds it to what fits in two lines on wide lists. This pins the markup contract; the folding
 * itself is measured in the browser.
 */

beforeEach(function (): void {
    app()->setLocale('vi');
});

function scopeLineHtml(array $names, bool $off = false): string
{
    return Blade::render('<x-bs-admin::scope-line icon="ri-article" line="admin.members.scope_posts" :names="$names" :off="$off" />', ['names' => $names, 'off' => $off]);
}

it('prints every name on the server, escaped, with the label before them', function (): void {
    $html = scopeLineHtml(['Tin <b>tức</b>', 'Khuyến mãi', 'Dự án "A"']);

    expect($html)->toContain(e(__('admin.members.scope_posts', ['names' => 'Tin <b>tức</b>, Khuyến mãi, Dự án "A"'])))
        ->not->toContain('<b>tức</b>')
        ->toContain('x-data="bsScopeLine"');

    $names = html_entity_decode((string) preg_replace('/^.*data-names="([^"]*)".*$/s', '$1', $html));
    expect(json_decode($names, true))->toBe(['Tin <b>tức</b>', 'Khuyến mãi', 'Dự án "A"']);
});

it('carries the texts of the fold button and keeps the not-in-effect suffix', function (): void {
    $html = scopeLineHtml(['A', 'B'], true);

    expect($html)->toContain('data-more-aria="'.e(__('admin.members.scope_more_aria', ['n' => ':n'])).'"')
        ->toContain('aria-label="'.e(__('admin.members.scope_less_aria')).'"')
        ->toContain('>'.e(__('admin.members.scope_less')).'</button>')
        ->toContain('aria-expanded="true"')
        ->toContain(e(__('admin.members.scope_off')));
});

it('shows the not-in-effect suffix only when asked', function (): void {
    expect(scopeLineHtml(['A']))->not->toContain(e(__('admin.members.scope_off')));
});

it('starts with the whole list visible and the fold button hidden until Alpine measures', function (): void {
    $html = scopeLineHtml(['A']);

    expect($html)->toContain('data-scope-full')
        ->toContain('data-scope-short')
        ->toMatch('/data-scope-short class="hidden /')
        ->toMatch('/<span class="hidden @max-\[48rem\]\/tv:hidden" :class="{ hidden: !open }">[^<]*<button/');
});

it('writes every line label so that the names come last, in all four languages', function (): void {
    foreach (['vi', 'en', 'ja', 'zh'] as $locale) {
        app()->setLocale($locale);
        foreach (['admin.members.scope_posts', 'admin.members.scope_products'] as $key) {
            expect(str_ends_with(__($key, ['names' => '@@']), '@@'))->toBeTrue("{$locale} {$key}");
        }
        foreach (['scope_more_aria', 'scope_less', 'scope_less_aria'] as $key) {
            expect(__('admin.members.'.$key))->not->toBe('admin.members.'.$key);
        }
    }
});

it('is the one place both member lists print a scope line', function (): void {
    $root = dirname(__DIR__, 3).'/app/Modules/Admin/resources/views/livewire/users/';

    foreach (['index', 'invitations'] as $view) {
        $source = (string) file_get_contents($root.$view.'.blade.php');
        expect($source)->toContain('<x-bs-admin::scope-line')
            ->not->toContain("implode(', ', \$limits[\$axis]");
    }
});
