<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Support\Builder\PageTemplateLibrary;
use App\Modules\Admin\Support\Builder\PageThumbnails;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteLocale as SiteLocaleRow;
use App\Modules\Theme\Rendering\PageFrame;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
 * The «Khung trang» a ready-made page brings: given to an empty or a replaced page, in the same change as
 * its blocks, never to one it is only added to, and never outside the rules of the frame itself. And the
 * ready-made blocks that list product categories, offered only on a website that has one.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    Storage::fake('r2');
    config(['media.storage_enforce' => false]);
    config()->set('storefront.page_frame', ['head' => PageFrame::HEADS, 'foot' => PageFrame::FOOTS]);
});

function tplFrMember(): User
{
    $user = User::factory()->create();
    grantRole($user, 'tpl-frame', ['entries.view', 'entries.create', 'entries.edit.any', 'media.view', 'media.upload']);

    return $user->fresh() ?? $user;
}

/** A draft page of the current site with $count blocks and this meta. */
function tplFrPage(int $count = 0, array $meta = [], string $slug = 'khuyen-mai'): Entry
{
    $blocks = $count === 0 ? [] : array_map(static fn (int $n): array => ['id' => "khoi-so-{$n}", 'type' => 'cta', 'props' => ['heading' => "Khối {$n}"]], range(1, $count));
    $page = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'meta' => $meta]);
    $page->translations()->create(['locale' => 'vi', 'title' => 'Khuyến mãi', 'slug' => $slug, 'status' => 'draft', 'body' => ['blocks' => $blocks]]);

    return $page->fresh() ?? $page;
}

function tplFrForm(User $user, Entry $page, array $with = [])
{
    return Livewire::actingAs($user)->test(Editor::class, ['ulid' => $page->ulid] + $with);
}

/** The frame on the form, its parts that differ from the website's. */
function tplFrOwn(mixed $form): array
{
    return array_diff_assoc($form->get('pageFrame'), ['head' => 'site', 'foot' => 'site', 'toc' => false, 'side' => 'none', 'side_from' => 'group']);
}

it('gives an empty page the frame of its template, and saves it', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $page = tplFrPage();
        $form = tplFrForm(tplFrMember(), $page)
            ->call('applyPageTemplate', 'template:landing')->assertHasNoErrors()
            // nothing was asked on an empty page, so the message says that the frame changed, and for which languages
            ->assertDispatched('bs-toast', fn (string $name, array $params): bool => str_contains($params['text'], 'khung trang đổi sang “')
                && str_contains($params['text'], 'cho mọi ngôn ngữ của trang này'));

        expect(tplFrOwn($form))->toBe(['head' => 'mini', 'foot' => 'mini']);
        $form->call('save')->assertHasNoErrors();
        expect($page->fresh()->meta['frame'])->toEqual(['head' => 'mini', 'foot' => 'mini']);
    });
});

it('leaves out a header or a footer the website does not draw yet, and never names it', function (): void {
    config()->set('storefront.page_frame', ['head' => ['site', 'none'], 'foot' => ['site', 'none']]);
    $library = app(PageTemplateLibrary::class);

    expect($library->template('template:landing')['frame'])->toBeNull()
        ->and($library->template('template:links')['frame'])->toMatchArray(['head' => 'none', 'foot' => 'none']);
    app(Tenancy::class)->enter(1, function (): void {
        $page = tplFrPage();
        $form = tplFrForm(tplFrMember(), $page)->call('openBuilder')
            ->assertDontSee(__('entries.tpl.frame_badge', ['name' => __('entries.fr.p_ads')]))
            ->assertSee(__('entries.tpl.frame_badge', ['name' => __('entries.fr.p_blank')]))
            ->call('applyPageTemplate', 'template:landing')->assertHasNoErrors()->call('save')->assertHasNoErrors();

        expect(tplFrOwn($form))->toBe([])->and($page->fresh()->meta['frame'] ?? null)->toBeNull();
    });
});

it('says in the question that a replacement changes the frame, changes it only when replaced, and one undo takes both back', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $form = tplFrForm(tplFrMember(), tplFrPage(2));
        $version = $form->get('layoutVersion');
        $before = $form->get('blocks');
        $frame = $form->get('pageFrame');

        $form->call('applyPageTemplate', 'template:links')->assertReturned(fn (mixed $r): bool => str_contains($r['ask']['frame'] ?? '', __('entries.fr.p_site'))
            && str_contains($r['ask']['frame'], __('entries.fr.p_blank')));
        expect($form->get('pageFrame'))->toBe($frame);

        $form->call('applyPageTemplate', 'template:links', 'replace', $version)
            ->assertDispatched('bs-toast', fn (string $name, array $params): bool => str_contains($params['text'], __('entries.tpl.replaced_frame', ['n' => 2, 'name' => app(PageTemplateLibrary::class)->template('template:links')['label']]))
                && str_contains($params['text'], __('entries.tpl.take_back')));
        expect(tplFrOwn($form))->toBe(['head' => 'none', 'foot' => 'none'])
            ->and($form->get('layoutVersion'))->toBe($version + 1);

        $form->call('restoreLayout', json_encode($before), $version + 1, json_encode($frame))->assertReturned($version + 2);
        expect($form->get('pageFrame'))->toBe($frame)
            ->and(array_column($form->get('blocks'), 'id'))->toBe(['khoi-so-1', 'khoi-so-2']);
    });
});

