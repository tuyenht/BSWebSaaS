<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Support\BlockIds;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * «Băng chuyển ảnh» in the builder (board 27): each slide's card in «Nội dung» holds the slide's own
 * buttons (label and what the button does), and the band has none. A block saved with one pair of
 * buttons for the whole band opens with them on each slide and is saved that way; changing slide 2's
 * button changes slide 2 only. Each card names its place (data-pb-item) so a slide chosen on the page
 * marks its card and a card chosen here shows its slide. A new block holds no band button.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
});

function bssMember(array $permissions = ['entries.view', 'entries.create', 'entries.edit.any']): User
{
    $user = User::factory()->create();
    grantRole($user, 'bss-editor-'.count($permissions), $permissions);

    return $user->fresh() ?? $user;
}

function bssPage(User $by): Entry
{
    $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $by->id, 'meta' => []]);
    $entry->translations()->create(['locale' => 'vi', 'title' => 'Trang chủ', 'slug' => 'trang-chu', 'status' => 'draft', 'body' => ['blocks' => [
        ['type' => 'hero_slider', 'props' => [
            'slides' => [['heading' => 'Một'], ['heading' => 'Hai']],
            'cta_label' => 'Báo giá', 'cta_url' => '/lien-he',
            'autoplay' => 0, 'overlay' => 60,
        ]],
    ]]]);

    return $entry->fresh() ?? $entry;
}

function bssOpen(User $member, Entry $page): Testable
{
    return Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid, 'locale' => 'vi'])->call('openBuilder')->assertSet('builderOpen', true);
}

/** @return array<string, mixed> */
function bssStored(Entry $page): array
{
    return EntryTranslation::query()->where('entry_id', $page->id)->firstOrFail()->body['blocks'][0]['props'];
}

it('opens a band-button slider with the buttons on each slide and saves that shape', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = bssMember();
        $page = bssPage($member);

        $c = bssOpen($member, $page)
            ->assertSet('blocks.0.props.slides.0.cta_label', 'Báo giá')
            ->assertSet('blocks.0.props.slides.1.cta_label', 'Báo giá')
            ->assertSet('blocks.0.props.slides.1.cta_url', '/lien-he')
            ->assertSeeHtml('data-pb-item="0.slides.1"')
            // each slide's card has its own button fields; the band has none
            ->assertSeeHtml('blocks.0.props.slides.1.cta_label')
            ->assertSeeHtml('blocks.0.props.slides.1.cta2_label')
            ->assertDontSeeHtml('wire:model="blocks.0.props.cta_label"');
        expect($c->get('blocks.0.props'))->not->toHaveKey('cta_label');

        // slide 2's button is its own
        $c->set('blocks.0.props.slides.1.cta_label', 'Xem mẫu khuôn')->call('save')->assertHasNoErrors();

        $stored = bssStored($page);
        expect($stored)->not->toHaveKeys(['cta_label', 'cta_url', 'cta2_label', 'cta2_url'])
            ->and($stored['slides'][0]['cta_label'])->toBe('Báo giá')
            ->and($stored['slides'][1]['cta_label'])->toBe('Xem mẫu khuôn')
            ->and($stored['slides'][1]['heading'])->toBe('Hai');
    });
});

it('changes the words of the chosen slide only', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = bssMember();
        $page = bssPage($member);
        $before = bssOpen($member, $page)->call('save')->assertHasNoErrors();
        $slides = bssStored($page)['slides'];

        $before->set('blocks.0.props.slides.1.heading', 'Hai mới')->call('save')->assertHasNoErrors();

        expect(bssStored($page)['slides'])->toEqual([$slides[0], ['heading' => 'Hai mới'] + $slides[1]]);
    });
});

it('gives each slide its own buttons in a layout kept on this device before the move', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = bssMember();
        $page = bssPage($member);

        // text kept in the browser while the slider still held one pair for the whole band
        $c = bssOpen($member, $page)->call('restoreKept', ['blocks' => [
            ['type' => 'hero_slider', 'props' => ['slides' => [['heading' => 'Giữ']], 'cta_label' => 'Gọi ngay', 'cta_url' => '/goi', 'autoplay' => 0, 'overlay' => 60]],
        ]]);

        expect($c->get('blocks.0.props'))->not->toHaveKey('cta_label')
            ->and($c->get('blocks.0.props.slides.0.cta_label'))->toBe('Gọi ngay')
            ->and($c->get('blocks.0.props.slides.0.heading'))->toBe('Giữ');
    });
});

it('gives a new slider no band button, and a new slide its own blank buttons', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = bssMember();
        $page = bssPage($member);
        $c = bssOpen($member, $page);

        $at = $c->call('addBlock', 'hero_slider')->get('blocks');
        $added = end($at);
        expect($added['props'])->not->toHaveKeys(['cta_label', 'cta_url', 'cta2_label', 'cta2_url']);

        $c->call('addItem', 0, 'slides');
        expect($c->get('blocks.0.props.slides.2'))->toMatchArray(['cta_label' => '', 'cta2_label' => '']);
    });
});

it('does not change a slide for a member who lost the right to edit', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = bssMember();
        $page = bssPage($member);
        // two forms open: a refused call answers with no new state, so each refusal is asked of its own form
        $c = bssOpen($member, $page);
        $d = bssOpen($member, $page);

        $member->roles()->firstOrFail()->revokePermissionTo('entries.edit.any');

        $c->call('addItem', 0, 'slides')->assertForbidden();
        $d->set('blocks.0.props.slides.1.cta_label', 'Đổi')->assertOk()->call('save')->assertForbidden();

        $stored = bssStored($page);
        expect($stored['slides'])->toHaveCount(2)
            ->and($stored)->toHaveKey('cta_label')
            ->and($stored['slides'][1])->not->toHaveKey('cta_label');
    });
});

it('hands the builder each block\'s own id, so the slide it shows follows the block when blocks move', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = bssMember();
        $page = bssPage($member);
        $c = bssOpen($member, $page);

        $c->call('addBlock', 'hero_slider');
        $ids = array_map(static fn (array $block): string => $block['id'], $c->get('blocks'));
        expect($ids)->toHaveCount(2)
            ->each->toMatch(BlockIds::PATTERN);
        $c->assertSeeHtml('data-pb-ids="'.e(json_encode($ids, JSON_THROW_ON_ERROR)).'"');

        $c->call('moveDown', 0);
        $c->assertSeeHtml('data-pb-ids="'.e(json_encode(array_reverse($ids), JSON_THROW_ON_ERROR)).'"');
    });
});

it('refuses an unsafe band address set on the form, checked as the slide button it becomes', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = bssMember();
        $page = bssPage($member);
        $before = bssStored($page);

        bssOpen($member, $page)
            ->set('blocks.0.props.slides', [['heading' => 'Một']])
            ->set('blocks.0.props.cta_label', 'Xem')
            ->set('blocks.0.props.cta_url', 'javascript:alert(1)')
            ->call('save')
            ->assertHasErrors('blocks');

        expect(bssStored($page))->toBe($before);
    });
});
