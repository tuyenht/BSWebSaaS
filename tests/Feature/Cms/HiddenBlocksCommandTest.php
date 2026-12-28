<?php

use App\Modules\Admin\Console\ListHiddenBlocks;
use App\Modules\Cms\Enums\RevisionKind;
use App\Modules\Cms\Models\ContentBlock;
use App\Modules\Cms\Models\ContentBlockTranslation;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryDraft;
use App\Modules\Cms\Models\EntryRevision;
use App\Modules\Cms\Models\Menu;
use App\Modules\Cms\Models\MenuItem;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/*
 * cms:hidden-blocks: lists, website by website, every place that keeps a block hidden from visitors, so
 * someone about to put back a release that would show them knows which they are. It writes nothing.
 */

beforeEach(function (): void {
    seedTenancy();
});

/** @return array<string, mixed> */
function lhbCta(string $heading, bool $hidden = false): array
{
    return ['type' => 'cta', 'props' => ['heading' => $heading]] + ($hidden ? ['disabled' => true] : []);
}

/** A page of the current site with $blocks in Vietnamese. */
function lhbPage(string $slug, array $blocks, string $status = 'published'): Entry
{
    $page = Entry::query()->create(['type' => 'page', 'status' => $status, 'meta' => []] + ($status === 'published' ? ['published_at' => now()] : []));
    $page->translations()->create(['locale' => 'vi', 'title' => 'Trang', 'slug' => $slug, 'status' => $status, 'body' => ['blocks' => $blocks]]);

    return $page->fresh();
}

/** @return array{0: int, 1: string} the exit code and what was printed */
function lhbRun(array $options = []): array
{
    $code = Artisan::call('cms:hidden-blocks', $options);

    return [$code, Artisan::output()];
}

it('lists the hidden blocks of every kind of place, website by website, and changes nothing', function (): void {
    $slots = static fn (string $slot): array => [$slot => ['vi' => ['blocks' => [lhbCta('Chữ riêng', true), lhbCta('B')]]]];
    [$page, $draft, $shared, $category, $item] = app(Tenancy::class)->enter(1, function () use ($slots): array {
        lhbPage('khong-an', [lhbCta('A')]);
        $page = lhbPage('co-khoi-an', [lhbCta('Chữ riêng', true), lhbCta('B'), lhbCta('C', true)]);
        $draft = lhbPage('co-thay-doi', [lhbCta('A')]);
        EntryDraft::query()->create(['entry_id' => $draft->id, 'content' => ['v' => 1, 'shared' => [], 'locales' => [
            'vi' => ['title' => 'Trang', 'slug' => 'co-thay-doi', 'body' => ['blocks' => [lhbCta('A', true)]]],
            'en' => ['title' => 'Page', 'slug' => 'a-change', 'body' => ['blocks' => [lhbCta('A')]]],
        ]]]);
        $shared = ContentBlock::query()->create(['key' => 'khoi-chung', 'name' => 'Khối chung', 'region' => 'menu', 'status' => 'published']);
        ContentBlockTranslation::query()->create(['content_block_id' => $shared->id, 'locale' => 'vi', 'body' => ['blocks' => [lhbCta('A', true), lhbCta('B')]]]);
        $whole = ContentBlock::query()->create(['key' => 'khong-an', 'name' => 'Khối khác', 'region' => 'menu', 'status' => 'published']);
        ContentBlockTranslation::query()->create(['content_block_id' => $whole->id, 'locale' => 'vi', 'body' => ['blocks' => [lhbCta('B')]]]);
        SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'layout_blocks'], ['value' => $slots('after_post')]);
        $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0, 'meta' => ['layout_blocks' => $slots('after_list') + ['before_list' => 'none']]]);
        $category->translations()->create(['locale' => 'vi', 'name' => 'Tin tức', 'slug' => 'tin-tuc']);
        $menu = Menu::query()->create(['name' => 'Chính', 'handle' => 'chinh']);
        $panel = static fn (ContentBlock $block): MenuItem => MenuItem::query()->create(['menu_id' => $menu->id, 'position' => 0, 'link_type' => 'url', 'url' => '/', 'meta' => ['mega' => ['type' => 'block', 'block' => $block->ulid]]]);
        $panel($whole);

        return [$page, $draft, $shared->fresh(), $category->fresh(), $panel($shared)->fresh()];
    });
    $other = app(Tenancy::class)->enter(2, fn (): Entry => lhbPage('trang-nha-khac', [lhbCta('A', true)], 'draft'));
    app(Tenancy::class)->enter(1, fn () => EntryRevision::query()->create([
        'entry_id' => $page->id, 'locale' => 'vi', 'kind' => RevisionKind::cases()[0], 'snapshot' => ['body' => ['blocks' => [lhbCta('A', true)]]],
    ]));
    $rows = static fn (): array => array_map(
        static fn (int $site): string => app(Tenancy::class)->enter($site, static fn (): string => (string) json_encode(array_map(
            static fn (string $table): array => DB::table($table)->orderBy('id')->get()->all(),
            ['entries', 'entry_translations', 'entry_drafts', 'entry_revisions', 'content_blocks', 'content_block_translations', 'site_settings', 'taxonomies', 'menu_items'],
        ))),
        [1, 2],
    );
    $before = $rows();

    [$code, $out] = lhbRun();

    expect($code)->toBe(0)
        ->and(array_values(array_filter(explode("\n", $out), static fn (string $line): bool => str_starts_with($line, 'Site '))))->toBe([
            "Site 1 · page · co-khoi-an ({$page->ulid}) · vi · live · 2 hidden",
            "Site 1 · pending change · co-thay-doi ({$draft->ulid}) · vi · waiting · 1 hidden",
            "Site 1 · shared block · khoi-chung ({$shared->ulid}) · vi · published · 1 hidden",
            'Site 1 · website slot · after_post · vi · live · 1 hidden',
            "Site 1 · category slot · tin-tuc ({$category->ulid}) after_list · vi · live · 1 hidden",
            "Site 1 · menu panel · {$item->ulid} · every language · shows shared block {$shared->ulid} · 1 hidden",
            "Site 2 · page · trang-nha-khac ({$other->ulid}) · vi · not live · 1 hidden",
        ])
        ->and($out)->toContain('Hidden blocks in 7 place(s) on 2 of ')
        ->toContain('2 page(s), 0 post(s), 1 pending change(s), 1 shared block(s), 1 website slot(s), 1 category slot(s), 1 menu panel(s); 1 saved version(s) hold one too. Nothing was changed.')
        // the page's own text stays off the log
        ->not->toContain('Chữ riêng')
        ->and($rows())->toBe($before);
});

