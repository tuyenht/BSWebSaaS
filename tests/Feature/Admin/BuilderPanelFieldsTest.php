<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Support\Builder\FieldGroups;
use App\Modules\Admin\Support\Builder\LookRows;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Theme\Components\ComponentRegistry;
use Illuminate\Support\Facades\View;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * What the fields of the page builder's right panel say and where they stand: a contact number without
 * its scheme, a button's words before what it does, the note on an older address only when it
 * matched nothing, a list group named after its list, the looks of a title band on «Trình bày».
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
});

/** @param  list<array{type: string, props: array<string, mixed>}>  $blocks */
function bpfOpen(array $blocks): Testable
{
    $user = User::factory()->create();
    grantRole($user, 'bpf-editor', ['entries.view', 'entries.create', 'entries.edit.any']);
    $user = $user->fresh() ?? $user;
    $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $user->id, 'meta' => []]);
    $entry->translations()->create(['locale' => 'vi', 'title' => 'Trang', 'slug' => 'trang', 'status' => 'draft', 'body' => ['blocks' => $blocks]]);

    return Livewire::actingAs($user)->test(Editor::class, ['ulid' => $entry->ulid, 'locale' => 'vi'])->call('openBuilder')->assertSet('builderOpen', true);
}

it('prints a number and an address saved with their scheme as a right link and the bare text', function (string $variant): void {
    $html = View::make('theme::sections.contact', ['props' => [
        'variant' => $variant, 'phone' => 'tel:0900000000', 'email' => 'mailto:info@example.com',
    ]])->render();

    expect($html)->toContain('href="tel:0900000000"')->toContain('>0900000000</a>')
        ->toContain('href="mailto:info@example.com"')->toContain('>info@example.com</a>')
        ->not->toContain('mailto:mailto:')->not->toContain('>tel:')->not->toContain('>mailto:');
})->with(['list', 'cards']);

it('prints a bare email without its subject, which stays in the link', function (string $variant): void {
    $html = View::make('theme::sections.contact', ['props' => ['variant' => $variant, 'email' => 'info@example.com?subject=Hello']])->render();

    expect($html)->toContain('href="mailto:info@example.com?subject=Hello"')->toContain('>info@example.com</a>');
})->with(['list', 'cards']);

it('dials the first of two numbers and prints the field as typed', function (string $typed, string $dialled): void {
    foreach (['list', 'cards'] as $variant) {
        $html = View::make('theme::sections.contact', ['props' => ['variant' => $variant, 'phone' => $typed]])->render();

        expect($html)->toContain('href="tel:'.$dialled.'">'.e($typed).'</a>');
    }
})->with([
    'two numbers' => ['0915668383 - 0912345678, gọi giờ hành chính', '0915668383'],
    'one number' => ['+84 - 915 668 383', '+84915668383'],
]);

it('keeps no scheme in a contact sample of the page templates', function (): void {
    foreach (['templates.json', 'block-presets.json'] as $file) {
        $raw = (string) file_get_contents(base_path('database/page-templates/'.$file));
        expect($raw)->not->toMatch('/"(phone|email)": "(tel|mailto):/');
    }
});

it('draws a button with neither words nor a link as its words only', function (string $type, string $button): void {
    app(Tenancy::class)->enter(1, function () use ($type, $button): void {
        $shown = '/<div wire:key="worded-0-props-'.$button.'_url"/';
        $hidden = '/<div wire:key="worded-0-props-'.$button.'_url"[^\n]*style="display: none">/';
        $of = static fn (array $props): string => bpfOpen([['type' => $type, 'props' => ['heading' => 'A'] + $props]])->html();

        expect($of([]))->toMatch($hidden)
            ->and($of([$button.'_url_do' => ['k' => 'url', 'url' => '', 'blank' => true]]))->toMatch($hidden)
            ->and($of([$button.'_label' => 'Gọi']))->toMatch($shown)->not->toMatch($hidden)
            ->and($of([$button.'_url_do' => ['k' => 'anchor', 'anchor' => 'a']]))->toMatch($shown)->not->toMatch($hidden);
    });
})->with([
    'the first button' => ['hero', 'cta'],
    'the second button' => ['hero', 'cta2'],
    'a list\'s «Xem tất cả»' => ['entry_grid', 'view_all'],
]);

