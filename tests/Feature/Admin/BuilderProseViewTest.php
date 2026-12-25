<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Cms\Models\Entry;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * «Soạn thảo» of the full-screen builder (board 27): a formatted-text block's field in the panel is
 * one writing area with «Mở khung lớn», never its code; the view lists the page's blocks in their order,
 * each formatted-text block a writing card, any other block a card back to the builder; with none,
 * «Chưa có nội dung văn bản» and «Thêm đoạn văn bản», which adds one. What the browser writes is
 * cleaned by the server when it is saved. The writing itself is admin-rich-editor.js (proseAreas).
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
});

function bpvMember(): User
{
    $user = User::factory()->create();
    grantRole($user, 'bpv-editor', ['entries.view', 'entries.create', 'entries.edit.any']);

    return $user->fresh() ?? $user;
}

function bpvPage(User $by, array $blocks): Entry
{
    $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $by->id, 'meta' => []]);
    $entry->translations()->create(['locale' => 'vi', 'title' => 'Giới thiệu', 'slug' => 'gioi-thieu', 'status' => 'draft', 'body' => ['blocks' => $blocks]]);

    return $entry->fresh() ?? $entry;
}

function bpvCta(string $heading): array
{
    return ['type' => 'cta', 'props' => ['heading' => $heading]];
}

function bpvText(string $html): array
{
    return ['type' => 'richtext_html', 'props' => ['html' => $html]];
}

function bpvOpen(User $member, Entry $page): Testable
{
    return Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid])->call('openBuilder')->assertSet('builderOpen', true);
}

/** The cards of «Soạn thảo» in the order drawn: "text:<i>" for a writing card, "block:<i>" for another block. */
function bpvCards(string $html): array
{
    $at = strpos($html, 'data-pb-prose');
    expect($at)->not->toBeFalse();
    preg_match_all('/data-pv-card data-pv-i="(\d+)"|data-pv-block="(\d+)"/', substr($html, (int) $at), $m, PREG_SET_ORDER);

    return array_map(fn (array $hit): string => ($hit[1] ?? '') !== '' ? 'text:'.$hit[1] : 'block:'.$hit[2], $m);
}

it('draws a formatted-text field of the panel as a writing area with «Mở khung lớn», never as code', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = bpvMember();
        $page = bpvPage($member, [bpvCta('Gọi ngay'), bpvText('<p>Chúng tôi</p>')]);

        $html = bpvOpen($member, $page)->html();

        expect($html)->toContain('data-pv-open="1"')
            ->toContain('Mở khung lớn')
            ->toContain('Nhấn Enter để sang đoạn mới.')
            ->toContain('wire:model="blocks.1.props.html"')
            ->not->toMatch('/<textarea[^>]*blocks\.1\.props\.html/');
    });
});

it('lists the page\'s blocks in «Soạn thảo» in their order, a writing card for each formatted text', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = bpvMember();
        $page = bpvPage($member, [bpvCta('Mở đầu'), bpvText('<p>Một &amp; hai</p>'), bpvCta('Kết'), bpvText('<h2>Ba</h2>')]);

        $c = bpvOpen($member, $page);
        $html = $c->html();

        expect(bpvCards($html))->toBe(['block:0', 'text:1', 'block:2', 'text:3'])
            // the card holds the text it starts with; the field it writes into is the block's own
            ->and($html)->toContain('data-pv-now="&lt;p&gt;Một &amp;amp; hai&lt;/p&gt;"')
            ->toContain('wire:model="blocks.3.props.html"')
            ->toContain('Khối bố cục — sửa trong Trình dựng')
            ->toContain('Quay lại bố cục')
            ->toContain('data-pv-cmd="bold"')
            ->toContain('data-pv-del="3"')
            ->not->toContain('Chưa có nội dung văn bản');
    });
});

it('says there is no text yet on a page without formatted text, and draws nothing while the builder is closed', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = bpvMember();
        $page = bpvPage($member, [bpvCta('Gọi ngay'), bpvCta('Liên hệ')]);

        $closed = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid])->html();
        expect($closed)->not->toContain('data-pv-block=')
            ->not->toContain('Chưa có nội dung văn bản');

        $html = bpvOpen($member, $page)->html();
        expect(bpvCards($html))->toBe(['block:0', 'block:1'])
            ->and($html)->toContain('Chưa có nội dung văn bản')
            ->toContain('Thêm đoạn văn bản');
    });
});

