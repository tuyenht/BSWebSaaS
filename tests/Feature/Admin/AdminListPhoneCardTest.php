<?php

/*
 * The phone card of the shared facts list and its card line. A facts list whose boards draw the row
 * buttons on the card (15 «Biểu mẫu», 22 «Lời mời», 28 «Thư viện khối») opts in with `card-acts`:
 * below 768 the card keeps its status pill at the top right and its buttons + ⋮ on a row at the
 * bottom. The others (03 «Khách hàng», 20 «Đăng nhập hỗ trợ», 22 «Thành viên») keep only ⋮ beside
 * the name. The card line joins its pieces with «·» that never opens a wrapped line and is never
 * drawn inside a status pill. In a tree (categories, board 10) the language versions are the
 * «Chưa dịch» note alone below 900 and the chips alone from 900.
 */

function phoneCardCss(): string
{
    return (string) file_get_contents(resource_path('css/admin-list.css'));
}

function phoneCardBand(string $from, string $to): string
{
    $css = phoneCardCss();
    $start = strpos($css, $from);
    $end = strpos($css, $to, (int) $start);
    expect($start)->not->toBeFalse()->and($end)->not->toBeFalse();

    return substr($css, (int) $start, (int) $end - (int) $start);
}

function phoneCardView(string $path): string
{
    return (string) file_get_contents(base_path("app/Modules/Admin/resources/views/livewire/{$path}.blade.php"));
}

it('marks a facts list that keeps its row buttons on the card, and only a facts list', function (): void {
    $on = (string) $this->blade('<x-bs-admin::list kind="facts" card-acts label="L"></x-bs-admin::list>');
    $off = (string) $this->blade('<x-bs-admin::list kind="facts" label="L"></x-bs-admin::list>');
    $posts = (string) $this->blade('<x-bs-admin::list kind="posts" card-acts label="L"></x-bs-admin::list>');

    expect($on)->toContain('data-kind="facts"')->toContain('data-card="acts"')
        ->and($off)->not->toContain('data-card=')
        ->and($posts)->not->toContain('data-card=');
});

it('keeps the status pill and the row buttons on a card-acts card below 768', function (): void {
    $band = phoneCardBand('/* A facts list whose card keeps its row buttons', '/* data-cols="forms"');
    $sel = ".list-rows[data-kind='facts'][data-card='acts']";

    expect($band)->toContain('@container list (width < 48rem)')
        ->toContain("{$sel} .list-c-act [data-row-btn] {\n            display: inline-flex !important;")
        ->toMatch('/'.preg_quote($sel, '/').' \.list-c-st \{\s*display: flex;\s*order: 2;/')
        ->toMatch('/'.preg_quote($sel, '/').' \.list-c-act \{\s*order: 4;\s*flex: 1 1 100%;/')
        ->toMatch('/'.preg_quote($sel, '/').' \.list-line \{\s*display: flex;/')
        // the block library also shows its code, region and usage on the card, «Sửa» filling its row
        ->toMatch('/'.preg_quote($sel, '/').'\[data-cols=\'blocks\'\] \.list-c-f \{\s*display: flex;/')
        ->toMatch('/'.preg_quote($sel, '/').'\[data-cols=\'blocks\'\] \.list-c-f2::before \{\s*content: none;/')
        // «Sửa» takes the field edge (board 28 .bl-ed)
        ->toMatch('/'.preg_quote($sel, '/').'\[data-cols=\'blocks\'\] \.list-c-act \[data-row-btn\] \{\s*flex: 1 1 auto;\s*border: 1px solid var\(--color-border-input\);/')
        // the forms list (board 15): name full width, then the switch at the left and «Sửa · ⋮» pushed right
        ->toMatch('/'.preg_quote($sel, '/').'\[data-cols=\'forms\'\] \.list-c-main \{\s*flex: 1 1 100%;/')
        ->toMatch('/'.preg_quote($sel, '/').'\[data-cols=\'forms\'\] \.list-c-main \[data-sw=\'name\'\] \{\s*display: none !important;/')
        ->toMatch('/'.preg_quote($sel, '/').'\[data-cols=\'forms\'\] \.list-c-st \{\s*order: 3;/')
        ->toMatch('/'.preg_quote($sel, '/').'\[data-cols=\'forms\'\] \.list-c-act \{\s*order: 4;\s*flex: 0 0 auto;\s*align-self: center;\s*margin-inline-start: auto;/');

    // outside the card: the forms' second switch from 768 is not drawn
    expect(phoneCardCss())->toMatch("/@container list \\(width >= 48rem\\) \\{\\s*\\.list-rows\\[data-kind='facts'\\]\\[data-cols='forms'\\] \\.list-c-st \\{\\s*display: none;/");

    // the plain facts card still hides the row buttons (boards 03, 20): the opt-in is what keeps them
    expect(phoneCardCss())->toMatch("/@container list \\(width < 37\\.5rem\\) \\{.*?\\.list-rows\\[data-kind='facts'\\] \\.list-c-act \\[data-row-btn\\] \\{\\s*display: none !important;/s");
});