it('counts every place but prints no more than asked, and lists a page in the Trash as such', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        lhbPage('mot', [lhbCta('A', true)])->delete();
        lhbPage('hai', [lhbCta('A', true)]);
        lhbPage('ba', [lhbCta('A', true)]);
    });

    [$code, $out] = lhbRun(['--limit' => 1]);
    expect($code)->toBe(0)
        ->and(substr_count($out, 'Site 1 · '))->toBe(1)
        ->and($out)->toContain('Site 1 · page · mot (')->toContain('· in the Trash · 1 hidden')
        ->toContain('… and 2 more place(s)')->toContain('Hidden blocks in 3 place(s) on 1 of ');

    expect(lhbRun(['--limit' => 'x'])[0])->toBe(ListHiddenBlocks::INVALID);
});

it('takes nothing hidden for a success, and reads only a real hidden block as one', function (): void {
    app(Tenancy::class)->enter(1, fn (): Entry => lhbPage('khong-an', [['type' => 'cta', 'props' => ['heading' => 'A', 'extra' => ['disabled' => true]]]]));

    [$code, $out] = lhbRun();
    expect($code)->toBe(0)->and($out)->not->toContain('Site 1')->toContain('Hidden blocks in 0 place(s) on 0 of ');
});

it('reads past one chunk of places', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $page = lhbPage('goc', [lhbCta('A', true)]);
        // the same row under many languages' worth of pages: 200 more, by one statement
        DB::statement('insert into entries (site_id, type, status, meta, ulid, created_at, updated_at)
            select site_id, type, \'draft\', meta, left(ulid, 20) || lpad(n::text, 6, \'0\'), created_at, updated_at from entries, generate_series(1, 200) n where id = ?', [$page->id]);
        DB::statement('insert into entry_translations (site_id, entry_id, locale, title, slug, status, body, created_at, updated_at)
            select e.site_id, e.id, t.locale, t.title, \'ban-\' || e.id, \'draft\', t.body, t.created_at, t.updated_at
            from entries e, entry_translations t where t.entry_id = ? and e.id <> ? and e.site_id = 1', [$page->id, $page->id]);
    });

    [$code, $out] = lhbRun(['--limit' => 0]);
    expect($code)->toBe(0)->and($out)->toContain('Hidden blocks in 201 place(s) on 1 of ');
});

it('fails and says the list is incomplete when a website cannot be read, without quoting the database', function (): void {
    app(Tenancy::class)->enter(2, fn (): Entry => lhbPage('hai', [lhbCta('A', true)]));
    Entry::retrieved(static function (): void {
        throw new RuntimeException('chi tiết nội bộ');
    });

    try {
        [$code, $out] = lhbRun();
    } finally {
        Entry::getEventDispatcher()->forget('eloquent.retrieved: '.Entry::class);
    }
    expect($code)->toBe(1)
        ->and($out)->toContain('INCOMPLETE: ')->toContain('Site 2: could not be read to the end (RuntimeException).')->not->toContain('chi tiết nội bộ');
});