it('says an older address was sorted only when it matched nothing and nothing else says so', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $page = Entry::query()->create(['type' => 'page', 'status' => 'published', 'published_at' => now()]);
        $page->translations()->create(['locale' => 'vi', 'title' => 'Liên hệ', 'slug' => 'lien-he', 'status' => 'published', 'body' => ['blocks' => []]]);
        SiteRoute::query()->create(['locale' => 'vi', 'path' => '/lien-he', 'entry_id' => $page->id]);
        $note = static fn (string $url): bool => str_contains(bpfOpen([['type' => 'cta', 'props' => ['button_label' => 'Bấm', 'button_url' => $url]]])->html(), 'btn-act__mig-ic');

        foreach (['/khong-co', '/lien-he', 'https://example.com/a', 'tel:0901234567', 'mailto:a@example.com'] as $known) {
            expect($note($known))->toBeFalse($known);
        }
        foreach (['lien-he', 'tel:abc'] as $unknown) {
            expect($note($unknown))->toBeTrue($unknown);
        }
    });
});

it('names a list group after its one list, and «Danh sách» when there are two', function (string $type, array $props, string $label): void {
    $schema = app(ComponentRegistry::class)->schemaFor($type);
    $labels = array_column(FieldGroups::build(['type' => $type, 'props' => $props], $schema, 'vi'), 'label', 'key');

    expect($labels['list'] ?? null)->toBe($label);
})->with([
    'faq' => ['faq', [], 'Các câu hỏi'],
    'partners' => ['partners', [], 'Các logo'],
    'slides' => ['hero_slider', [], 'Các ảnh trượt'],
    'plans' => ['pricing', [], 'Các gói giá'],
    'steps' => ['process', [], 'Các bước'],
    'figures' => ['stats', [], 'Các số liệu'],
    'team' => ['team', [], 'Các thành viên'],
    'two lists' => ['about', [], 'Danh sách'],
]);

it('does not print the list group\'s name again under it', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $html = bpfOpen([['type' => 'faq', 'props' => ['heading' => 'Hỏi', 'items' => [['q' => 'A', 'a' => 'B']]]]])->html();

        expect($html)->toMatch('/<legend class="[^"]*\bsr-only\b[^"]*">Các câu hỏi<\/legend>/');
    });
});

it('puts the wording a page has a default for in «Tùy chọn thêm», with that wording as the hint of an empty box', function (): void {
    foreach (['address_label', 'phone_label', 'email_label', 'zalo_label', 'link_label', 'count_label', 'empty_text'] as $prop) {
        expect(FieldGroups::of('contact', $prop, ['type' => 'text']))->toBe('more', $prop);
    }
    app(Tenancy::class)->enter(1, function (): void {
        bpfOpen([['type' => 'contact', 'props' => ['variant' => 'cards']]])
            ->assertSeeHtml('wire:model="blocks.0.props.phone_label" placeholder="'.__('storefront.contact_phone').'"')
            ->assertSeeHtml('wire:model="blocks.0.props.zalo_label" placeholder="'.__('storefront.contact_zalo_cta').'"');
    });
});

it('words an empty box only for a look that prints that wording', function (): void {
    $of = static fn (string $type, string $prop, string $variant): ?string => FieldGroups::placeholder(['type' => $type, 'props' => ['variant' => $variant]], $prop, 'vi');

    foreach (['address_label', 'phone_label', 'email_label'] as $prop) {
        expect($of('contact', $prop, 'list'))->toBeNull($prop)
            ->and($of('contact', $prop, 'cards'))->not->toBeNull($prop);
    }
    expect($of('entry_grid', 'empty_text', 'list'))->toBeNull()
        ->and($of('entry_grid', 'empty_text', 'job'))->toBe(__('storefront.no_jobs'));
});

it('judges a contact field by an effect of its own', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        bpfOpen([['type' => 'contact', 'props' => []]])->assertSeeHtml('x-effect="shown()"');
    });
});

