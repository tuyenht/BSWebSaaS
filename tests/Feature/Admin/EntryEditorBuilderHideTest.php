<?php

use App\Modules\Admin\Livewire\Blocks\Editor as BlockEditor;
use App\Modules\Admin\Livewire\Categories\BandEditor;
use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Support\Builder\BuilderClipboard;
use App\Modules\Admin\Support\Entries\EntryBodyLines;
use App\Modules\Admin\Support\Entries\PendingChangeDiff;
use App\Modules\Cms\Actions\Taxonomies\CreateTaxonomy;
use App\Modules\Cms\Data\TaxonomyData;
use App\Modules\Cms\Models\BlockUsage;
use App\Modules\Cms\Models\ContentBlock;
use App\Modules\Cms\Models\ContentBlockTranslation;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryDraft;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Queries\PublishChecklist;
use App\Modules\Cms\Validation\ValidPageJson;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Theme\Components\BlockReference;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Testing\TestResponse;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Fixtures\StorefrontCards;

/*
 * «Ẩn / hiện với khách» of «Trình dựng» (board 27): the block keeps its place and its content, is drawn
 * dimmed in the builder's own frame, and is a change like any other (undo, a save, a version, a copy).
 * Shown again, the page is stored as it was before. Only `true` is ever taken as hidden.
 */

const EHB_NONCE = '0123456789abcdef0123456789abcdef';

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    Storage::fake('r2');
    config(['media.storage_enforce' => false]);
    StorefrontCards::pinMediaConfig();
});

/** A member of the current site; call inside its tenancy. */
function ehbMember(array $permissions = ['entries.view', 'entries.create', 'entries.edit.any']): User
{
    $user = User::factory()->create();
    grantRole($user, 'ehb-'.md5(implode(',', $permissions)), $permissions);

    return $user->fresh() ?? $user;
}

/** A draft page of the current site with $blocks. */
function ehbPage(User $by, array $blocks, string $slug = 'gioi-thieu'): Entry
{
    $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $by->id, 'meta' => []]);
    $entry->translations()->create(['locale' => 'vi', 'title' => 'Giới thiệu', 'slug' => $slug, 'status' => 'draft', 'body' => ['blocks' => $blocks]]);

    return $entry->fresh() ?? $entry;
}

/** @return array<string, mixed> */
function ehbCta(string $heading, bool $hidden = false): array
{
    return ['type' => 'cta', 'props' => ['heading' => $heading]] + ($hidden ? ['disabled' => true] : []);
}

function ehbOpen(User $member, Entry $page): Testable
{
    return Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid]);
}

/** @return list<int> the places of the hidden blocks being edited */
function ehbHidden(Testable $c): array
{
    return array_keys(array_filter($c->get('blocks'), static fn (array $b): bool => ($b['disabled'] ?? null) === true));
}

/** The body stored for the Vietnamese version, byte for byte as the database holds it. */
function ehbStored(Entry $page): string
{
    return (string) DB::table('entry_translations')->where('entry_id', $page->id)->where('locale', 'vi')->value('body');
}

/** @param  list<mixed>  $blocks */
function ehbFrame(User $user, string $ulid, array $blocks): TestResponse
{
    app()->forgetScopedInstances();
    foreach (app('router')->getRoutes() as $route) {
        $route->flushController();
    }
    app(TeamContext::class)->forget();

    return test()->actingAs($user)->post("http://a.test/admin/content/{$ulid}/builder-preview", [
        'locale' => 'vi', 'title' => 'Giới thiệu', 'nonce' => EHB_NONCE, 'blocks' => json_encode($blocks, JSON_UNESCAPED_UNICODE),
    ], ['Accept' => 'text/html']);
}

