<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Support\Builder\FieldGroups;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Theme\Components\ComponentRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * The full-screen builder's properties panel draws a block's fields in board 27's groups: a button per
 * group (icon, name, a one-line summary while closed; aria-expanded + aria-controls), the first group
 * open. A block whose fields make one group draws them flat. The inputs are the same as before; the
 * form under a block's row stays flat.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    DB::connection('pgsql_admin')->table('site_locales')->insert([
        ['site_id' => 1, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
    ]);
});

function bfgMember(): User
{
    $user = User::factory()->create();
    grantRole($user, 'bfg-editor', ['entries.view', 'entries.create', 'entries.edit.any']);

    return $user->fresh() ?? $user;
}

/** @param  list<string>  $locales */
function bfgPage(User $by, array $blocks, array $locales = ['vi']): Entry
{
    $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $by->id, 'meta' => []]);
    foreach ($locales as $locale) {
        $entry->translations()->create(['locale' => $locale, 'title' => "Trang {$locale}", 'slug' => "trang-{$locale}", 'status' => 'draft', 'body' => ['blocks' => $blocks]]);
    }

    return $entry->fresh() ?? $entry;
}

function bfgOpen(User $member, Entry $page, string $locale = 'vi'): Testable
{
    return Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid, 'locale' => $locale])->call('openBuilder')->assertSet('builderOpen', true);
}

/** The summary line of group $key of block 0 in the panel. */
function bfgSummary(string $html, string $key): string
{
    $at = strpos($html, 'aria-controls="pb-grp-0-'.$key.'"');
    expect($at)->not->toBeFalse();
    preg_match('/<span class="pb-grp__s"[^>]*>(.*?)<\/span>/s', substr($html, (int) $at), $m);

    return html_entity_decode(trim($m[1] ?? ''));
}

it('sorts a field into board 27\'s groups, first rule first', function (string $type, string $prop, array $spec, string $group): void {
    expect(FieldGroups::of($type, $prop, $spec))->toBe($group);
})->with([
    'side stats' => ['cta', 'side_items', ['type' => 'list'], 'side'],
    'a button\'s label' => ['hero', 'cta_label', ['type' => 'text'], 'btn'],
    'a view-all link' => ['entry_grid', 'view_all_url', ['type' => 'url'], 'btn'],
    'a contact block\'s Zalo' => ['contact', 'zalo', ['type' => 'url'], 'contact'],
    'hours elsewhere' => ['consult', 'hours', ['type' => 'text'], 'text'],
    'a picture' => ['hero', 'image_url', ['type' => 'image'], 'media'],
    'a video block\'s address' => ['video', 'url', ['type' => 'url'], 'media'],
    'a hand-picked list' => ['product_grid', 'product_keys', ['type' => 'list'], 'src'],
    'a list' => ['features', 'items', ['type' => 'list'], 'list'],
    'a phone anywhere' => ['consult', 'phone', ['type' => 'url'], 'contact'],
    'the count' => ['entry_grid', 'limit', ['type' => 'int'], 'src'],
    'words' => ['hero', 'subheading', ['type' => 'text'], 'text'],
    'a choice' => ['video', 'player_width', ['type' => 'enum'], 'more'],
]);

it('draws a hero\'s fields as «Chữ», «Ảnh & video», «Nút bấm», the first open, each with its summary', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = bfgMember();
        $page = bfgPage($member, [['type' => 'hero', 'props' => [
            'heading' => 'Gia công cơ khí chính xác cho nhà máy và xưởng',
            'subheading' => 'Từ 2009',
            'cta_label' => 'Nhận báo giá', 'cta_url' => '/lien-he',
            'cta2_label' => 'Xem dự án', 'cta2_url' => '/du-an',
        ]]]);

        $c = bfgOpen($member, $page)
            ->assertSee(__('entries.grp.text'))
            ->assertSee(__('entries.grp.media'))
            ->assertSee(__('entries.grp.btn'))
            ->assertDontSee(__('entries.grp.more'))
            ->assertSeeHtml('data-pb-groups="0"')
            ->assertSeeHtml("x-data=\"bsFieldGroups('text')\"")
            ->assertSeeHtml('id="pb-grp-0-btn"')
            // the inputs are as before
            ->assertSeeHtml('wire:model="blocks.0.props.heading"')
            ->assertSeeHtml('wire:model="blocks.0.props.subheading"')
            ->assertSeeHtml('wire:model="blocks.0.props.cta_label"');
        // the panel's form (the form under the block's row, if drawn, stays flat)
        $html = substr($c->html(), (int) strpos($c->html(), 'data-pb-groups="0"'));

        $text = strpos($html, 'data-pb-grp="text"');
        $media = strpos($html, 'data-pb-grp="media"');
        $btn = strpos($html, 'data-pb-grp="btn"');
        expect($text)->toBeInt()->and($media)->toBeGreaterThan($text)->and($btn)->toBeGreaterThan($media)
            // the first group open, the others closed
            ->and($html)->toContain('aria-controls="pb-grp-0-text" aria-expanded="true"')
            ->and($html)->toContain('aria-controls="pb-grp-0-media" aria-expanded="false"')
            ->and(bfgSummary($html, 'text'))->toBe('Gia công cơ khí chính xác cho nhà…')
            ->and(bfgSummary($html, 'media'))->toBe(__('entries.grp.no_image'))
            ->and(bfgSummary($html, 'btn'))->toBe('Nhận báo giá · Xem dự án');
        // the heading field sits in «Chữ», the button's label in «Nút bấm»
        expect(strpos($html, 'blocks.0.props.heading'))->toBeGreaterThan($text)->toBeLessThan($media)
            ->and(strpos($html, 'blocks.0.props.cta_label'))->toBeGreaterThan($btn);
    });
});

