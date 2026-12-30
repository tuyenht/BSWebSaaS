<?php

use App\Modules\Admin\Livewire\Blocks\Editor as BlockEditor;
use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Cms\Models\ContentBlock;
use App\Modules\Cms\Models\ContentBlockTranslation;
use App\Modules\Cms\Models\Entry;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\Media;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Components\StyleProps;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * The "Trình bày" panel of each block in the builder: every choice is one of the listed look props
 * (anything else is ignored), a colour set paints the band, a background photo turns the photo band
 * on and off, spacing is joined unless shown apart, a typed anchor becomes a valid one, a new block
 * carries no look props until one is chosen, and the look saves through the same validation.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
});

/**
 * @param  list<array<string, mixed>>  $blocks
 * @param  list<string>  $permissions
 */
function lookEditor(array $blocks, callable $then, array $permissions = ['entries.view', 'entries.create', 'entries.edit.any']): void
{
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor, $blocks, $then, $permissions): void {
        grantRole($editor, 'editor', $permissions);
        // the forms are drawn in the builder's right panel (board 07: none under the editor's rows), which
        // opens once the page is saved
        $then(Livewire::actingAs($editor->fresh())->test(Editor::class)->set('title', 'Trang thử')->set('blocks', $blocks)->call('openBuilder')->assertSet('builderOpen', true));
    });
}

it('shows the look panel under each block and keeps the look props out of the block fields', function (): void {
    lookEditor([['type' => 'richtext', 'props' => ['heading' => 'Một']], ['type' => 'page_header', 'props' => ['title' => 'Hai']]], function (Testable $test): void {
        $test->assertSee(__('entries.look_heading'))
            ->assertSee(__('entries.look_scheme_brand'))
            ->assertSee(__('entries.look_motion_first'))
            // The second block keeps the automatic choice and says what it draws for its kind.
            ->assertSee(__('entries.look_motion_auto'))
            ->assertSee(__('entries.look_motion_auto_hint', ['effect' => __('entries.look_summary_motion_none')]))
            ->assertSee(__('entries.look_spacing_unset'))
            ->assertDontSeeHtml('wire:model="blocks.0.props.width"')
            ->assertDontSeeHtml('wire:model="blocks.0.props.scheme"')
            ->assertSeeHtml("openBlockImagePicker('0.props.bg_image')")
            // A photo block keeps its own photo and overlay: no second photo on the panel.
            ->assertDontSeeHtml("openBlockImagePicker('1.props.bg_image')")
            ->assertSeeHtml("setBlockChoice(1, 'overlay', '70')");
    });
});

it('keeps only listed choices and paints the band when a colour set is picked', function (): void {
    lookEditor([['type' => 'richtext', 'props' => ['heading' => 'Một']]], function (Testable $test): void {
        $test->call('setLook', 0, 'scheme', 'dark')
            ->assertSet('blocks.0.props.scheme', 'dark')
            ->assertSet('blocks.0.props.bg', 'scheme')
            ->call('setLook', 0, 'width', 'narrow')
            ->call('setLook', 0, 'motion', 'auto')
            ->assertSet('blocks.0.props.motion', 'auto')
            ->call('setLook', 0, 'motion', 'rise')
            ->call('setLook', 0, 'scheme', 'neon')
            ->call('setLook', 0, 'width', 'huge')
            ->call('setLook', 0, 'heading', 'x')
            ->call('setLook', 7, 'width', 'full')
            ->call('setLook', 0, 'spacing', '9px')
            ->assertSet('blocks.0.props', ['heading' => 'Một', 'scheme' => 'dark', 'bg' => 'scheme', 'width' => 'narrow', 'motion' => 'rise'])
            ->assertCount('blocks', 1);
    });
});