it('hides a block in its place and shows it again, one step each, saying so', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = ehbMember();
        $c = ehbOpen($member, ehbPage($member, [ehbCta('A'), ehbCta('B'), ehbCta('C')]));
        $before = $c->get('blocks');
        $v = $c->get('layoutVersion');

        $c->call('hideBlock', 1, true)->assertHasNoErrors()->assertDispatched('bs-toast', text: 'Đã ẩn khối — khách sẽ không thấy');
        expect(ehbHidden($c))->toBe([1])
            ->and($c->get('blocks.1.props.heading'))->toBe('B')
            ->and($c->get('layoutVersion'))->toBe($v + 1)
            ->and($c->html())->toContain('data-pb-off="1"')->toContain('data-pb-hidden-at="[1]"')->not->toContain('data-pb-off="0"');

        // the same press sent again changes nothing
        $c->call('hideBlock', 1, true);
        expect($c->get('layoutVersion'))->toBe($v + 1);

        $c->call('hideBlock', 1, false)->assertDispatched('bs-toast', text: 'Đã hiện lại khối');
        expect($c->get('blocks'))->toBe($before)
            ->and($c->get('layoutVersion'))->toBe($v + 2)
            ->and($c->html())->not->toContain('data-pb-off="');
    });
});

it('stores the key only while the block is hidden: shown again, the page is stored byte for byte as before', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = ehbMember();
        $page = ehbPage($member, [ehbCta('A'), ehbCta('B')]);
        $c = ehbOpen($member, $page);
        $c->set('blocks.0.props.heading', 'A1')->call('save')->assertHasNoErrors();
        $plain = ehbStored($page);
        expect($plain)->not->toContain('disabled');

        $c->call('hideBlock', 0, true)->call('save')->assertHasNoErrors();
        $body = EntryTranslation::query()->where('entry_id', $page->id)->firstOrFail()->body['blocks'];
        expect($body[0]['disabled'] ?? null)->toBeTrue()
            ->and($body[0]['props']['heading'])->toBe('A1')
            ->and($body[1])->not->toHaveKey('disabled');

        // opened afresh, it is still hidden; shown again and saved, nothing of it is left
        $again = ehbOpen($member, $page);
        expect(ehbHidden($again))->toBe([0]);
        $again->call('hideBlock', 0, false)->call('save')->assertHasNoErrors();
        expect(ehbStored($page))->toBe($plain);
    });
});

it('takes back a hide with «Hoàn tác», and the hide again with «Làm lại»', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = ehbMember();
        $c = ehbOpen($member, ehbPage($member, [ehbCta('A'), ehbCta('B')]));
        $snap = static fn (): string => (string) json_encode($c->get('blocks'), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $shown = $snap();
        $c->call('hideBlock', 0, true);
        $hidden = $snap();

        $c->call('restoreLayout', $shown, $c->get('layoutVersion'))->assertHasNoErrors();
        expect(ehbHidden($c))->toBe([]);
        $c->call('restoreLayout', $hidden, $c->get('layoutVersion'))->assertHasNoErrors();
        expect(ehbHidden($c))->toBe([0]);
    });
});

it('changes nothing for a place or a state it cannot read', function (mixed $index, mixed $hide): void {
    app(Tenancy::class)->enter(1, function () use ($index, $hide): void {
        $member = ehbMember();
        $c = ehbOpen($member, ehbPage($member, [ehbCta('A'), ehbCta('B')]));
        $now = $c->get('blocks');
        $c->call('hideBlock', $index, $hide)->assertHasNoErrors()->assertNotDispatched('bs-toast');
        expect($c->get('blocks'))->toBe($now);
    });
})->with([
    'no such block' => [5, true],
    'before the first' => [-1, true],
    'a word' => [0, 'true'],
    'a number' => [0, 1],
    'nothing' => [0, null],
    'already shown' => [0, false],
]);