it('says «Chưa có nút» and the field count when a group has nothing to show', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = bfgMember();
        $page = bfgPage($member, [['type' => 'hero', 'props' => ['heading' => '', 'cta_label' => '', 'cta_url' => '']]]);

        $html = bfgOpen($member, $page)->html();

        expect(bfgSummary($html, 'btn'))->toBe(__('entries.grp.no_button'))
            ->and(bfgSummary($html, 'text'))->toBe(__('entries.grp.n_items', ['n' => 2]));
    });
});

it('draws a block whose fields make one group flat, with no group buttons', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = bfgMember();
        // «Bài viết mới»: a heading only (a block with a section heading also has its decoration's choices)
        $schema = app(ComponentRegistry::class)->schemaFor('recent_posts');
        expect(FieldGroups::build(['type' => 'recent_posts', 'props' => []], $schema, 'vi'))->toHaveCount(1);
        $page = bfgPage($member, [['type' => 'recent_posts', 'props' => ['heading' => 'Bài mới']]]);

        bfgOpen($member, $page)
            ->assertSeeHtml('wire:key="pb-insp-0"')
            ->assertSeeHtml('wire:model="blocks.0.props.heading"')
            ->assertDontSeeHtml('data-pb-grp=')
            ->assertDontSeeHtml('data-pb-groups=')
            ->assertDontSeeHtml('bsFieldGroups');
    });
});

it('sums up an article grid\'s source with its category named in the language edited', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = bfgMember();
        $news = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 1]);
        $news->translations()->create(['locale' => 'vi', 'name' => 'Tin tức', 'slug' => 'tin-tuc']);
        $news->translations()->create(['locale' => 'en', 'name' => 'News', 'slug' => 'news']);
        $page = bfgPage($member, [['type' => 'entry_grid', 'props' => ['heading' => 'Tin', 'taxonomy_key' => $news->ulid, 'limit' => 4, 'view_all_label' => 'Xem tất cả']]], ['vi', 'en']);

        $html = bfgOpen($member, $page)->assertSee(__('entries.grp.src'))->html();
        expect(bfgSummary($html, 'src'))->toBe('Tin tức · 4 bài · mới nhất')
            ->and(bfgSummary($html, 'btn'))->toBe('Xem tất cả')
            // the old slug field is still not drawn
            ->and($html)->not->toContain('blocks.0.props.taxonomy_slug');

        expect(bfgSummary(bfgOpen($member, $page, 'en')->html(), 'src'))->toBe('News · 4 bài · mới nhất');
    });
});

it('sums up a hand-picked product grid by its count', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = bfgMember();
        $page = bfgPage($member, [['type' => 'product_grid', 'props' => ['heading' => 'SP', 'source' => 'picked', 'product_keys' => [(string) Str::ulid(), (string) Str::ulid()]]]]);

        expect(bfgSummary(bfgOpen($member, $page)->html(), 'src'))->toBe('Chọn tay · 2 sản phẩm');
    });
});

it('sums up a contact block by its phone, without tel:', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = bfgMember();
        $page = bfgPage($member, [['type' => 'contact', 'props' => ['heading' => 'Liên hệ', 'phone' => 'tel:0915668383', 'address' => 'Số 1 Đường Lớn, Phường Hoàng Liệt, Hà Nội']]]);

        expect(bfgSummary(bfgOpen($member, $page)->html(), 'contact'))->toBe('0915668383');
    });
});

it('keeps a field the source has no use for out of its group and out of the closed summary', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $registry = app(ComponentRegistry::class);
        $groups = static fn (string $type, array $props): array => array_column(FieldGroups::build(['type' => $type, 'props' => $props], $registry->schemaFor($type), 'vi'), null, 'key');
        $count = static fn (int $n): string => __('entries.grp.n_items', ['n' => $n]);

        $category = $groups('entry_grid', []);
        expect($category['src']['props'])->toContain('taxonomy_key', 'limit', 'offset')
            ->and($category['more']['props'])->toContain('tabs')
            ->and($category['more']['summary'])->toBe($count(count($category['more']['props'])));

        $picked = $groups('entry_grid', ['source' => 'picked']);
        expect($picked['src']['props'])->toContain('source', 'entry_keys')->not->toContain('taxonomy_key', 'limit', 'offset')
            ->and($picked['more']['props'])->not->toContain('tabs')
            ->and($picked['more']['summary'])->toBe($count(count($category['more']['props']) - 1))
            // the form still walks every field, so none takes another's place when the source changes
            ->and($picked['src']['places'])->toBe($category['src']['places'])
            ->and($picked['more']['places'])->toBe($category['more']['places']);

        expect($groups('product_grid', [])['src']['props'])->toContain('source', 'limit', 'sort')->not->toContain('taxonomy_key')
            ->and($groups('product_grid', ['source' => 'category'])['src']['props'])->toContain('taxonomy_key', 'limit', 'sort')
            ->and($groups('product_grid', ['source' => 'picked'])['src']['props'])->toContain('product_keys')->not->toContain('taxonomy_key', 'limit', 'sort');

        // a group with nothing left to draw is no group
        $only = ['source' => ['type' => 'enum'], 'heading' => ['type' => 'text'], 'tabs' => ['type' => 'enum']];
        expect(array_column(FieldGroups::build(['type' => 'entry_grid', 'props' => []], $only, 'vi'), 'key'))->toContain('more')
            ->and(array_column(FieldGroups::build(['type' => 'entry_grid', 'props' => ['source' => 'picked']], $only, 'vi'), 'key'))->not->toContain('more');
    });
});