it('marks the set a block paints today, older backgrounds and hero bands included', function (): void {
    // These paint a dark band of their own while no set is chosen, so that is the one marked.
    expect(StyleProps::schemeOf([], 'hero'))->toBe('dark')
        ->and(StyleProps::schemeOf([], 'hero_slider'))->toBe('dark')
        ->and(StyleProps::schemeOf([], 'page_header'))->toBe('dark')
        ->and(StyleProps::schemeOf([], 'cta'))->toBe('dark')
        ->and(StyleProps::schemeOf([], 'richtext'))->toBe('light')
        ->and(StyleProps::schemeOf(['bg' => 'tint'], 'features'))->toBe('soft')
        ->and(StyleProps::schemeOf(['bg' => 'dark'], 'features'))->toBe('dark')
        ->and(StyleProps::schemeOf(['bg' => 'scheme', 'scheme' => 'soft'], 'hero'))->toBe('soft')
        ->and(StyleProps::schemeOf(['bg' => 'scheme', 'scheme' => 'x'], 'hero'))->toBe('light');
});

it('warns when two strong bands of the same set sit side by side', function (): void {
    lookEditor([
        ['type' => 'richtext', 'props' => ['bg' => 'scheme', 'scheme' => 'dark']],
        ['type' => 'richtext', 'props' => ['bg' => 'scheme', 'scheme' => 'dark']],
    ], function (Testable $test): void {
        $test->assertSee(__('entries.look_scheme_clash', ['scheme' => __('entries.look_scheme_dark')]))
            ->call('setLook', 1, 'scheme', 'light')
            ->assertDontSee(__('entries.look_scheme_clash', ['scheme' => __('entries.look_scheme_dark')]));
    });
});

it('does not count a block under its own photo as a dark band beside another', function (): void {
    $clash = __('entries.look_scheme_clash', ['scheme' => __('entries.look_scheme_dark')]);

    lookEditor([['type' => 'page_header', 'props' => ['title' => 'Một']], ['type' => 'cta', 'props' => ['heading' => 'Hai']]], function (Testable $test) use ($clash): void {
        $test->assertSee($clash)
            ->set('blocks.0.props.image_url', '1')
            ->assertDontSee($clash)
            ->set('blocks.0', ['type' => 'hero_slider', 'props' => ['slides' => [['heading' => 'A', 'image_url' => '1'], ['heading' => 'B', 'image_url' => '2']]]])
            ->assertDontSee($clash)
            // one slide without a photo shows the ground again
            ->set('blocks.0.props.slides.1.image_url', '')
            ->assertSee($clash);
    });
});

it('offers the widths only where they change something, and marks an alignment only once the page follows it', function (): void {
    lookEditor([
        ['type' => 'cta', 'props' => ['heading' => 'Một']],
        ['type' => 'hero_slider', 'props' => ['slides' => [['heading' => 'Hai']]]],
        ['type' => 'entry_grid', 'props' => ['heading' => 'Ba']],
    ], function (Testable $test): void {
        $test->assertDontSeeHtml("setLook(0, 'width'")
            // these two align their own words
            ->assertDontSeeHtml("setLook(0, 'align'")
            ->assertDontSeeHtml("setLook(1, 'align'")
            ->assertSeeHtml("setLook(2, 'align', 'center')")
            ->assertSeeHtml("setLook(1, 'width', 'narrow')")
            ->assertDontSeeHtml("setLook(1, 'width', 'full')")
            ->assertSeeHtml("setLook(2, 'width', 'full')")
            // its own heading: neither alignment is marked until one of the two is chosen
            ->assertSeeHtml("setLook(2, 'heading_align', 'left')\" aria-pressed=\"false\"")
            ->assertSeeHtml("setLook(2, 'heading_align', 'center')\" aria-pressed=\"false\"")
            ->call('setLook', 2, 'heading_decor', 'none')
            ->assertSeeHtml("setLook(2, 'heading_align', 'left')\" aria-pressed=\"true\"")
            // a width kept from before can still be taken back
            ->set('blocks.0.props.width', 'full')
            ->assertSeeHtml("setLook(0, 'width', 'contained')")
            ->assertDontSeeHtml("setLook(0, 'width', 'narrow')")
            ->call('setLook', 0, 'width', 'contained')
            ->assertSeeHtml("setLook(0, 'width', 'contained')\" aria-pressed=\"true\"")
            ->assertDontSeeHtml("setLook(0, 'width', 'full')")
            ->call('setLook', 2, 'heading_align', 'center')
            ->assertSeeHtml("setLook(2, 'heading_align', 'center')\" aria-pressed=\"true\"");
    });
});