it('does not offer to hide a shared block’s place, and can show one that is hidden', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = ehbMember();
        $shared = ContentBlock::query()->create(['key' => 'chung', 'name' => 'Khối chung', 'region' => 'inline', 'status' => 'published']);
        $ref = ['type' => BlockReference::TYPE, 'props' => [BlockReference::PROP => $shared->ulid]];
        $c = ehbOpen($member, ehbPage($member, [ehbCta('A'), $ref, $ref + ['disabled' => true]]));
        expect($c->html())->toContain('data-pb-shared-at="[1,2]"');

        $c->call('hideBlock', 1, true);
        expect(ehbHidden($c))->toBe([2]);
        $c->call('hideBlock', 2, false);
        expect(ehbHidden($c))->toBe([]);
    });
});

it('lets no member without the right to edit hide a block', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = ehbMember(['entries.view', 'entries.edit.any']);
        $c = ehbOpen($member, ehbPage($member, [ehbCta('A')]));
        // the right to edit taken away while the editor is open
        Role::findByName('ehb-'.md5('entries.view,entries.edit.any'))->syncPermissions(['entries.view']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $c->call('hideBlock', 0, true)->assertForbidden();
    });
});

it('refuses any other value of the key wherever a layout comes in', function (mixed $value): void {
    $block = ['type' => 'cta', 'props' => ['heading' => 'A'], 'disabled' => $value];
    [$member, $ulid] = app(Tenancy::class)->enter(1, function () use ($block): array {
        $member = ehbMember();
        $page = ehbPage($member, [ehbCta('A')]);

        // the content rules, and the last check before the database
        expect(Validator::make(['body' => [$block]], ['body' => [app(ValidPageJson::class)]])->fails())->toBeTrue()
            ->and(fn () => $page->translations()->firstOrFail()->update(['body' => ['blocks' => [$block]]]))->toThrow(InvalidArgumentException::class);

        // a layout the browser sends back
        $c = ehbOpen($member, $page);
        $now = $c->get('blocks');
        $c->call('restoreLayout', (string) json_encode([$block]), $c->get('layoutVersion'))->assertReturned(null);
        expect($c->get('blocks'))->toBe($now);

        return [$member, $page->ulid];
    });
    expect(ehbFrame($member, $ulid, [$block])->getStatusCode())->toBe(422);
})->with(['false' => [false], 'the word' => ['true'], 'one' => [1], 'a list' => [[true]]]);

it('accepts a hidden block in the content rules', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        expect(Validator::make(['body' => [ehbCta('A', true)]], ['body' => [app(ValidPageJson::class)]])->fails())->toBeFalse();
    });
});

it('draws a hidden block dimmed in the builder’s frame only, leading nothing, never on the website', function (): void {
    [$member, $ulid] = app(Tenancy::class)->enter(1, function (): array {
        $member = ehbMember();

        return [$member, StorefrontCards::page('/dung', 'Trang dựng', [ehbCta('Khách thấy')])->ulid];
    });
    $band = static fn (string $title): array => ['type' => 'page_header', 'props' => ['title' => $title]];
    $html = (string) ehbFrame($member, $ulid, [$band('Băng ẩn') + ['disabled' => true], ehbCta('Khối ẩn', true), $band('Băng khách thấy'), ehbCta('Khách thấy')])->assertOk()->getContent();

    expect($html)->toMatch('/<[a-z]+ data-pb-i="1" data-pb-hidden[^>]*>(?:(?!data-pb-i).)*Khối ẩn/s')
        ->toMatch('/<[a-z]+ data-pb-i="0" data-pb-hidden/')
        ->toMatch('/<[a-z]+ data-pb-i="3"(?! data-pb-hidden)[^>]*>(?:(?!data-pb-i).)*Khách thấy/s')
        ->and(substr_count($html, 'data-pb-hidden'))->toBe(2);

    // stored hidden, the website shows none of it, whatever its address asks
    app(Tenancy::class)->enter(1, fn () => EntryTranslation::query()->where('slug', 'dung')->firstOrFail()->update(['body' => ['blocks' => [ehbCta('Khối ẩn', true), ehbCta('Khách thấy')]]]));
    foreach (['http://a.test/dung', 'http://a.test/dung?marks=1'] as $url) {
        app()->forgetScopedInstances();
        expect((string) $this->get($url)->assertOk()->getContent())->toContain('Khách thấy')->not->toContain('Khối ẩn')->not->toContain('data-pb-');
    }
});