it('opts in exactly the facts lists whose boards draw the row buttons on the card', function (string $view, bool $acts): void {
    preg_match('/<x-bs-admin::list kind="facts"[^>]*>/', phoneCardView($view), $tag);

    expect($tag)->not->toBeEmpty();
    $acts ? expect($tag[0])->toContain(' card-acts ') : expect($tag[0])->not->toContain('card-acts');
})->with([
    'blocks (board 28)' => ['blocks/library', true],
    'forms (board 15)' => ['forms/builder', true],
    'invitations (board 22)' => ['users/invitations', true],
    'members (board 22)' => ['users/index', false],
    'customers (board 03)' => ['platform/tenants/index', false],
    'support sessions (board 20)' => ['platform/support/index', false],
    // roles and redirects keep their buttons through their own card rules (to 900)
    'roles' => ['roles/index', false],
    'redirects' => ['settings/redirects', false],
]);

it('shows an invitation\'s status once on its card: the pill at the top right, not in the line', function (): void {
    preg_match('/<p class="list-line m-0">(.*?)<\/p>/s', phoneCardView('users/invitations'), $line);

    expect($line)->not->toBeEmpty()
        ->and($line[1])->not->toContain('status-pill')
        ->and(phoneCardView('users/invitations'))->toMatch('/<x-bs-admin::list\.cell col="st">\s*<x-bs-admin::status-pill/');
});

it('never starts a wrapped card line with «·» and never draws one inside a status pill', function (): void {
    $css = phoneCardCss();

    expect($css)->not->toContain('.list-line > * + *::before')
        ->toMatch('/\.list-line \{[^}]*clip-path: inset\(-100vh -100vw -100vh calc\(-1 \* var\(--list-dg\)\)\);/')
        // the boards' 8px each side of the dot (.sx-seps), which is also how far a piece may reach left of the line
        ->toMatch('/\.list-line \{\s*--list-dw: 0\.5em;\s*--list-dg: 0\.5rem;/')
        ->toMatch('/\.list-line > \*::before \{\s*content: \'·\';\s*display: inline-block;\s*width: var\(--list-dw\);\s*margin-inline: calc\(-1 \* \(var\(--list-dw\) \+ var\(--list-dg\)\)\) var\(--list-dg\);/')
        ->toMatch('/\.list-line > \[data-s\]::before \{\s*content: none;/');

    // no list keeps a copy of the old separator for its own widths
    preg_match_all("/\\.list-line > [^{]*::before \\{\\s*content: '·'/", $css, $dots);
    expect($dots[0])->toHaveCount(1);
});

it('shows a tree row\'s missing translations as the note alone below 900 and the chips alone from 900', function (): void {
    $css = phoneCardCss();

    expect($css)->toMatch("/@container tree \\(width < 56\\.25rem\\) \\{\\s*\\.tree \\.list-m\\[data-for='langs'\\] \\.list-lcg \\{\\s*display: none;\\s*\\}\\s*\\.tree \\.list-m\\[data-for='langs'\\]:not\\(:has\\(\\.list-lmiss, \\.list-lsw\\)\\) \\{\\s*display: none;/")
        ->toMatch("/@container tree \\(width >= 56\\.25rem\\) \\{\\s*\\.tree \\.list-m\\[data-for='langs'\\] \\.list-lmiss \\{\\s*display: none;/");

    // the categories draw their languages inside the tree's sub line
    expect(phoneCardView('categories/index'))->toMatch('/<x-slot:sub>\s*<span class="list-meta mt-0">.*?<x-bs-admin::list\.langs /s');
});