it('joins the top and bottom spacing unless shown apart', function (): void {
    lookEditor([['type' => 'richtext', 'props' => []]], function (Testable $test): void {
        $test->call('setLook', 0, 'spacing', 'l')
            ->assertSet('blocks.0.props.spacing_top', 'l')
            ->assertSet('blocks.0.props.spacing_bottom', 'l')
            ->call('toggleLookSplit', 0)
            ->assertSeeHtml("setLook(0, 'spacing_bottom', 'xl')")
            ->call('setLook', 0, 'spacing_bottom', 'xl')
            ->assertSet('blocks.0.props.spacing_top', 'l')
            ->assertSet('blocks.0.props.spacing_bottom', 'xl')
            ->call('toggleLookSplit', 0)
            ->assertSet('blocks.0.props.spacing_bottom', 'l')
            ->assertDontSeeHtml("setLook(0, 'spacing_bottom', 'xl')");
    });
});

it('turns the photo band on when a background photo is picked and back to the set when it is removed', function (): void {
    lookEditor([['type' => 'richtext', 'props' => ['heading' => 'Một', 'bg' => 'scheme', 'scheme' => 'soft']]], function (Testable $test): void {
        $photo = Media::query()->create([
            'collection' => 'library', 'slug' => 'anh', 'hash' => str_repeat('a', 64),
            'storage_key' => 'a/library/x-aaaaaaaaaaaa.png', 'disk' => 'r2', 'mime' => 'image/png', 'size' => 1024,
        ]);

        $test->call('openBlockImagePicker', '0.props.bg_image')
            ->call('togglePickerItem', $photo->id)->call('insertPicked')
            ->assertSet('blocks.0.props.bg', 'image')
            ->assertSet('blocks.0.props.bg_image', $photo->id)
            ->assertSee(__('entries.look_image_on_note'))
            ->call('setLook', 0, 'overlay', '75')
            ->call('setLook', 0, 'scheme', 'dark')
            ->assertSet('blocks.0.props.bg', 'image')
            ->call('removeLookImage', 0)
            ->assertSet('blocks.0.props', ['heading' => 'Một', 'bg' => 'scheme', 'scheme' => 'dark']);
    }, ['entries.view', 'entries.create', 'entries.edit.any', 'media.view']);
});

it('makes a typed anchor a valid one and clears a blank one', function (): void {
    lookEditor([['type' => 'richtext', 'props' => []]], function (Testable $test): void {
        $test->set('blocks.0.props.anchor_id', 'Liên hệ Đà Nẵng!')
            ->assertSet('blocks.0.props.anchor_id', 'lien-he-da-nang')
            ->set('blocks.0.props.anchor_id', str_repeat('ab-', 40))
            ->assertSet('blocks.0.props.anchor_id', fn (string $anchor): bool => preg_match(StyleProps::ANCHOR_PATTERN, $anchor) === 1)
            ->set('blocks.0.props.anchor_id', '  ')
            ->assertSet('blocks.0.props', []);
    });
});

it('keeps an anchor with no Latin letters as typed and says how to fix it', function (): void {
    lookEditor([['type' => 'richtext', 'props' => ['anchor_id' => 'cu']]], function (Testable $test): void {
        $test->set('blocks.0.props.anchor_id', 'お問い合わせ')
            ->assertSet('blocks.0.props.anchor_id', 'お問い合わせ')
            ->assertHasErrors('blocks.0.props.anchor_id')
            ->assertSee(__('entries.look_anchor_invalid'))
            ->set('blocks.0.props.anchor_id', 'lien he')
            ->assertSet('blocks.0.props.anchor_id', 'lien-he')
            ->assertHasNoErrors('blocks.0.props.anchor_id');
    });
});