it('marks in the frame what a hidden shared block brings, and one that shows nothing', function (): void {
    [$member, $ulid, $ref, $draft] = app(Tenancy::class)->enter(1, function (): array {
        $member = ehbMember();
        $shared = ContentBlock::query()->create(['key' => 'chung', 'name' => 'Khối chung', 'region' => 'inline', 'status' => 'published']);
        ContentBlockTranslation::query()->create(['content_block_id' => $shared->id, 'locale' => 'vi', 'body' => ['blocks' => [ehbCta('Phần chung'), ehbCta('Bên trong đang ẩn', true)]]]);
        $draft = ContentBlock::query()->create(['key' => 'nhap', 'name' => 'Khối nháp', 'region' => 'inline', 'status' => 'draft']);
        $ref = static fn (ContentBlock $b): array => ['type' => BlockReference::TYPE, 'props' => [BlockReference::PROP => $b->ulid], 'disabled' => true];

        return [$member, StorefrontCards::page('/dung', 'Trang dựng', [ehbCta('A')])->ulid, $ref($shared), $ref($draft)];
    });
    $html = (string) ehbFrame($member, $ulid, [ehbCta('A'), $ref, $draft])->assertOk()->getContent();

    expect($html)->toMatch('/<[a-z]+ data-pb-i="1" data-pb-hidden[^>]*>(?:(?!data-pb-i).)*Phần chung/s')
        ->not->toContain('Bên trong đang ẩn')
        ->toContain('<div data-pb-i="2" data-pb-empty="draft" data-pb-hidden></div>');
});

it('keeps a hidden block hidden when it is copied, made twice or pasted', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = ehbMember();
        $c = ehbOpen($member, ehbPage($member, [ehbCta('A', true), ehbCta('B')]));
        $c->call('duplicateBlock', 0);
        expect(ehbHidden($c))->toBe([0, 1]);

        $c->call('copyBlock', 0);
        expect(app(BuilderClipboard::class)->block()['block']['disabled'] ?? null)->toBeTrue();
        $other = ehbOpen($member, ehbPage($member, [ehbCta('X'), ehbCta('Y')], 'trang-khac'))->call('openBuilder')->call('pasteBlock');
        expect(ehbHidden($other))->toBe([2]);
    });
});

it('keeps the pictures and the shared block of a hidden block counted as used', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = ehbMember();
        $picture = StorefrontCards::media('anh-an');
        $shared = ContentBlock::query()->create(['key' => 'chung', 'name' => 'Khối chung', 'region' => 'inline', 'status' => 'published']);
        $page = ehbPage($member, [
            ['type' => 'hero', 'props' => ['heading' => 'A', 'image_url' => $picture->id], 'disabled' => true],
            ['type' => BlockReference::TYPE, 'props' => [BlockReference::PROP => $shared->ulid], 'disabled' => true],
            ehbCta('B'),
        ]);
        ehbOpen($member, $page)->set('blocks.2.props.heading', 'C')->call('save')->assertHasNoErrors();

        expect(DB::table('mediables')->where('media_id', $picture->id)->exists())->toBeTrue()
            ->and(BlockUsage::query()->where('content_block_id', $shared->id)->exists())->toBeTrue();
    });
});

it('raises no warning about a hidden block before publishing, and the same one once it is shown', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = ehbMember();
        $gone = ['type' => 'form', 'props' => ['form_key' => 'khong-co-bieu-mau-nay']];
        $of = static fn (array $blocks): array => app(PublishChecklist::class)->errors(['vi' => $blocks]);

        expect($of([ehbCta('Xưởng cơ khí'), $gone]))->not->toBe([])
            ->and($of([ehbCta('Xưởng cơ khí'), $gone + ['disabled' => true]]))->toBe([]);
    });
});

