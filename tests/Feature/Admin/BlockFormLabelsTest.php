<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Support\Builder\PropLabel;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Theme\Components\BlockReference;
use App\Modules\Theme\Components\ComponentRegistry;
use App\Modules\Theme\Components\SectionProps;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * The builder's block form (board 27): every field reads a label in the member's words, never the
 * prop's own name («heading», «items», «kind», «value», «suffix» on the live «Số liệu nổi bật» panel,
 * 03/12/2026); a list's items are headed cards; a «Số liệu» item draws its fields by kind — a year kind
 * asks for the year, hides the unit (the page prints "+" or none) and says in red when the year makes
 * the page leave the item out; a full list takes no more items.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
});

/**
 * @param  list<array<string, mixed>>  $blocks
 */
function blockFormEditor(array $blocks, callable $then): void
{
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor, $blocks, $then): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.create', 'entries.edit.any']);
        $then(Livewire::actingAs($editor->fresh())->test(Editor::class)->set('title', 'Trang thử')->set('blocks', $blocks)->call('openBuilder')->assertSet('builderOpen', true));
    });
}

it('has a label in every language for every field the form draws', function (): void {
    $registry = app(ComponentRegistry::class);
    $keys = [];
    foreach ($registry->types() as $type) {
        if ($type === BlockReference::TYPE) {
            continue; // a shared block draws its own panel (builder/ref-panel), not this form
        }
        foreach ($registry->schemaFor($type) as $prop => $spec) {
            // the frame's fields are drawn in the card «Khung trang», with words of their own (entries.fr)
            if (in_array($spec['group'] ?? null, ['style', 'display', 'frame'], true) || ($spec['type'] ?? null) === 'video') {
                continue;
            }
            $keys[$prop] = true;
            if (($spec['type'] ?? null) === 'list' && is_array($spec['of'] ?? null) && ! isset($spec['of']['type'])) {
                foreach (array_keys($spec['of']) as $field) {
                    $keys[$field] = true;
                }
            }
        }
    }

    expect($keys)->not->toBeEmpty();
    $missing = [];
    foreach (['vi', 'en', 'ja', 'zh'] as $lang) {
        $strings = json_decode((string) file_get_contents(base_path("lang/{$lang}.json")), true, 512, JSON_THROW_ON_ERROR);
        foreach (array_keys($keys) as $key) {
            if (trim(Cast::string($strings['entries.prop.'.$key] ?? null)) === '') {
                $missing[] = "{$lang}: entries.prop.{$key}";
            }
        }
    }
    expect($missing)->toBe([]);
});

it('never shows a prop name as a label', function (): void {
    expect(PropLabel::for('kind'))->toBe(__('entries.prop.kind'))
        ->and(PropLabel::for('kind'))->not->toBe('kind')
        ->and(PropLabel::for('a_prop_with_no_label_yet'))->toBe(__('entries.prop_fallback'));
});

it('draws a stats item by its kind, in the member\'s words', function (): void {
    blockFormEditor([['type' => 'stats', 'props' => ['items' => [
        ['kind' => 'years', 'value' => 2019, 'suffix' => '', 'label' => 'Năm kinh nghiệm'],
        ['kind' => 'number', 'value' => 120, 'suffix' => '+', 'label' => 'Kỹ sư & công nhân'],
        ['kind' => 'year', 'value' => 15, 'suffix' => '', 'label' => 'Thành lập'],
        ['kind' => 'number', 'value' => null, 'suffix' => '', 'label' => ''],
    ]]]], function (Testable $test): void {
        $year = SectionProps::currentYear(); // the site's year: the callback runs inside the site

        $test->assertDontSeeHtml('<legend>items</legend>')
            ->assertDontSeeHtml('<label>kind')
            ->assertDontSeeHtml('<label>value')
            ->assertDontSeeHtml('<label>suffix')
            ->assertSee(__('entries.prop_of.stats.items'))
            ->assertSee(__('entries.prop.kind'))
            ->assertSee(__('entries.opt_kind_years'))
            // each item is headed by its own name, an empty one by its place
            ->assertSee('Năm kinh nghiệm')
            ->assertSee(__('entries.item_n', ['n' => 4]))
            // «Đếm số năm»: the start year, what the page prints, no unit field
            ->assertSee(__('entries.stat_value_years'))
            ->assertSee(__('entries.stat_hint_years', ['n' => $year - 2019]))
            ->assertDontSeeHtml('blocks.0.props.items.0.suffix')
            // a number keeps its unit (at most 8 characters, as the page prints)
            ->assertSeeHtml('wire:model="blocks.0.props.items.1.suffix"')
            ->assertSeeHtml('maxlength="8"')
            // «Mốc năm» 15: said in red, the page leaves the item out
            ->assertSee(__('entries.stat_hint_bad_year', ['min' => SectionProps::STAT_YEAR_MIN, 'max' => $year]))
            ->assertDontSeeHtml('blocks.0.props.items.2.suffix')
            ->assertSee(__('entries.stat_hint_empty'))
            // the kind is sent at once so the fields redraw around it
            ->assertSeeHtml('wire:model.live="blocks.0.props.items.0.kind"');
    });
});

it('takes no more items than the list holds', function (): void {
    $items = array_fill(0, SectionProps::STATS_MAX_ITEMS, ['kind' => 'number', 'value' => 1, 'suffix' => '', 'label' => 'x']);

    blockFormEditor([['type' => 'stats', 'props' => ['items' => $items]]], function (Testable $test): void {
        $test->assertSee(__('entries.list_full', ['max' => SectionProps::STATS_MAX_ITEMS]))
            ->call('addItem', 0, 'items')
            ->assertCount('blocks.0.props.items', SectionProps::STATS_MAX_ITEMS)
            ->call('removeItem', 0, 'items', 0)
            ->call('addItem', 0, 'items')
            ->assertCount('blocks.0.props.items', SectionProps::STATS_MAX_ITEMS);
    });
});
