<?php

use Dom\Element;
use Dom\HTMLDocument;

/*
 * What a list's «Lọc» button opens below 900, as each list's board draws it. Most boards (customers,
 * forms, leads, support sign-ins, members, block library, audit log, redirects) draw a dropdown panel
 * under the button at every width, phones included, hung from the end of the tool row; the posts,
 * pages, products and media library boards draw the sheet from the bottom (two columns when wide enough).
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

/** @return array{scrim: string, panel: string, head: string, modal: string, js: string} */
function fpsParts(string $html): array
{
    $dom = HTMLDocument::createFromString($html, LIBXML_NOERROR);
    $one = $dom->querySelector('[data-guide="filter-button"]:has(> button[data-lf])');
    $panel = $one?->querySelector('[role="dialog"]');
    $scrim = array_values(array_filter(iterator_to_array($one?->children ?? []), fn (Element $el): bool => $el->getAttribute('aria-hidden') === 'true'))[0] ?? null;

    return [
        'scrim' => (string) $scrim?->getAttribute('class'),
        'panel' => ' '.$panel?->getAttribute('class').' ',
        'head' => ' '.$panel?->firstElementChild?->getAttribute('class').' ',
        'modal' => (string) $panel?->getAttribute('aria-modal'),
        'js' => (string) $one?->getAttribute('x-data'),
    ];
}

it('opens a dropdown panel under the button at every width by default, never the sheet', function (): void {
    $parts = fpsParts((string) $this->blade('<x-bs-admin::filter-panel :sections="$sections" />', ['sections' => fpsSections()]));

    expect($parts['panel'])->toContain(' absolute ', ' top-full ', ' end-0 ', ' w-[min(22.5rem,calc(100vw-2rem))] ', ' rounded-md ')
        ->not->toContain(' fixed ')->not->toContain(' bottom-0 ')->not->toContain('rounded-t-xl')->not->toContain('min-[')
        ->and($parts['scrim'])->toBe('')
        ->and($parts['head'])->toContain(' hidden ')
        ->and($parts['modal'])->toBe('false')
        ->and($parts['js'])->toContain('this.wide = true;', 'place()');
});

it('keeps the sheet from the bottom below 900 for the lists whose board draws it', function (): void {
    $parts = fpsParts((string) $this->blade('<x-bs-admin::filter-panel opens="sheet" :sections="$sections" />', ['sections' => fpsSections()]));

    expect($parts['panel'])->toContain(' fixed ', ' bottom-0 ', ' rounded-t-xl ')->not->toContain(' absolute ')
        ->and($parts['scrim'])->toContain('fixed inset-0')
        ->and($parts['head'])->not->toContain(' hidden ')
        ->and($parts['modal'])->toBe('true')
        ->and($parts['js'])->toContain("this.wide = window.matchMedia('(min-width: 900px)').matches;");
});

it('still opens the one-button panel from 900 on a sheet list that keeps the button there', function (): void {
    $parts = fpsParts((string) $this->blade('<x-bs-admin::filter-panel opens="sheet" :split-at="$split" :sections="$sections" />', [
        'sections' => fpsSections(), 'split' => ['one' => '@min-[58.75rem]/kl:block', 'sections' => '@min-[58.75rem]/kl:hidden'],
    ]));

    expect($parts['panel'])->toContain(' fixed ', ' min-[900px]:absolute ')
        ->and($parts['scrim'])->toContain('min-[900px]:hidden')
        ->and($parts['head'])->toContain(' min-[900px]:hidden ');
});

it('hangs the sheet of those lists under its button from 900, in two columns', function (): void {
    $parts = fpsParts((string) $this->blade('<x-bs-admin::filter-panel opens="sheet" :sections="$sections" />', ['sections' => fpsSections()]));

    expect($parts['panel'])->toContain(' min-[900px]:absolute ', ' min-[900px]:w-[min(33.75rem,calc(100vw-3rem))] ')
        ->and($parts['scrim'])->toContain('min-[900px]:hidden')
        ->and($parts['js'])->toContain('this.cols = true && window.innerWidth / fs >= 29 ? 2 : 1;');
});