it('keeps the frame when the template is added at the end, or brings none', function (string $key, string $mode): void {
    app(Tenancy::class)->enter(1, function () use ($key, $mode): void {
        $form = tplFrForm(tplFrMember(), tplFrPage(1, ['frame' => ['toc' => true]]));
        if ($key === 'template:about-page') {
            $form->call('applyPageTemplate', $key)->assertReturned(fn (mixed $r): bool => ! isset($r['ask']['frame']));
        }
        $form->call('applyPageTemplate', $key, $mode, $form->get('layoutVersion'))
            ->assertHasNoErrors()
            ->assertDispatched('bs-toast', fn (string $name, array $params): bool => ! str_contains($params['text'], 'khung trang của mẫu')
                && str_contains($params['text'], __('entries.tpl.frame_kept')) === ($mode === 'append'));
        expect(tplFrOwn($form))->toBe(['toc' => true]);
    });
})->with([
    'added' => ['template:links', 'append'],
    'a template without a frame' => ['template:about-page', 'replace'],
]);

it('names no contents bar in the question on a legal page that still stores one', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $page = tplFrPage(2, ['frame' => ['toc' => true]]);
        $page->forceFill(['page_kind' => 'legal'])->save();
        $form = tplFrForm(tplFrMember(), $page->fresh());
        $asked = $form->instance()->applyPageTemplate('template:landing')['ask']['frame'];

        expect($asked)->toContain('đổi khung từ')->not->toContain('ục lục');
    });
});

it('keeps the Home page\'s footer under a template that has none', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $form = tplFrForm(tplFrMember(), tplFrPage(slug: 'home'))
            ->call('applyPageTemplate', 'template:links')->assertHasNoErrors();

        expect(tplFrOwn($form))->toBe(['head' => 'none']);

        // it has that frame now: nothing is said to change
        $form->call('applyPageTemplate', 'template:links')->assertReturned(fn (mixed $r): bool => isset($r['ask']) && ! isset($r['ask']['frame']));
    });
});

it('leaves the frame alone in another language, and says nothing of it', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        SiteLocaleRow::query()->updateOrCreate(['locale' => 'en'], ['is_default' => false, 'enabled' => true, 'is_public' => true]);
        app(SiteLocale::class)->forget();
        $page = tplFrPage(meta: ['frame' => ['toc' => true]]);
        $page->translations()->create(['locale' => 'en', 'title' => 'Sale', 'slug' => 'sale', 'status' => 'draft', 'body' => ['blocks' => [['id' => 'en-block-one', 'type' => 'cta', 'props' => ['heading' => 'Call']]]]]);
        $form = tplFrForm(tplFrMember(), $page, ['locale' => 'en']);

        $form->call('applyPageTemplate', 'template:links')->assertReturned(fn (mixed $r): bool => isset($r['ask']) && ! isset($r['ask']['frame']));
        $form->call('applyPageTemplate', 'template:links', 'replace', $form->get('layoutVersion'))
            ->assertHasNoErrors()
            ->assertNotDispatched('bs-toast', stay: true)
            ->assertDispatched('bs-toast', fn (string $name, array $params): bool => ! str_contains($params['text'], 'khung trang của mẫu'));
        expect(tplFrOwn($form))->toBe(['toc' => true]);
    });
});

it('offers the blocks that list product categories only once the website has one', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $keys = app(PageTemplateLibrary::class)->presetsReadingCategories();
        expect($keys)->toBe(['preset:hero-cats', 'preset:hero-cats-ads', 'preset:pcat']);

        $member = tplFrMember();
        $form = tplFrForm($member, tplFrPage())->call('openBuilder');
        foreach ($keys as $key) {
            $form->assertDontSeeHtml('data-ins-preset="'.$key.'"');
        }
        // the other blocks, and a template that holds such a block, stay
        $form->assertSeeHtml('data-ins-preset="preset:products"')->assertSeeHtml('data-tpl="template:shop-home-cats"');
        // asked for directly, such a block still goes in
        $form->call('insertBlockPreset', 'preset:pcat')->assertHasNoErrors()->assertReturned(['at' => 0]);

        Taxonomy::query()->create(['vocabulary' => 'product_cat', 'position' => 0])->translations()->create(['locale' => 'vi', 'name' => 'Khuôn', 'slug' => 'khuon']);
        $form = tplFrForm($member, tplFrPage(slug: 'trang-hai'))->call('openBuilder');
        foreach ($keys as $key) {
            $form->assertSeeHtml('data-ins-preset="'.$key.'"');
        }
    });
});

it('draws both dialogs with their chips, the frame a template brings, and only the outline of each picture', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $html = tplFrForm(tplFrMember(), tplFrPage())->call('openBuilder')
            // a chip ends the search, which looks through everything whatever chip is pressed
            ->assertSeeHtml('x-on:click="q = \'\'; chip = ')
            ->assertSee(__('entries.tpl.chip_hot'))->assertSee(__('entries.tpl.quick'))->assertSee(__('entries.ins.chip_blank'))
            ->assertSee(__('entries.tpl.frame_badge', ['name' => __('entries.fr.p_ads')]))
            ->assertSeeHtml('data-ready-open')
            ->assertSeeHtml('data-tpl-ask-frame')
            ->html();

        // no picture is drawn on the server: the browser draws them when a dialog opens
        expect($html)->not->toContain('data:image/svg')->toContain('x-bind:style="pic(');
    });

    expect(PageThumbnails::outline([
        ['type' => 'hero_slider', 'props' => ['heading' => 'Một', 'cat_from' => 'none', 'slides' => [[], []]]],
        ['type' => 'features', 'props' => ['heading' => 'Hai', 'items' => [[], [], []], 'variant' => 'top-rule']],
    ]))->toBe([['hero_slider', ['heading' => 1]], ['features', ['heading' => 1, 'items' => 3, 'variant' => 'top-rule']]]);
});
