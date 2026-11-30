<?php

use Dom\Element;
use Dom\HTMLDocument;

/*
 * Where a list's «Lọc» button opens its sections below 900, as each list's board draws it. Most boards
 * (customers, forms, leads, support sign-ins, members, block library, audit log, redirects) open a
 * panel under the button from 600 and the sheet from the bottom only on phones; the posts, pages,
 * products and media library boards keep the sheet everywhere below 900 (two columns when wide enough).
 */

/** @return list<array{key: string, label: string, model: string, multiple?: bool, options: list<array{value: string, label: string}>}> */
function fpsSections(): array
{
    return [
        ['key' => 'kind', 'label' => 'Loại', 'model' => 'kinds', 'multiple' => true, 'options' => [
            ['value' => 'a', 'label' => 'Một'],
            ['value' => 'b', 'label' => 'Hai'],
        ]],
    ];
}

/** @return array{scrim: string, panel: string, head: string, js: string} */
function fpsParts(string $html): array
{
    $dom = HTMLDocument::createFromString($html, LIBXML_NOERROR);
    $one = $dom->querySelector('[data-guide="filter-button"]:has(> button[data-lf])');
    $panel = $one?->querySelector('[role="dialog"]');
    $scrim = array_values(array_filter(iterator_to_array($one?->children ?? []), fn (Element $el): bool => $el->getAttribute('aria-hidden') === 'true'))[0] ?? null;

    return [
        'scrim' => (string) $scrim?->getAttribute('class'),
        'panel' => (string) $panel?->getAttribute('class'),
        'head' => (string) $panel?->firstElementChild?->getAttribute('class'),
        'js' => (string) $one?->getAttribute('x-data'),
    ];
}

it('opens a panel under the button from 600 by default, the sheet only below', function (): void {
    $parts = fpsParts((string) $this->blade('<x-bs-admin::filter-panel :sections="$sections" />', ['sections' => fpsSections()]));

    expect($parts['panel'])->toContain('fixed', 'bottom-0', 'min-[600px]:absolute', 'min-[600px]:top-full', 'min-[600px]:end-0', 'min-[600px]:w-[min(22.5rem,calc(100vw-2rem))]')
        ->not->toContain('min-[900px]:absolute')
        ->and($parts['scrim'])->toContain('min-[600px]:hidden')
        ->and($parts['head'])->toContain('min-[600px]:hidden')
        ->and($parts['js'])->toContain("matchMedia('(min-width: 600px)')", 'place()');
});

it('keeps the sheet everywhere below 900 for the lists whose board draws it', function (): void {
    $parts = fpsParts((string) $this->blade('<x-bs-admin::filter-panel sheet="narrow" :sections="$sections" />', ['sections' => fpsSections()]));

    expect($parts['panel'])->toContain('fixed', 'bottom-0')->not->toContain('min-[600px]:absolute')->not->toContain('min-[900px]:absolute')
        ->and($parts['scrim'])->not->toContain(':hidden')
        ->and($parts['head'])->not->toContain(':hidden')
        ->and($parts['js'])->toContain("matchMedia('(min-width: 900px)')");
});

it('still opens the one-button panel from 900 on a sheet list that keeps the button there', function (): void {
    $parts = fpsParts((string) $this->blade('<x-bs-admin::filter-panel sheet="narrow" :split-at="$split" :sections="$sections" />', [
        'sections' => fpsSections(), 'split' => ['one' => '@min-[58.75rem]/kl:block', 'sections' => '@min-[58.75rem]/kl:hidden'],
    ]));

    expect($parts['panel'])->toContain('min-[900px]:absolute')->not->toContain('min-[600px]:absolute')
        ->and($parts['scrim'])->toContain('min-[900px]:hidden');
});

it('follows each live list\'s board', function (string $view, string $sheet): void {
    $source = (string) file_get_contents(base_path('app/Modules/Admin/resources/views/livewire/'.$view.'.blade.php'));

    expect(preg_match_all('/<x-bs-admin::filter-panel\b[^>]*?\ssheet="([a-z]+)"/s', $source, $m))->toBe(1)
        ->and($m[1][0])->toBe($sheet);
})->with([
    'Quản lý bài viết (05)' => ['entries/index', 'narrow'],
    'Sản phẩm — danh sách (08)' => ['catalog/index', 'narrow'],
    'Thư viện ảnh & tệp (12)' => ['media/library', 'narrow'],
    'Khách hàng (03)' => ['platform/tenants/index', 'phone'],
    'Biểu mẫu (15)' => ['forms/builder', 'phone'],
    'Khách liên hệ (16)' => ['forms/inbox', 'phone'],
    'Đăng nhập hỗ trợ (20)' => ['platform/support/index', 'phone'],
    'Thành viên (22)' => ['users/index', 'phone'],
    'Thư viện khối (28)' => ['blocks/library', 'phone'],
    'Nhật ký (29)' => ['platform/audit/index', 'phone'],
    'Chuyển hướng' => ['settings/redirects', 'phone'],
]);