it('says before publishing that a language whose blocks are all hidden shows an empty page, also the only one', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $of = static fn (array $bodies): array => array_map(
            static fn (array $item): array => [$item['level'], $item['locale'], $item['index'], $item['text']],
            app(PublishChecklist::class)->check($bodies),
        );
        $hidden = static fn (string $locale, string $lang): array => ['warn', $locale, null, __('entries.pf.all_hidden', ['lang' => $lang])];

        expect(__('entries.pf.all_hidden', ['lang' => 'Tiếng Việt']))->toBe('Mọi khối của bản Tiếng Việt đang ẩn với khách — khách sẽ thấy trang trống.')
            ->and($of(['vi' => [ehbCta('A', true), ehbCta('B', true)]]))->toBe([$hidden('vi', __('entries.language_vi'))])
            // it is a thing to look at, never a stop
            ->and(app(PublishChecklist::class)->errors(['vi' => [ehbCta('A', true)]]))->toBe([])
            ->and($of(['vi' => [ehbCta('A', true), ehbCta('B')]]))->toBe([])
            // a page with no block at all is still said nothing about; an empty language beside another still is
            ->and($of(['vi' => []]))->toBe([])
            ->and($of(['vi' => [ehbCta('A')], 'en' => [ehbCta('A', true)]]))->toBe([$hidden('en', __('entries.language_en'))])
            ->and($of(['vi' => [ehbCta('A', true)], 'en' => []]))->toBe([
                $hidden('vi', __('entries.language_vi')),
                ['warn', 'en', null, __('entries.pf.empty_locale', ['lang' => __('entries.language_en')])],
            ]);
    });
});

it('names the content as missing while every block is hidden', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = ehbMember();
        $missing = fn (Testable $c): array => (fn (): array => $this->missingPublicFields())->call($c->instance());
        $c = ehbOpen($member, ehbPage($member, [ehbCta('A', true), ehbCta('B')]));
        expect($missing($c))->not->toContain(__('admin.wfb.missing_body'));

        $c->call('hideBlock', 1, true);
        expect($missing($c))->toContain(__('admin.wfb.missing_body'));
    });
});

it('pastes a hidden block as a shown one where the screen can neither mark it nor show it again', function (): void {
    // the shared blocks' own screen opens on a website that has the module
    DB::connection('pgsql_admin')->table('site_modules')->insert([
        'site_id' => 1, 'module_key' => 'blocks', 'enabled' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
    app(Tenancy::class)->enter(1, function (): void {
        $member = ehbMember(['entries.view', 'entries.create', 'entries.edit.any', 'blocks.manage', 'taxonomies.manage']);
        $shared = ContentBlock::query()->create(['key' => 'chung', 'name' => 'Khối chung', 'region' => 'inline', 'status' => 'published']);
        ContentBlockTranslation::query()->create(['content_block_id' => $shared->id, 'locale' => 'vi', 'body' => ['blocks' => [ehbCta('X')]]]);
        $category = app(CreateTaxonomy::class)->handle('post_cat', null, new TaxonomyData(names: ['vi' => 'Tin tức']));
        ContentSection::query()->create(['key' => 'tin-tuc', 'label' => 'Tin tức', 'entry_type' => 'post', 'taxonomy_id' => $category->id, 'permission_prefix' => 'entries', 'sort_order' => 1]);
        ehbOpen($member, ehbPage($member, [ehbCta('A', true)]))->call('copyBlock', 0)->assertHasNoErrors();

        foreach ([
            Livewire::actingAs($member)->test(BlockEditor::class, ['ulid' => $shared->ulid]),
            Livewire::actingAs($member)->test(BandEditor::class, ['ulid' => $category->ulid, 'slot' => 'after_list']),
        ] as $screen) {
            $screen->call('pasteBlock')->assertHasNoErrors();
            expect(collect($screen->get('blocks'))->last()['props']['heading'])->toBe('A')
                ->and(ehbHidden($screen))->toBe([]);
        }
    });
});

it('names the hide button by one action that is on or off, with the board’s words as its tip', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = ehbMember();
        $html = ehbOpen($member, ehbPage($member, [ehbCta('A')]))->call('openBuilder')->html();
        expect(preg_match('~<button\b[^>]*data-pb-bar-hide[^>]*>~', $html, $button))->toBe(1)
            ->and($button[0])->toContain('aria-label="Ẩn với khách"')->toContain('title="Ẩn / hiện với khách"')->toContain('aria-pressed="false"');
    });
});