it('asks a product grid its source first, then what narrows it, in what order and how many', function (): void {
    $schema = app(ComponentRegistry::class)->schemaFor('product_grid');
    $members = array_column(FieldGroups::build(['type' => 'product_grid', 'props' => []], $schema, 'vi'), 'places', 'key');

    expect($members['src'])->toBe(['source', 'taxonomy_key', 'product_keys', 'featured_only', 'on_sale_only', 'out_of_stock', 'sort', 'limit', 'offset']);
});

it('shows what the page draws as chosen on a list saved before its settings, without writing it', function (string $type, array $look, array $drawn): void {
    $schema = app(ComponentRegistry::class)->schemaFor($type);
    $now = static fn (array $props): array => array_column(LookRows::display($type, $schema, $props), 'now', 'prop');
    $old = $look + ['view_all_label' => 'Xem', 'view_all_url' => '/a'];

    expect($now($old))->toBe($drawn)
        // a block that has the group and nothing else saved
        ->and($now(['layout' => 'auto'] + $old))->toMatchArray(['layout' => 'auto', 'columns' => 'auto', 'mobile' => 'auto', 'view_all' => 'auto']);

    app(Tenancy::class)->enter(1, function () use ($type, $look): void {
        $c = bpfOpen([['type' => $type, 'props' => $look + ['heading' => 'Danh sách']]]);
        expect($c->get('blocks.0.props'))->toEqual($look + ['heading' => 'Danh sách']);
        // pressing the chosen one saves it
        $c->call('setBlockChoice', 0, 'layout', 'grid');
        expect($c->get('blocks.0.props.layout'))->toBe('grid');
    });
})->with([
    'products' => ['product_grid', [], ['layout' => 'grid', 'columns' => '3', 'mobile' => 'one', 'view_all' => 'hide']],
    'news' => ['entry_grid', ['variant' => 'news-cards'], ['layout' => 'grid', 'columns' => '4', 'mobile' => 'one', 'view_all' => 'show']],
]);

it('says on every colour set that it reads well, with colours that do', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $c = bpfOpen([['type' => 'cta', 'props' => []]]);
        $sets = $c->viewData('schemeColours');

        expect(array_column($sets, 'readable'))->each->toBeTrue()
            ->and(substr_count($c->html(), 'block-look__read text-success-text'))->toBe(count($sets));
        $c->assertDontSeeHtml('block-look__read text-text');
    });
});

it('draws a title band\'s darkness, pattern and mark on «Trình bày»', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $html = bpfOpen([['type' => 'page_header', 'props' => ['title' => 'A', 'overlay' => 70]]])->html();
        $look = (int) strpos($html, 'id="pb-ipane-look-0"');
        $content = substr($html, (int) strpos($html, 'id="pb-ipane-content-0"'), $look - (int) strpos($html, 'id="pb-ipane-content-0"'));

        foreach (['overlay', 'pattern', 'mark'] as $prop) {
            expect($content)->not->toContain('blocks.0.props.'.$prop);
        }
        expect(substr($html, $look))->not->toContain('wire:model="blocks.0.props.overlay"')
            ->toMatch('/setBlockChoice\(0, \'overlay\', \'70\'\)" aria-pressed="true">70%/')
            ->toMatch('/setBlockChoice\(0, \'overlay\', \'60\'\)" aria-pressed="false">60%/')
            ->toContain(Cast::string(__('entries.pb.overlay_note')))
            ->toContain("setBlockChoice(0, 'pattern', 'on')")
            ->toContain("setBlockChoice(0, 'mark', 'check')")
            ->toContain(Cast::string(__('entries.look_overlay')))
            ->not->toContain(Cast::string(__('entries.pb.choice_unlisted')));
    });
});

it('turns an older list\'s settings on with the choice its block already held', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        // without a layout the saved «4» draws nothing, so pressing it is a change
        bpfOpen([['type' => 'product_grid', 'props' => ['columns' => '4']]])
            ->call('setBlockChoice', 0, 'columns', '4')
            ->assertSet('blocks.0.props.layout', 'grid')->assertSet('blocks.0.props.columns', '4');
    });
});

