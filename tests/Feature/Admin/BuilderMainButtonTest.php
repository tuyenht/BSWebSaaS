<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Support\Builder\OutlineParts;
use App\Modules\Admin\Support\Builder\PreflightPanel;
use App\Modules\Cms\Actions\PublishEntry;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Theme\Components\ComponentRegistry;
use App\Modules\Workflow\Actions\InstantiateWorkflow;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * The page builder's main button and the parts under a block in «Bố cục». The button is the editor's own
 * main button: its words, its action and who may use it are the editor's for each state of the content; the
 * builder only presses it and stays open (admin-builder-main.js).
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
});

/**
 * A member of the site with this role; called outside any site context, which it enters itself.
 *
 * @param  list<string>  $can
 */
function bmbMember(string $role, array $can): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, $role, ['entries.view', 'entries.create', 'entries.edit.any', ...$can]));

    return $user->fresh() ?? $user;
}

/** @param  list<array{type: string, props: array<string, mixed>}>  $blocks */
function bmbPage(User $by, array $blocks, bool $live = false): Entry
{
    $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $by->id, 'meta' => []]);
    $entry->translations()->create(['locale' => 'vi', 'title' => 'Giới thiệu', 'slug' => 'gioi-thieu-'.$entry->id, 'status' => 'draft', 'body' => ['blocks' => $blocks]]);
    if ($live) {
        app(PublishEntry::class)->handle($entry->fresh() ?? $entry, 'vi', $by);
    }

    return $entry->fresh() ?? $entry;
}

function bmbOpen(User $as, Entry $entry): Testable
{
    return Livewire::actingAs($as)->test(Editor::class, ['ulid' => $entry->ulid])->call('openBuilder')->assertSet('builderOpen', true);
}

/** @return array{0: string|null, 1: string|null, 2: bool|null}  the button's words, its action, whether it puts the page live */
function bmbMain(Testable $c): array
{
    $main = $c->viewData('builder')['main'];

    return [$main['label'] ?? null, $main['action'] ?? null, $main['live'] ?? null];
}

it('is the one filled button of the builder’s top: «Lưu & thu nhỏ» beside it is outlined', function (): void {
    $publisher = bmbMember('bmb-one-main', ['entries.publish']);

    app(Tenancy::class)->enter(1, function () use ($publisher): void {
        $html = bmbOpen($publisher, bmbPage($publisher, [['type' => 'hero', 'props' => ['heading' => 'Chào']]]))->html();
        $top = substr($html, (int) strpos($html, 'class="pb-ctx"'), (int) strpos($html, 'id="pb-menu"') - (int) strpos($html, 'class="pb-ctx"'));

        expect(substr_count($top, 'pb-main-b'))->toBe(1)
            ->and(preg_match('~<button type="button" class="pb-ib" [^>]*data-pb-save-shrink~', $top))->toBe(1)
            ->and($top)->not->toContain('bg-admin-primary');
    });
});

it('keeps «Lưu & thu nhỏ» for a phone as the first item of «⋯», says «Đang lưu…» in both places, and reads the head’s hidden sentences', function (): void {
    $publisher = bmbMember('bmb-phone-head', ['entries.publish']);

    app(Tenancy::class)->enter(1, function () use ($publisher): void {
        $html = bmbOpen($publisher, bmbPage($publisher, [['type' => 'hero', 'props' => ['heading' => 'Chào']]]))->html();
        $bar = substr($html, (int) strpos($html, 'class="pb-ctx"'), (int) strpos($html, 'id="pb-h1"') - (int) strpos($html, 'class="pb-ctx"'));
        $menu = substr($html, (int) strpos($html, 'id="pb-menu"'), (int) strpos($html, 'data-pb-code-open') - (int) strpos($html, 'id="pb-menu"'));

        // the bar: the whole sentence for screen readers, the page's name alone to be seen on a phone
        expect($bar)->toContain('<span class="pb-ctx__l">'.e(__('entries.pb.ctx', ['unit' => 'trang', 'name' => 'Giới thiệu'])).'</span>')
            ->toContain('<span class="pb-ctx__s" aria-hidden="true">Giới thiệu</span>')
            ->toContain(__('admin.savebar.saving'));
        // «⋯»: the save first, a line under it, then the rest
        expect($menu)->toContain('data-pb-menu-save', e(__('entries.pb.save_shrink')), __('admin.savebar.saving'), 'pb-menu__sep--svr')
            ->and(strpos($menu, 'data-pb-menu-save'))->toBeLessThan(strpos($menu, 'pb-menu__sep--svr'))
            ->and(strpos($menu, 'pb-menu__sep--svr'))->toBeLessThan(strpos($menu, 'pb-menu__view'));
        // the one title, where the focus starts, stands between the two bars: the next Tab is the second one's first button
        $head = substr($html, (int) strpos($html, 'class="pb-ctx"'), (int) strpos($html, 'id="pb-menu"') - (int) strpos($html, 'class="pb-ctx"'));
        expect(substr_count($head, '<h1'))->toBe(1)
            ->and($head)->toMatch('~<h1 class="pb-vh" id="pb-h1" tabindex="-1" x-ref="h1fo">[^<]+</h1>\s*<p class="pb-vh">[^<]+</p>\s*<div class="pb-tb">~');
        expect($html)->toContain('<p class="pb-vh">'.e(__('entries.pb.sub')).'</p>')
            ->toContain('x-bind:title="stText"')
            ->toContain('data-saved="'.e(__('entries.pb.sv_saved')).'"', 'pb-status__i--error', 'pb-status__i--offline');
    });
});

