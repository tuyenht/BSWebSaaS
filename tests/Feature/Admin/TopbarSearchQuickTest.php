<?php

use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;

/*
 * The top bar's «Kết quả nhanh» (design board 01) as the layout draws it: the field is a combobox over the
 * drop-down's listbox, the part's root carries the quick-results address and the words it needs, the
 * drop-down has the board's heading, empty line and foot, and below 640px the magnifier opens the board's
 * full-screen search. The behaviour (debounce, stale answers, keys) is tests/js/admin-search-quick.test.mjs.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
});

function quickSearchPage(object $test, string $locale = 'vi'): string
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'editor', ['entries.view']));

    return (string) $test->actingAs($user->fresh())->withSession(['locale' => $locale])->get('http://a.test/admin/content')->assertOk()->getContent();
}

function quickSearchOne(HTMLDocument $dom, string $selector): Element
{
    $element = $dom->querySelector($selector);
    expect($element)->toBeInstanceOf(Element::class, "missing: {$selector}");
    assert($element instanceof Element);

    return $element;
}

it('wires the top-bar field to the quick results as a combobox over the drop-down\'s list', function (): void {
    $html = quickSearchPage($this);
    $dom = HTMLDocument::createFromString($html, LIBXML_NOERROR);

    $root = quickSearchOne($dom, 'header.admin-topbar [x-data="bsTopSearch"]');
    expect($root->getAttribute('data-quick'))->toBe(route('admin.search.quick'))
        // Enter with no row chosen and the foot «Nhấn Enter để xem tất cả kết quả» open «Kết quả tìm kiếm»
        ->and(Route::has('admin.search'))->toBeTrue()
        ->and($root->getAttribute('data-all'))->toBe(route('admin.search'));

    $words = json_decode((string) $root->getAttribute('data-quick-text'), true);
    expect($words['status'])->toBe([
        'published' => 'Đã đăng', 'draft' => 'Bản nháp', 'scheduled' => 'Đã hẹn giờ',
        'private' => 'Không công khai', 'pending' => 'Chờ duyệt', 'archived' => 'Đã gỡ khỏi website',
    ]);

    $input = quickSearchOne($dom, 'header.admin-topbar input[x-ref="input"]');
    expect($input->getAttribute('role'))->toBe('combobox')
        ->and($input->getAttribute('aria-autocomplete'))->toBe('list')
        ->and($input->getAttribute('aria-controls'))->toBe('admin-search-list')
        ->and($input->getAttribute('aria-expanded'))->toBe('false')
        ->and($input->getAttribute('autocomplete'))->toBe('off')
        ->and($input->getAttribute('aria-keyshortcuts'))->toBe('Control+K Meta+K');

    $list = quickSearchOne($dom, 'header.admin-topbar #admin-search-list');
    expect($list->getAttribute('role'))->toBe('listbox')
        ->and(trim((string) quickSearchOne($dom, '#'.$list->getAttribute('aria-labelledby'))->textContent))->toBe('Kết quả nhanh')
        // rows are drawn from the answer as text only, never as HTML
        ->and($html)->toContain('x-text="r.title"')->toContain('x-text="r.kind"')->not->toContain('x-html');
});

it('draws the board\'s heading, empty line and «Enter» foot, and a line when the search cannot be reached', function (): void {
    $html = quickSearchPage($this);

    expect($html)->toContain('Kết quả nhanh')
        ->toContain('Không thấy mục nào khớp. Bấm Enter để tìm trong mọi nội dung.')
        ->toContain('Nhấn Enter để xem tất cả kết quả')
        ->toContain('x-show="status === \'done\' && rows.length === 0"');
});

it('draws board 01\'s other states: hints with nothing typed, «Đang tìm…» and the lost connection with «Thử lại»', function (): void {
    $html = quickSearchPage($this);
    $dom = HTMLDocument::createFromString($html, LIBXML_NOERROR);
    $drop = quickSearchOne($dom, 'header.admin-topbar [x-data="bsTopSearch"] [x-show="drop"]');

    // with nothing typed: the board's hints, in the drop-down only (the phone list stays closed for them)
    $hint = $drop->querySelector('[x-show="status === \'hint\'"]');
    expect(trim((string) $hint?->textContent))->toBe('Gõ tên trang, bài viết, sản phẩm, khách hoặc cài đặt. Ví dụ: «giờ làm việc», «logo», «đơn mới».')
        ->and(substr_count($html, 'Gõ tên trang, bài viết, sản phẩm, khách hoặc cài đặt.'))->toBe(1)
        ->and($html)->toContain('x-show="status !== \'idle\' && status !== \'hint\'"');

    // searching: a spinner (hidden from readers) and «Đang tìm…», as a polite status
    $busy = $drop->querySelector('[x-show="status === \'loading\'"]');
    expect($busy?->getAttribute('role'))->toBe('status')
        ->and($busy?->getAttribute('aria-live'))->toBe('polite')
        ->and(trim((string) $busy?->textContent))->toBe('Đang tìm…')
        ->and($busy?->querySelector('svg')?->getAttribute('class'))->toContain('animate-spin')->toContain('motion-reduce:animate-none');

    // lost connection: an alert in the danger ink with its icon (never colour alone) and a «Thử lại» button
    $error = $drop->querySelector('[x-show="status === \'error\'"]');
    $retry = $error?->querySelector('button');
    // the error line is still read out through the shared live region
    // (said() in admin-top-search.js picks the words from data-quick-text; tests/js covers the choice)
    expect($html)->toContain('x-text="said()"')->toContain('Chưa tìm được — mất kết nối hoặc máy chủ chưa trả lời.');
    // announced once: the visible line is not a second alert
    expect($error?->hasAttribute('role'))->toBeFalse()
        ->and($error?->getAttribute('class'))->toContain('text-danger-text')
        ->and($error?->querySelector('svg'))->not->toBeNull()
        ->and(trim((string) $error?->querySelector('span')?->textContent))->toBe('Chưa tìm được — mất kết nối hoặc máy chủ chưa trả lời.')
        ->and(trim((string) $retry?->textContent))->toBe('Thử lại')
        ->and($retry?->getAttribute('type'))->toBe('button')
        ->and($retry?->getAttribute('x-on:click'))->toBe('retry()')
        // reachable by Tab from the field (not tabindex -1), at the shared control size (40, 44 by touch)
        ->and($retry?->hasAttribute('tabindex'))->toBeFalse()
        ->and($retry?->getAttribute('class'))->toContain('min-h-control')->toContain('hit-area');

    // the rows show only with an answer in (not while the next one is awaited)
    expect(quickSearchOne($dom, 'header.admin-topbar #admin-search-list')->getAttribute('x-show'))->toBe("status === 'done' && rows.length > 0");

    $words = json_decode((string) quickSearchOne($dom, '[x-data="bsTopSearch"]')->getAttribute('data-quick-text'), true);
    expect($words['post'])->toBe('Bài viết');
    // the live region's words and the countdown line come from here (said() and waitText()): without them both go blank
    expect($words)->toHaveKeys(['found', 'none', 'error', 'wait'])
        ->and($words['error'])->toBe('Chưa tìm được — mất kết nối hoặc máy chủ chưa trả lời.')
        ->and($words['found'])->toContain(':count')
        ->and($words['wait'])->toHaveCount(2)
        ->and($words['wait'][1])->toContain('__N__');
});

it('opens the board\'s full-screen search from the phone magnifier, with ← to close it', function (): void {
    $html = quickSearchPage($this);

    // the dialog is put at the end of the page (x-teleport), so nothing of the page covers it
    $at = strpos($html, '<template x-teleport="body">');
    expect($at)->toBeInt();
    $dialog = substr($html, (int) $at);
    expect($dialog)->toContain('role="dialog"')
        ->toContain('aria-modal="true"')
        ->toContain('aria-label="Đóng tìm kiếm"')
        ->toContain('id="admin-search-full"')
        ->toContain('aria-controls="admin-search-full"')
        ->toContain('x-trap.noscroll.noautofocus="open"')
        // shown in the same tick as open (x-show would paint a frame later, after show() puts the cursor in the field)
        ->toContain(':class="open ? \'flex\' : \'hidden\'"')
        // the board's phone list has no «Enter» foot: the page carries the drop-down's only
        ->and(substr_count($html, 'Nhấn Enter để xem tất cả kết quả'))->toBe(1)
        ->and(strpos($html, 'Nhấn Enter để xem tất cả kết quả'))->toBeLessThan((int) $at);
});

it('speaks the reader\'s language', function (): void {
    $html = quickSearchPage($this, 'en');
    $dom = HTMLDocument::createFromString($html, LIBXML_NOERROR);

    expect($html)->toContain('Quick results')->toContain('Nothing matches. Press Enter to search all content.')->toContain('Close search');
    $words = json_decode((string) quickSearchOne($dom, '[x-data="bsTopSearch"]')->getAttribute('data-quick-text'), true);
    expect($words['status']['published'])->toBe('Published');
});

it('draws the foot\'s ↵ glyph from the shared icon set', function (): void {
    $svg = Blade::render('<x-bs-admin::icon name="ri-corner-down-left" />');

    expect($svg)->toContain('fill="currentColor"')->toContain('M19.0001 13.9999L19.0002 5');
});

it('draws each row kind\'s tile glyph once as a symbol, so no list row is left with a blank tile', function (): void {
    $html = quickSearchPage($this);

    // the six row kinds, and the four states' icons (searching, lost connection, «Thử lại», the wait)
    foreach (['screen', 'page', 'post', 'product', 'member', 'settings', 'loading', 'offline', 'retry', 'wait'] as $kind) {
        preg_match_all('#<symbol id="admin-search-ic-'.$kind.'"[^>]*>(.*?)</symbol>#s', $html, $found);
        expect($found[1])->toHaveCount(1, "one symbol for {$kind}")
            ->and($found[1][0])->toContain('<path')
            ->and($found[1][0])->not->toContain('<svg');
    }
    expect($html)->toContain(':href="\'#admin-search-ic-\' + r.icon"');
    // every state icon a list draws has its symbol
    preg_match_all('#<use href="\#(admin-search-ic-[a-z]+)"#', $html, $used);
    expect($used[1])->not->toBeEmpty();
    foreach (array_unique($used[1]) as $id) {
        expect($html)->toContain('<symbol id="'.$id.'"');
    }
});

it('draws the board\'s «Tìm hơi nhanh» line for a refused search: a status with the timer icon, the count in the text, no «Thử lại»', function (): void {
    $html = quickSearchPage($this);
    $dom = HTMLDocument::createFromString($html, LIBXML_NOERROR);
    $drop = quickSearchOne($dom, 'header.admin-topbar [x-data="bsTopSearch"] [x-show="drop"]');
    $limit = $drop->querySelector('[x-show="status === \'limit\'"]');

    expect($limit?->getAttribute('role'))->toBe('status')
        ->and($limit?->getAttribute('class'))->toContain('text-text')->not->toContain('text-danger-text')
        ->and($limit?->querySelector('svg')?->getAttribute('class'))->toContain('text-warning-text')
        ->and(trim((string) $limit?->querySelector('b')?->textContent))->toBe('Tìm hơi nhanh — đợi một chút.')
        ->and($limit?->querySelector('button'))->toBeNull()
        // the countdown text is swapped each second without being read out each time
        ->and($limit?->querySelector('[x-text]')?->getAttribute('aria-live'))->toBe('off')
        ->and($html)->toContain('Tìm lại được sau __N__ giây, chữ đã gõ vẫn giữ nguyên.');
});

it('words the refused-search line in each language', function (): void {
    $html = quickSearchPage($this, 'en');

    expect($html)->toContain('Searching a little fast — wait a moment.')->toContain('You can search again in 1 second; your words are kept.')
        ->toContain('You can search again in __N__ seconds; your words are kept.');
});