it('keeps the card line to words: no piece you press, and no hit area for its clip to cut, stands in it', function (): void {
    $views = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('app/Modules/Admin/resources/views')));
    $lines = 0;
    foreach ($views as $file) {
        if (! str_ends_with((string) $file, '.blade.php')) {
            continue;
        }
        preg_match_all('/<p class="list-line[^"]*">(.*?)<\/p>/s', (string) file_get_contents((string) $file), $found);
        foreach ($found[1] as $line) {
            $lines++;
            expect($line)->not->toContain('<button')->not->toContain('<a ')->not->toContain('x-bs-admin::button')
                ->not->toContain('x-bs-admin::list.langs')->not->toContain('hit-area');
        }
    }

    // the boards that draw one: blocks moved its chips out, the others draw text
    expect($lines)->toBeGreaterThanOrEqual(7);
});

it('marks a card-acts facts list whose cards stand two to a row, and leaves its style to the caller', function (): void {
    $grid = (string) $this->blade('<x-bs-admin::list kind="facts" card-acts card-grid style="max-width: 80rem" label="L"></x-bs-admin::list>');
    $noActs = (string) $this->blade('<x-bs-admin::list kind="facts" card-grid label="L"></x-bs-admin::list>');
    $plain = (string) $this->blade('<x-bs-admin::list kind="facts" card-acts label="L"></x-bs-admin::list>');
    $lc = (string) $this->blade('<x-bs-admin::list.cell col="lc">VI</x-bs-admin::list.cell>');

    // the list writes no style of its own (sizes live in the stylesheet), so a caller's style is its only one
    preg_match('/<div[^>]*\bclass="list-rows[^>]*>/', $grid, $open);
    expect($grid)->toContain('data-grid')
        ->and(substr_count($open[0] ?? '', 'style='))->toBe(1)
        ->and($open[0] ?? '')->toContain('max-width: 80rem')
        ->and((string) file_get_contents(base_path('app/Modules/Admin/resources/views/components/list/index.blade.php')))->not->toContain('style=')
        ->and($noActs)->not->toContain('data-grid')
        ->and($plain)->not->toContain('data-grid')->not->toContain('style=')
        // the languages column is a fact column: on the card it joins the facts line with «·»
        ->and($lc)->toContain('class="list-c list-c-lc list-c-f"');
});

it('sets a card-grid list\'s cards two to a row from a 600 list to a 1024 one, each drawn as its phone card, the table from 1024', function (): void {
    $band = phoneCardBand('/* A facts list whose cards stand two to a row', '/* data-cols="people"');
    $g = ".list-rows[data-kind='facts'][data-card='acts'][data-grid]";

    expect($band)->toContain('@container list (37.5rem <= width < 64rem)')
        ->toMatch('/'.preg_quote($g, '/').' \.list-g \{\s*display: grid;\s*grid-template-columns: repeat\(2, minmax\(0, 1fr\)\);\s*gap: 0\.75rem;\s*padding: 0\.75rem;/')
        ->toMatch('/'.preg_quote($g, '/').' \.list-hd \{\s*display: none;/')
        // each card is a list container of its own, so what is inside lays out by the card's width (below 600)
        ->toMatch('/'.preg_quote($g, '/').' \.list-r:not\(\.list-hd\) \{\s*container: list \/ inline-size;/')
        ->toMatch('/'.preg_quote($g, '/').' \.list-r:has\(> \.list-c-full\) \{\s*grid-column: 1 \/ -1;/');

    // a card as the board's .bl-row: 0.75rem inside, its pieces centred on their line
    expect($band)->toMatch('/'.preg_quote($g, '/').' \.list-r:not\(\.list-hd\) \{[^}]*\balign-items: center;[^}]*\bpadding: 0\.75rem;/')
        ->not->toContain('align-content');

    // the languages column of the table: chips only, the cell's own «·» on the card, never the meta line's;
    // it shares the row like the board's 1fr column (never narrower than 3.45 control rows, kept to 7.75rem
    // at the larger text sizes) and its chips wrap, so no count of languages at any text size pushes the
    // row past the list
    expect(phoneCardCss())->toMatch("/\\.list-rows\\[data-kind='facts'\\] \\.list-c-lc > \\.list-m::before \\{\\s*content: none;/")
        ->toMatch("/@container list \\(width >= 48rem\\) \\{\\s*\\.list-rows\\[data-kind='facts'\\] \\.list-c-lc \\{\\s*flex: 1 1 0;\\s*min-width: min\\(calc\\(3\\.45 \\* var\\(--spacing-control-row\\)\\), 7\\.75rem\\);\\s*\\}/")
        ->toMatch('/\.list-lcg \{[^}]*flex-wrap: wrap;/')
        ->not->toContain('--list-lcn');
});