it('is the editor’s main button in each state of the content, and its save where it has no other', function (): void {
    $publisher = bmbMember('bmb-publisher', ['entries.publish']);
    $sender = bmbMember('bmb-sender', ['entries.submit']);
    $writer = bmbMember('bmb-writer', []);

    app(Tenancy::class)->enter(1, function () use ($publisher, $sender, $writer): void {
        $blocks = [['type' => 'cta', 'props' => ['heading' => 'Một']]];
        $draft = bmbPage($publisher, $blocks);
        $live = bmbPage($publisher, $blocks, live: true);

        expect(bmbMain(bmbOpen($publisher, $draft)))->toBe([__('entries.publish'), 'publish', true])
            ->and(bmbMain(bmbOpen($sender, $draft)))->toBe([__('entries.ed.submit'), 'publish', false])
            ->and(bmbMain(bmbOpen($writer, $draft)))->toBe([__('entries.save_draft'), 'save', false])
            ->and(bmbMain(bmbOpen($publisher, $live)))->toBe([__('entries.ed.update'), 'publish', true])
            ->and(bmbMain(bmbOpen($writer, $live))[1])->not->toBe('publish');

        foreach (['pending' => $sender, 'private' => $publisher, 'archived' => $publisher] as $status => $who) {
            $entry = bmbPage($publisher, $blocks);
            $entry->forceFill(['status' => $status])->save();
            // «Riêng tư» is a state of the whole page, never of one language
            $entry->translations()->update(['status' => $status === 'private' ? 'draft' : $status]);
            expect(bmbMain(bmbOpen($who, $entry)))->toBe([$status === 'pending' ? __('entries.ed.save_plain') : __('entries.ed.update'), 'save', false], $status);
        }

        // never other words or another action than the editor's own bar
        foreach ([[$publisher, $draft], [$sender, $draft], [$writer, $draft], [$publisher, $live], [$writer, $live]] as [$who, $entry]) {
            $c = bmbOpen($who, $entry);
            $bar = $c->viewData('actions');
            expect(bmbMain($c)[0])->toBe($bar['primary'] ?? $bar['secondary'])
                ->and(bmbMain($c)[1])->toBe($bar['primary'] !== null ? $bar['primaryAction'] : 'save');
            $c->assertSeeHtml('data-pb-main="'.bmbMain($c)[1].'"')->assertSeeHtml('data-pb-label="'.e(bmbMain($c)[0]).'"');
        }
    });
});

it('only saves where an approval workflow moves the content', function (): void {
    $publisher = bmbMember('bmb-publisher', ['entries.publish', 'entries.submit', 'entries.review', 'entries.approve']);

    app(Tenancy::class)->enter(1, function () use ($publisher): void {
        $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
        $category->translations()->create(['locale' => 'vi', 'name' => 'Tin tức', 'slug' => 'tin-tuc']);
        ContentSection::query()->create(['key' => 'posts', 'label' => 'Tin tức', 'entry_type' => 'post', 'taxonomy_id' => $category->id, 'permission_prefix' => 'entries', 'sort_order' => 1]);
        $draft = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'author_id' => $publisher->id]);
        $draft->translations()->create(['locale' => 'vi', 'title' => 'Bài', 'slug' => 'bai', 'status' => 'draft', 'body' => ['blocks' => [['type' => 'cta', 'props' => ['heading' => 'Một']]]]]);
        $draft->assignCategories([$category->id]);
        app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);

        $c = bmbOpen($publisher, $draft);
        expect($c->viewData('workflow'))->not->toBeNull()
            ->and(bmbMain($c))->toBe([__('entries.save_draft'), 'save', false]);
        $c->assertSeeHtml('data-pb-ask="0"');
    });
});