it('says in the change list which blocks are hidden, and that the text itself did not change', function (): void {
    $of = static function (array $live, array $now): array {
        $entry = (new Entry)->forceFill(['type' => 'page', 'template_override' => null, 'cover_media_id' => null, 'meta' => []]);
        $seen = (new EntryTranslation)->forceFill(['locale' => 'vi', 'status' => 'published', 'title' => 'T', 'slug' => 't', 'body' => ['blocks' => $live]]);
        $change = (new EntryDraft)->forceFill(['content' => ['locales' => ['vi' => ['title' => 'T', 'slug' => 't', 'body' => ['blocks' => $now]]], 'shared' => ['cover_media_id' => null, 'meta' => []]]]);
        $change->setRelation('entry', $entry);
        $diff = app(PendingChangeDiff::class)->between($entry, $change, collect(['vi' => $seen]), null, fn (array $ids): array => [], ['vi'], PendingChangeDiff::coverRefs([$change]));

        return collect($diff['rows'])->mapWithKeys(fn (array $row): array => [$row['label'] => [$row['seen'], $row['now']]])->all();
    };
    app(Tenancy::class)->enter(1, function () use ($of): void {
        $rows = $of([ehbCta('A'), ehbCta('B')], [ehbCta('A'), ehbCta('B', true)]);
        expect($rows)->toHaveKey('Khối đang ẩn với khách')->not->toHaveKey(__('entries.chg.f_body'))
            ->and($rows['Khối đang ẩn với khách'][0])->toBe(__('entries.chg.diff_empty'))
            ->and($rows['Khối đang ẩn với khách'][1])->toStartWith('2. ')
            ->and($of([ehbCta('A', true)], [ehbCta('A')])['Khối đang ẩn với khách'][1])->toBe(__('entries.chg.diff_empty'))
            ->and($of([ehbCta('A', true)], [ehbCta('A', true)]))->toBe([])
            ->and($of([ehbCta('A', true)], [ehbCta('A2', true)]))->toHaveKey(__('entries.chg.f_body'))->not->toHaveKey('Khối đang ẩn với khách');

        // a version's outline names the hidden block as hidden
        $lines = app(EntryBodyLines::class);
        expect(json_encode($lines->blockLines([ehbCta('A', true)]), JSON_UNESCAPED_UNICODE))->toContain('(đang ẩn với khách)')
            ->and(json_encode($lines->blockLines([ehbCta('A')]), JSON_UNESCAPED_UNICODE))->not->toContain('đang ẩn');
    });
});

it('keeps one hidden formatted text as a block when the others are deleted, so it stays hidden', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = ehbMember();
        $page = ehbPage($member, [['type' => 'richtext_html', 'props' => ['html' => '<p>Chữ đang ẩn</p>'], 'disabled' => true], ehbCta('B')]);
        $c = ehbOpen($member, $page)->call('removeBlock', 1, null, true);
        expect($c->get('prose'))->toBeFalse()->and(ehbHidden($c))->toBe([0]);
        $c->call('save')->assertHasNoErrors();
        expect(EntryTranslation::query()->where('entry_id', $page->id)->firstOrFail()->body['blocks'][0]['disabled'] ?? null)->toBeTrue()
            ->and(ehbHidden(ehbOpen($member, $page)))->toBe([0]);
    });
});