it('keeps a title band\'s darkness as a number, in the steps offered', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        // none saved: the page draws 60; a step is saved as a number, anything else changes nothing
        bpfOpen([['type' => 'page_header', 'props' => ['title' => 'A']]])
            ->assertSeeHtml('setBlockChoice(0, \'overlay\', \'60\')" aria-pressed="true"')
            ->call('setBlockChoice', 0, 'overlay', '80')->assertSet('blocks.0.props.overlay', 80)
            ->assertSeeHtml('setBlockChoice(0, \'overlay\', \'80\')" aria-pressed="true"')
            ->call('setBlockChoice', 0, 'overlay', '10')->assertSet('blocks.0.props.overlay', 80)
            ->call('setBlockChoice', 0, 'overlay', '65')->assertSet('blocks.0.props.overlay', 80);

        // a percentage between two steps stands among them, one out of range is shown as the page draws it
        bpfOpen([['type' => 'page_header', 'props' => ['overlay' => 65]]])
            ->assertSeeHtml('setBlockChoice(0, \'overlay\', \'65\')" aria-pressed="true"');
        bpfOpen([['type' => 'page_header', 'props' => ['overlay' => 20]]])
            ->assertSeeHtml('setBlockChoice(0, \'overlay\', \'55\')" aria-pressed="true"')
            ->assertDontSee('20%');

        // the slider's own darkness is not a choice of this panel
        bpfOpen([['type' => 'hero_slider', 'props' => ['slides' => [], 'overlay' => 60]]])
            ->call('setBlockChoice', 0, 'overlay', '80')->assertSet('blocks.0.props.overlay', 60);
    });
});

it('takes the whole code Google gives for a map, and says in the field when a map cannot be shown', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $code = '<iframe src="https://www.google.com/maps/embed?pb=!1m18!2d105.8!3d21.2&amp;hl=vi" width="600" height="450" style="border:0;" allowfullscreen="" loading="lazy"></iframe>';
        $box = static fn (string $html): string => preg_match('/<input type="url" wire:model\.live\.blur="blocks\.0\.props\.map_embed"[^>]*>/', $html, $m) === 1 ? $m[0] : '';

        $open = bpfOpen([['type' => 'contact', 'props' => []]])->set('blocks.0.props.map_embed', $code)
            ->assertSet('blocks.0.props.map_embed', 'https://www.google.com/maps/embed?pb=!1m18!2d105.8!3d21.2&hl=vi')
            ->assertSee(__('entries.hint_map_embed'))->assertDontSee(__('entries.pb.bad_map'));
        expect($box($open->html()))->not->toBe('')->not->toContain('aria-invalid');

        $open->set('blocks.0.props.map_embed', 'https://maps.app.goo.gl/abc123')
            ->assertSet('blocks.0.props.map_embed', 'https://maps.app.goo.gl/abc123')
            ->assertSee(__('entries.pb.bad_map'))->assertDontSee(__('entries.hint_map_embed'));
        expect($box($open->html()))->toContain('aria-invalid="true"')->toContain('aria-describedby=');

        // an address saved before that the page's frame refuses is told too, as the check before publishing does
        bpfOpen([['type' => 'contact', 'props' => ['map_embed' => 'https://www.google.com.vn/maps/embed?pb=1']]])->assertSee(__('entries.pb.bad_map'));

        // a place that holds no block of its own is left as it is
        bpfOpen([['type' => 'contact', 'props' => []]])->set('blocks.7.props.map_embed', $code)->assertSet('blocks.7.props.map_embed', $code);
    });
});

it('words the fields a kind of block means narrowly, and says which addresses work', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        bpfOpen([['type' => 'video', 'props' => ['url' => '']]])->assertSee('Liên kết video')->assertSee(__('entries.hint_video_url'));
        bpfOpen([['type' => 'contact', 'props' => []]])->assertSee(__('entries.hint_map_embed'));
        bpfOpen([['type' => 'product_grid', 'props' => []]])->assertSee('Số sản phẩm hiện');
        bpfOpen([['type' => 'branches', 'props' => []]])->assertSee(__('entries.pb.branches_from'));
    });
});