it('publishes from the builder and stays in it, the steps of «Hoàn tác» kept', function (): void {
    $publisher = bmbMember('bmb-publisher', ['entries.publish']);

    app(Tenancy::class)->enter(1, function () use ($publisher): void {
        $live = bmbPage($publisher, [['type' => 'cta', 'props' => ['heading' => 'Một']]], live: true);
        $c = bmbOpen($publisher, $live);
        $epoch = $c->get('layoutEpoch');
        $c->set('blocks.0.props.heading', 'Hai')->call('publish')
            ->assertHasNoErrors()
            ->assertSet('builderOpen', true)
            ->assertSet('layoutEpoch', $epoch)
            ->assertSeeHtml('data-pb-changes="0"');

        expect($live->translations()->first()?->body['blocks'][0]['props']['heading'])->toBe('Hai');
    });
});

it('refuses the publication of a member who may not, whatever the button says', function (): void {
    $publisher = bmbMember('bmb-publisher', ['entries.publish']);
    $writer = bmbMember('bmb-writer', []);

    app(Tenancy::class)->enter(1, function () use ($publisher, $writer): void {
        $draft = bmbPage($publisher, [['type' => 'cta', 'props' => ['heading' => 'Một']]]);
        bmbOpen($writer, $draft)->call('publish');
        expect($draft->fresh()?->status)->not->toBe('published');
    });
});