it('puts «Soạn thảo | Trình dựng» on the bar, and «Quay lại bố cục» only for a view opened from one block', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = bpvMember();
        $page = bpvPage($member, [bpvCta('Gọi ngay')]);

        $html = bpvOpen($member, $page)->html();
        $bar = substr($html, (int) strpos($html, 'class="pb-tb"'), 4000);

        // the pair after the title, «Soạn thảo» first; pressed as the view shows; hidden in a block's context
        expect($bar)->toMatch('/class="pb-title".*data-pb-mode.*data-pb-tab="prose".*Soạn thảo.*data-pb-tab="builder".*Trình dựng/s')
            ->toContain('x-show="!pvCtx" data-pb-mode')
            ->toContain('x-on:click="mode(true, $el)"')
            ->toContain('x-on:click="mode(false, $el)"')
            ->and($html)->toMatch('/<div x-show="pvCtx">\s*<button type="button" class="pb-pv__back"/')
            // a page with no formatted text: the bar's «Soạn thảo» opens on the empty state
            ->toContain('Chưa có nội dung văn bản');
    });
});

it('adds a formatted-text block at the end from «Thêm đoạn văn bản», and still refuses a kind it does not know', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = bpvMember();
        $page = bpvPage($member, [bpvCta('Gọi ngay'), bpvCta('Liên hệ')]);

        $c = bpvOpen($member, $page)->call('addBlock', 'richtext_html')->assertHasNoErrors()->assertReturned(2);
        expect(array_column($c->get('blocks'), 'type'))->toBe(['cta', 'cta', 'richtext_html'])
            ->and(bpvCards($c->html()))->toBe(['block:0', 'block:1', 'text:2']);

        $c->call('addBlock', 'not_a_block')->assertReturned(null)->assertHasErrors('blocks');
        expect($c->get('blocks'))->toHaveCount(3);
    });
});

it('stores what is written in «Soạn thảo» cleaned, whatever the browser sends', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = bpvMember();
        $page = bpvPage($member, [bpvCta('Gọi ngay'), bpvText('<p>Cũ</p>')]);

        bpvOpen($member, $page)
            ->set('blocks.1.props.html', '<p onclick="steal()">Mới <strong onerror="alert(1)">đậm</strong></p><script>alert(2)</script><p><a href="javascript:alert(3)">bấm</a></p>')
            ->call('save')
            ->assertHasNoErrors();

        $stored = $page->fresh()?->translationFor('vi')?->body['blocks'][1]['props']['html'] ?? '';
        expect($stored)->toContain('Mới <strong>đậm</strong>')
            ->not->toContain('<script')
            ->not->toContain('onerror')
            ->not->toContain('onclick')
            ->not->toContain('javascript:');
    });
});

it('opens the builder with «Soạn thảo» on a flat query budget, however many blocks the page holds', function (): void {
    $ulids = [];
    $member = null;
    app(Tenancy::class)->enter(1, function () use (&$ulids, &$member): void {
        $member = bpvMember();
        $ulids['few'] = bpvPage($member, [bpvCta('A'), bpvText('<p>Một</p>')])->ulid;
        $many = [];
        for ($n = 0; $n < 6; $n++) {
            $many[] = bpvCta('Khối '.$n);
            $many[] = bpvText('<p>Đoạn '.$n.'</p>');
        }
        $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $member->id, 'meta' => []]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Dịch vụ', 'slug' => 'dich-vu', 'status' => 'draft', 'body' => ['blocks' => $many]]);
        $ulids['many'] = $entry->ulid;
    });

    $cards = [];
    $open = function (string $ulid) use ($member, &$cards): int {
        app()->forgetScopedInstances();
        $html = '';
        $n = countQueries(function () use ($member, $ulid, &$html): void {
            $html = $this->actingAs($member)->get("http://a.test/admin/content/{$ulid}/edit?builder=1")->assertOk()->content();
        });
        $cards[$ulid] = substr_count($html, 'data-pv-card ');

        return $n;
    };
    $open($ulids['few']); // warm the member's caches first
    $few = $open($ulids['few']);
    $many = $open($ulids['many']);

    expect($cards[$ulids['few']])->toBe(1)->and($cards[$ulids['many']])->toBe(6);
    expect($many)->toBe($few);
});