it('numbers an anchor another block or the page layout already uses', function (): void {
    lookEditor([['type' => 'richtext', 'props' => ['anchor_id' => 'lien-he']], ['type' => 'richtext', 'props' => []], ['type' => 'richtext', 'props' => []]], function (Testable $test): void {
        $test->set('blocks.1.props.anchor_id', 'Liên hệ')
            ->assertSet('blocks.1.props.anchor_id', 'lien-he-2')
            ->set('blocks.2.props.anchor_id', 'Liên hệ')
            ->assertSet('blocks.2.props.anchor_id', 'lien-he-3')
            // The skip link's target: a menu link to it must reach the block, not the top of the page.
            ->set('blocks.2.props.anchor_id', 'Nội dung')
            ->assertSet('blocks.2.props.anchor_id', 'noi-dung-2')
            // Retyping a block's own anchor keeps it.
            ->set('blocks.0.props.anchor_id', 'lien-he')
            ->assertSet('blocks.0.props.anchor_id', 'lien-he');
    });
});

it('adds a block with no look props and saves a chosen look through the page validation', function (): void {
    lookEditor([], function (Testable $test): void {
        $test->set('title', 'Giới thiệu')
            ->set('slug', 'gioi-thieu')
            ->call('addBlock', 'richtext')
            ->assertSet('blocks.0.props', fn (array $props): bool => array_intersect(array_keys($props), StyleProps::RESERVED) === [])
            ->set('blocks.0.props.heading', 'Một')
            ->call('setLook', 0, 'scheme', 'brand')
            ->call('setLook', 0, 'motion', 'fade')
            ->set('blocks.0.props.anchor_id', 'gioi-thieu')
            ->call('save')
            ->assertHasNoErrors();

        $props = Entry::query()->where('type', 'page')->firstOrFail()->translationFor('vi')->body['blocks'][0]['props'];
        expect($props)->toMatchArray(['scheme' => 'brand', 'bg' => 'scheme', 'motion' => 'fade', 'anchor_id' => 'gioi-thieu']);
    });
});

it('says that a set looks the same on a block whose own photos lie behind its words', function (): void {
    $slides = ['slides' => [['heading' => 'Một'], ['heading' => 'Hai']]];
    lookEditor([
        ['type' => 'page_header', 'props' => ['title' => 'Một']],
        ['type' => 'hero_slider', 'props' => $slides],
        ['type' => 'page_header', 'props' => ['title' => 'Hai']],
        ['type' => 'hero_slider', 'props' => $slides],
        ['type' => 'hero_slider', 'props' => ['slides' => []]],
    ], function (Testable $test): void {
        $photo = Media::query()->create([
            'collection' => 'library', 'slug' => 'anh-nen', 'hash' => str_repeat('c', 64),
            'storage_key' => 'a/library/z-cccccccccccc.png', 'disk' => 'r2', 'mime' => 'image/png', 'size' => 1024,
        ])->id;
        // the last three keep words on the block's own ground: no photo, one slide without, no slide
        foreach (['0.props.image_url', '1.props.slides.0.image_url', '1.props.slides.1.image_url', '3.props.slides.0.image_url'] as $at) {
            $test->set('blocks.'.$at, $photo);
        }
        $panels = explode('wire:key="look-', $test->html());
        $says = array_map(static fn (string $panel): bool => str_contains($panel, 'block-look__hint">'.__('entries.look_photo_on_note')), array_slice($panels, 1));

        expect($says)->toBe([true, true, false, false, false]);
    });
});

it('leaves a block\'s own prop of the same name alone', function (): void {
    // page_header's own `overlay` is how dark its photo is (a number), not the look panel's choice.
    lookEditor([['type' => 'page_header', 'props' => ['title' => 'Một', 'overlay' => 40]]], function (Testable $test): void {
        $test->call('setLook', 0, 'overlay', '75')
            ->assertSet('blocks.0.props.overlay', 40)
            // Its photo and darkening are its own: the panel's photo actions leave them alone.
            ->call('removeLookImage', 0)
            ->assertSet('blocks.0.props.overlay', 40)
            ->call('setLook', 0, 'width', 'narrow')
            ->assertSet('blocks.0.props.width', 'narrow');
    });
});

it('never turns the panel photo band on for a block with a photo of its own', function (): void {
    lookEditor([['type' => 'page_header', 'props' => ['title' => 'Một', 'overlay' => 60]]], function (Testable $test): void {
        $photo = Media::query()->create([
            'collection' => 'library', 'slug' => 'anh-dau-trang', 'hash' => str_repeat('b', 64),
            'storage_key' => 'a/library/y-bbbbbbbbbbbb.png', 'disk' => 'r2', 'mime' => 'image/png', 'size' => 1024,
        ]);

        // A crafted call: the panel shows no photo button on this block.
        $test->call('openBlockImagePicker', '0.props.bg_image')
            ->call('togglePickerItem', $photo->id)->call('insertPicked')
            ->assertSet('blocks.0.props.bg', null)
            ->assertSet('blocks.0.props.overlay', 60);
    }, ['entries.view', 'entries.create', 'entries.edit.any', 'media.view']);
});