it('says that errors do not stop the publication where the website does not stop at them', function (): void {
    config(['cms.publish_check.enforce' => false]);
    $publisher = bmbMember('bmb-publisher', ['entries.publish']);

    app(Tenancy::class)->enter(1, function () use ($publisher): void {
        // a placeholder left in is an error, the ready-made hours an item to look at
        $draft = bmbPage($publisher, [['type' => 'cta', 'props' => ['heading' => '10:30 – 14:00', 'text' => 'Gọi [Mã số doanh nghiệp]']]]);
        bmbOpen($publisher, $draft)->assertSeeHtml('data-pb-soft="1"')->assertSeeHtml('data-pb-fault="1"')
            ->assertSeeHtml('data-pb-parts="1 lỗi · 1 mục nên xem"')
            ->assertSee(__('entries.pb.arm_note_err', ['what' => 'còn lỗi và mục nên xem', 'button' => __('entries.publish')]));
    });

    // an error in the other language alone: the message carries the error's icon, the setting is not spoken of
    DB::connection('pgsql_admin')->table('site_locales')->insert(['site_id' => 1, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    app(Tenancy::class)->enter(1, function () use ($publisher): void {
        $draft = bmbPage($publisher, [['type' => 'cta', 'props' => ['heading' => 'Một']]]);
        $draft->translations()->create(['locale' => 'en', 'title' => 'About', 'slug' => 'about-'.$draft->id, 'status' => 'draft', 'body' => ['blocks' => [['type' => 'cta', 'props' => ['heading' => 'One', 'text' => 'Call [Mã số doanh nghiệp]']]]]]);
        bmbOpen($publisher, $draft)->assertSeeHtml('data-pb-soft="0"')->assertSeeHtml('data-pb-fault="1"');
    });

    $item = fn (string $level, string $locale): array => ['level' => $level, 'locale' => $locale, 'index' => 0, 'text' => 'x', 'code' => 'x', 'block' => null];
    $only = PreflightPanel::view([$item('err', 'vi')], 'vi', [], false);
    expect([$only['named'], $only['what'], $only['soft']])->toBe(['1 lỗi', 'còn lỗi', true]);
    // an error of another language stops nothing here, and is no word about the website's setting where it is on
    $other = PreflightPanel::view([$item('err', 'en')], 'vi', [], true);
    expect([$other['named'], $other['soft']])->toBe(['1 lỗi', false]);
});

it('names the items to look at before it publishes, and none where the press publishes nothing', function (): void {
    config(['cms.publish_check.enforce' => true]);
    $publisher = bmbMember('bmb-publisher', ['entries.publish']);
    $sender = bmbMember('bmb-sender', ['entries.submit']);

    app(Tenancy::class)->enter(1, function () use ($publisher, $sender): void {
        // the wording a ready-made page comes with is an item to look at
        $draft = bmbPage($publisher, [['type' => 'cta', 'props' => ['heading' => '10:30 – 14:00']]]);
        bmbOpen($publisher, $draft)->assertSeeHtml('data-pf="warn"')->assertSeeHtml('data-pb-ask="1"')
            ->assertSeeHtml('data-pb-parts="1 mục nên xem"')->assertSeeHtml('data-pb-print="')->assertDontSeeHtml('data-pb-print=""')
            ->assertSeeHtml('id="pb-pf-arm"')
            ->assertSeeHtml('id="pb-pf-held"')
            // the button is described by the sentence that holds, and tells the time what is on it
            ->assertSeeHtml("armed ? (paused ? 'pb-pf-held' : 'pb-pf-arm') : null")
            ->assertSeeHtml("x-on:pointerenter=\"hold('pointer', true)\"")
            ->assertSeeHtml("x-on:pointerleave=\"hold('pointer', false)\"")
            ->assertSeeHtml("x-on:focus=\"hold('focus', \$el.matches(':focus-visible'))\"")
            ->assertSeeHtml("x-on:blur=\"hold('focus', false)\"")
            ->assertSeeHtml('data-pb-soft="0"')->assertSeeHtml('data-pb-fault="0"')
            ->assertSee(__('entries.pb.arm_note', ['what' => 'còn mục nên xem', 'button' => __('entries.publish')]))
            ->assertSee(__('entries.pb.arm_held', ['what' => 'còn mục nên xem']))
            ->assertDontSee('Website chưa bật chặn đăng khi có lỗi. Giờ');
        bmbOpen($sender, $draft)->assertSeeHtml('data-pb-ask="0"')->assertDontSeeHtml('id="pb-pf-arm"');
    });

    $item = fn (string $level, string $locale): array => ['level' => $level, 'locale' => $locale, 'index' => 0, 'text' => 'x'];
    expect(PreflightPanel::toAsk([], 'vi', true))->toBe(0)
        ->and(PreflightPanel::toAsk([$item('warn', 'vi'), $item('warn', 'en')], 'vi', true))->toBe(2)
        // an error of this language stops it: the editor says so, nothing to agree to
        ->and(PreflightPanel::toAsk([$item('warn', 'vi'), $item('err', 'vi')], 'vi', true))->toBe(0)
        ->and(PreflightPanel::toAsk([$item('warn', 'vi'), $item('err', 'en')], 'vi', true))->toBe(2)
        // where errors stop nothing they are named too, alone or with others
        ->and(PreflightPanel::toAsk([$item('warn', 'vi'), $item('err', 'vi')], 'vi', false))->toBe(2)
        ->and(PreflightPanel::toAsk([$item('err', 'vi')], 'vi', false))->toBe(1)
        ->and(PreflightPanel::view([$item('err', 'vi'), $item('warn', 'vi')], 'vi', [])['parts'])->toBe('1 lỗi phải sửa · 1 mục nên xem');
});

it('lists a block’s parts under its row, each naming its block, a list with its count', function (): void {
    $member = bmbMember('bmb-writer', []);
    $registry = app(ComponentRegistry::class);
    $faq = ['type' => 'faq', 'props' => ['heading' => 'Hỏi đáp', 'items' => [['q' => 'A', 'a' => 'B'], ['q' => 'C', 'a' => 'D']]]];

    expect(array_column(OutlineParts::of($faq, $registry->schemaFor('faq')), 'label', 'prop'))->toBe(['heading' => 'Tiêu đề', 'items' => 'Danh sách mục (2)'])
        ->and(OutlineParts::of(['type' => 'x', 'props' => []], ['cta_label' => ['type' => 'text'], 'image_url' => ['type' => 'image'], 'limit' => ['type' => 'int']]))->toBe([]);

    app(Tenancy::class)->enter(1, function () use ($member, $faq): void {
        $html = bmbOpen($member, bmbPage($member, [$faq]))->html();
        expect($html)->toContain('data-pb-part="0.items"')
            ->toContain('data-pb-part="0.heading"')
            ->toMatch('/aria-label="Danh sách mục \(2\), khối [^"]+"/u')
            // the field the part opens is in the panel under the name the browser looks for
            ->toContain('wire:key="list-0-items"');
    });
});