it('follows each live list\'s board', function (string $view, string $opens): void {
    $source = (string) file_get_contents(base_path('app/Modules/Admin/resources/views/livewire/'.$view.'.blade.php'));

    expect(preg_match_all('/<x-bs-admin::filter-panel\b[^>]*?\sopens="([a-z]+)"/s', $source, $m))->toBe(1)
        ->and($m[1][0])->toBe($opens);
})->with([
    'Quản lý bài viết (05)' => ['entries/index', 'sheet'],
    'Sản phẩm — danh sách (08)' => ['catalog/index', 'sheet'],
    'Thư viện ảnh & tệp (12)' => ['media/library', 'sheet'],
    'Khách hàng (03)' => ['platform/tenants/index', 'dropdown'],
    'Biểu mẫu (15)' => ['forms/builder', 'dropdown'],
    'Khách liên hệ (16)' => ['forms/inbox', 'dropdown'],
    'Đăng nhập hỗ trợ (20)' => ['platform/support/index', 'dropdown'],
    'Thành viên (22)' => ['users/index', 'dropdown'],
    'Thư viện khối (28)' => ['blocks/library', 'dropdown'],
    'Nhật ký (29)' => ['platform/audit/index', 'dropdown'],
    'Chuyển hướng' => ['settings/redirects', 'dropdown'],
]);

/** @return array{idle: list<string>, on: list<string>, one: list<string>} the class tokens of an idle and a filtering section button and of «Lọc» */
function fpsButtons(string $html): array
{
    $dom = HTMLDocument::createFromString($html, LIBXML_NOERROR);
    $tokens = fn (?Element $el): array => preg_split('/\s+/', trim((string) $el?->getAttribute('class'))) ?: [];

    return [
        'idle' => $tokens($dom->querySelector('button[data-fsec="kind"]')),
        'on' => $tokens($dom->querySelector('button[data-fsec="size"]')),
        'one' => $tokens($dom->querySelector('button[data-lf]')),
    ];
}

it('draws the section buttons as the tinted pill by default and as the board\'s plain button with look="outline"', function (): void {
    $sections = [...fpsSections(), ['key' => 'size', 'label' => 'Cỡ', 'model' => 'size', 'value' => 'b', 'options' => [
        ['value' => 'a', 'label' => 'Nhỏ'],
        ['value' => 'b', 'label' => 'Lớn'],
    ]]];
    $pill = fpsButtons((string) $this->blade('<x-bs-admin::filter-panel :sections="$sections" />', ['sections' => $sections]));
    $outline = fpsButtons((string) $this->blade('<x-bs-admin::filter-panel look="outline" :sections="$sections" />', ['sections' => $sections]));

    // default: round, tinted while idle
    expect($pill['idle'])->toContain('rounded-full', 'bg-primary/7', 'border-transparent', 'hover:bg-primary/12')
        ->not->toContain('rounded')->not->toContain('border-border-input');
    // outline: slightly rounded corners, the field edge on the card fill, a light grey on hover
    expect($outline['idle'])->toContain('rounded', 'border-border-input', 'bg-surface', 'hover:bg-surface-hover', 'aria-expanded:border-primary-text')
        ->not->toContain('rounded-full')->not->toContain('bg-primary/7');
    // a section that filters is outlined in the accent colour either way; only the corners differ
    expect($pill['on'])->toContain('rounded-full', 'border-primary-text', 'bg-primary/12')
        ->and($outline['on'])->toContain('rounded', 'border-primary-text', 'bg-primary/12')->not->toContain('rounded-full')->not->toContain('border-border-input');
    // the «Lọc» button below 900 is the same pill whatever the look
    expect($outline['one'])->toBe($pill['one'])->toContain('rounded-full');
});