it('offers a section heading\'s alignment and decoration on the look panel, not in the content form', function (): void {
    // board 27: «Tiêu đề khối — căn / trang trí» sit on the «Trình bày» tab of a block that draws a heading
    lookEditor([['type' => 'features', 'props' => ['heading' => 'Một']], ['type' => 'richtext', 'props' => ['heading' => 'Hai']]], function (Testable $test): void {
        $test->assertSee(__('entries.prop.heading_decor'))
            ->assertSee(__('entries.look_heading_decor_inherit'))
            ->assertSeeHtml("setLook(0, 'heading_align', 'left')")
            ->assertSeeHtml("setLook(0, 'heading_decor', \$event.target.value)")
            // board 27's order: the site's choice, none, the rule across the row, then the shapes
            ->assertSeeInOrder([__('entries.look_heading_decor_inherit'), __('entries.look_heading_decor_none'), __('entries.opt_heading_decor_line'), __('entries.opt_heading_decor_flourish'), __('entries.opt_heading_decor_wave')])
            // the content form no longer draws them
            ->assertDontSeeHtml('blocks.0.props.heading_decor"')
            ->assertDontSeeHtml('blocks.0.props.heading_align"')
            // a block with no section heading is not offered them
            ->assertDontSeeHtml("setLook(1, 'heading_align'")
            ->assertDontSeeHtml("setLook(1, 'heading_decor'");
    });
});

it('keeps a listed heading choice only on a block that draws a section heading', function (): void {
    lookEditor([['type' => 'features', 'props' => ['heading' => 'Một']], ['type' => 'richtext', 'props' => ['heading' => 'Hai']]], function (Testable $test): void {
        $test->call('setLook', 0, 'heading_align', 'left')
            ->call('setLook', 0, 'heading_decor', 'laurel')
            ->assertSet('blocks.0.props.heading_align', 'left')
            ->assertSet('blocks.0.props.heading_decor', 'laurel')
            ->assertSeeHtml('value="laurel" selected')
            // a value that is not listed is ignored
            ->call('setLook', 0, 'heading_decor', 'rainbow')
            ->call('setLook', 0, 'heading_align', 'right')
            ->assertSet('blocks.0.props.heading_decor', 'laurel')
            ->assertSet('blocks.0.props.heading_align', 'left')
            // the block without a heading keeps its props as they are
            ->call('setLook', 1, 'heading_decor', 'laurel')
            ->call('setLook', 1, 'heading_align', 'left')
            ->assertSet('blocks.1.props', ['heading' => 'Hai']);
    });
});

it('says on every colour set card whether it reads, shows both buttons and marks the cards the page can preview', function (): void {
    lookEditor([['type' => 'richtext', 'props' => []], ['type' => 'richtext', 'props' => ['bg' => 'image']]], function (Testable $test): void {
        $sets = $test->viewData('schemeColours');
        $cards = [];
        preg_match_all('~<button type="button" class="block-look__scheme".*?</button>~s', $test->html(), $cards);
        $first = array_values(array_filter($cards[0], fn (string $card): bool => str_contains($card, 'setLook(0,')));
        $photo = array_values(array_filter($cards[0], fn (string $card): bool => str_contains($card, 'setLook(1,')));

        expect($first)->toHaveCount(count(StyleProps::SCHEMES));
        foreach (StyleProps::SCHEMES as $k => $set) {
            $read = __($sets[$set]['readable'] ? 'entries.look_easy_to_read' : 'entries.look_hard_to_read');

            expect($first[$k])
                ->toContain('title="'.e(__("entries.look_scheme_{$set}_desc").' · '.$read).'"')
                // read out after the name, which says already whether it reads
                ->toContain('aria-description="'.e(__("entries.look_scheme_{$set}_desc")).'"')
                ->toContain('data-pb-look="0" data-pb-set="'.$set.'"')
                ->toContain('class="block-look__read')
                ->toContain($read)
                ->toContain(__('entries.look_sample_button'))
                ->toContain('box-shadow:inset 0 0 0 1.5px '.$sets[$set]['secondary'].'">'.__('entries.look_sample_secondary'))
                ->not->toContain('block-look__hint')
                // behind a photo a set changes nothing on the page: no preview
                ->and($photo[$k])->not->toContain('data-pb-look');
        }
    });
});

it('says what a colour set is like in words under its name in a shared block\'s form, where no page shows it', function (): void {
    DB::connection('pgsql_admin')->table('site_modules')->insert([
        'site_id' => 1, 'module_key' => 'blocks', 'enabled' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
    app(Tenancy::class)->enter(1, function (): void {
        $user = User::factory()->create();
        grantRole($user, 'look-library', ['entries.view', 'blocks.manage']);
        $block = ContentBlock::query()->create(['key' => 'vi-sao', 'name' => 'Vì sao', 'region' => 'inline', 'status' => 'draft']);
        ContentBlockTranslation::query()->create(['content_block_id' => $block->id, 'locale' => 'vi', 'body' => ['blocks' => [['type' => 'richtext', 'props' => ['heading' => 'Một']]]]]);

        $cards = [];
        preg_match_all('~<button type="button" class="block-look__scheme".*?</button>~s', Livewire::actingAs($user->fresh() ?? $user)->test(BlockEditor::class, ['ulid' => $block->ulid])->assertOk()->html(), $cards);

        expect($cards[0])->toHaveCount(count(StyleProps::SCHEMES));
        foreach (StyleProps::SCHEMES as $k => $set) {
            expect($cards[0][$k])
                ->toContain('<span class="block-look__hint">'.e(__("entries.look_scheme_{$set}_desc")).'</span>')
                ->not->toContain('title=')
                ->not->toContain('aria-description')
                ->not->toContain('data-pb-look');
        }
    });
});

it('says when soft corners show best, until the block is given a colour or a shadow', function (): void {
    lookEditor([['type' => 'richtext', 'props' => ['heading' => 'Một']], ['type' => 'richtext', 'props' => ['heading' => 'Hai']]], function (Testable $test): void {
        $note = __('entries.look_corner_note');
        $test->assertDontSee($note)->assertDontSeeHtml('look-corner-note')
            // read out with the switch it belongs to
            ->call('setLook', 1, 'corner', 'soft')->assertSee($note)
            ->assertSeeHtml('aria-describedby="pb-look-corner-note-1"')->assertSeeHtml('id="pb-look-corner-note-1"')
            ->assertDontSeeHtml('look-corner-note-0')
            ->call('setLook', 1, 'shadow', 'soft')->assertDontSee($note)->assertDontSeeHtml('look-corner-note')
            ->call('setLook', 1, 'shadow', 'none')->assertSee($note)
            ->call('setLook', 1, 'scheme', 'soft')->assertDontSee($note);
    });
});

it('says that the website\'s motion is switched off beside the effect of a block', function (string $motion, bool $said): void {
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'theme', 'key' => 'tokens'], ['value' => ['motion' => $motion]]));

    // one block with an effect chosen, one left on the automatic choice, which has a line of its own
    $blocks = [['type' => 'richtext', 'props' => ['heading' => 'Một']], ['type' => 'richtext', 'props' => ['heading' => 'Hai', 'motion' => 'rise']], ['type' => 'richtext', 'props' => ['heading' => 'Ba']]];
    lookEditor($blocks, function (Testable $test) use ($said): void {
        $html = $test->html();
        $times = static fn (string $text): int => substr_count($html, e($text));
        // the first block keeps its own reason
        expect($times(__('entries.look_motion_first')))->toBe(1)
            ->and($times(__('entries.look_motion_site_off')))->toBe($said ? 2 : 0)
            ->and($times(strstr(__('entries.look_motion_auto_hint'), ':effect', true) ?: '?'))->toBe($said ? 0 : 1);
    });
})->with(['switched off' => ['off', true], 'left on' => ['on', false]]);
