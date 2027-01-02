<?php

use App\Modules\Admin\Livewire\Blocks\Editor as BlockEditor;
use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Support\Builder\ColumnsParts;
use App\Modules\Admin\Support\Builder\OutlineParts;
use App\Modules\Cms\Models\ContentBlock;
use App\Modules\Cms\Models\Entry;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * The property panel of the «Bố cục cột» block in the page builder. The parts are one flat list, each naming
 * its column; every action on them is an endpoint that checks what the browser names, and moving a part
 * keeps every field of it.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
});

/** The editor's screen with its builder open, on a new page holding these blocks, run inside site 1. */
function cbpRun(array $blocks, Closure $with): void
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'cbp-editor', ['entries.view', 'entries.create', 'entries.edit.any', 'media.view']));
    $user = $user->fresh() ?? $user;

    app(Tenancy::class)->enter(1, function () use ($user, $blocks, $with): void {
        $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $user->id, 'meta' => []]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Giới thiệu', 'slug' => 'gioi-thieu-'.$entry->id, 'status' => 'draft', 'body' => ['blocks' => $blocks]]);
        $with(Livewire::actingAs($user)->test(Editor::class, ['ulid' => $entry->ulid])->call('openBuilder')->assertSet('builderOpen', true));
    });
}

/** @param  list<array<string, string>>  $items */
function cbpBlock(array $items, string $cols = '2'): array
{
    return ['type' => 'columns', 'props' => ['cols' => $cols, 'ratio' => 'equal', 'items' => $items]];
}

/** @return list<array{kind: string, col: string, text: string}> `$n` text parts in column `$col`, named after it */
function cbpParts(int $col, int $n): array
{
    return array_map(static fn (int $k): array => ['kind' => 'text', 'col' => (string) $col, 'text' => "c{$col}-{$k}"], range(1, $n));
}

/** @return list<string> the words of the parts, in the order of the list */
function cbpWords(Testable $c): array
{
    return array_column($c->get('blocks')[0]['props']['items'], 'text');
}

/** @return list<string> */
function cbpCols(Testable $c): array
{
    return array_column($c->get('blocks')[0]['props']['items'], 'col');
}

it('reads the parts as the page draws them', function (): void {
    $items = [['col' => '3', 'text' => 'past'], ['text' => 'no column'], ['col' => '2', 'text' => 'second'], ['col' => '1', 'text' => 'first']];

    expect(ColumnsParts::view($items, 2))->toBe([1 => [1, 3], 2 => [2, 0]])
        ->and(ColumnsParts::kind([]))->toBe('text')
        ->and(ColumnsParts::settle($items, 2))->toBe([
            'items' => [['text' => 'no column'], ['col' => '2', 'text' => 'second'], ['col' => '1', 'text' => 'first'], ['col' => '2', 'text' => 'past']],
            'at' => [1 => 0, 2 => 1, 3 => 2, 0 => 3],
        ]);
});

it('adds a part of a kind at the end of a column', function (): void {
    cbpRun([cbpBlock(cbpParts(1, 1))], function (Testable $c): void {
        $c->call('addColumnPart', 0, 'button', 2)->assertReturned(1)->assertDispatched('bs-toast', text: 'Đã thêm Nút');

        expect($c->get('blocks')[0]['props']['items'][1])->toMatchArray(['kind' => 'button', 'col' => '2', 'label' => 'Nút bấm', 'url' => '/lien-he', 'style' => 'solid']);
    });
});

it('adds a part after the ones set past the last column', function (): void {
    cbpRun([cbpBlock([['kind' => 'text', 'col' => '4', 'text' => 'past']])], function (Testable $c): void {
        $c->call('addColumnPart', 0, 'heading', 2)->assertReturned(1);

        expect(cbpWords($c))->toBe(['past', 'Tiêu đề'])->and(cbpCols($c))->toBe(['2', '2']);
    });
});

it('adds nothing for a kind, a column or a block it does not know', function (int $block, string $kind, int $col): void {
    cbpRun([cbpBlock(cbpParts(1, 1)), ['type' => 'faq', 'props' => ['items' => []]]], function (Testable $c) use ($block, $kind, $col): void {
        $before = $c->get('blocks');
        $c->call('addColumnPart', $block, $kind, $col)->assertReturned(null);

        expect($c->get('blocks'))->toBe($before);
    });
})->with([
    'no such kind' => [0, 'video', 1],
    'column 0' => [0, 'text', 0],
    'a column the block does not have' => [0, 'text', 3],
    'another kind of block' => [1, 'text', 1],
    'no such block' => [9, 'text', 1],
]);

it('adds no thirteenth part to a column', function (): void {
    cbpRun([cbpBlock(cbpParts(1, 12))], function (Testable $c): void {
        $c->call('addColumnPart', 0, 'text', 1)->assertReturned(null);
        expect(cbpWords($c))->toHaveCount(12);

        $c->call('addColumnPart', 0, 'text', 2)->assertReturned(12);
    });
});

it('adds no forty-ninth part to the block', function (): void {
    cbpRun([cbpBlock([...cbpParts(1, 5), ...cbpParts(2, 43)])], function (Testable $c): void {
        $c->call('addColumnPart', 0, 'text', 1)->assertReturned(null);

        expect(cbpWords($c))->toHaveCount(48);
    });
});

it('moves a part up and down within its column, past the parts of the others', function (): void {
    $items = [['kind' => 'heading', 'col' => '1', 'text' => 'a', 'level' => 'h2'], ['kind' => 'text', 'col' => '2', 'text' => 'x'], ['kind' => 'text', 'col' => '1', 'text' => 'b']];
    cbpRun([cbpBlock($items)], function (Testable $c): void {
        $c->call('moveColumnPart', 0, 2, 'up')->assertReturned(0);
        expect(cbpWords($c))->toBe(['b', 'x', 'a']);

        $c->call('moveColumnPart', 0, 0, 'down')->assertReturned(2);
        expect($c->get('blocks')[0]['props']['items'][0])->toMatchArray(['kind' => 'heading', 'text' => 'a', 'level' => 'h2']);
    });
});

it('moves a part to the end of the column beside it with every field', function (): void {
    $button = ['kind' => 'button', 'col' => '1', 'label' => 'Gửi', 'url' => '/lien-he', 'style' => 'outline', 'text' => 'kept'];
    cbpRun([cbpBlock([$button, ...cbpParts(2, 2)])], function (Testable $c) use ($button): void {
        $c->call('moveColumnPart', 0, 0, 'right')->assertReturned(2)->assertDispatched('bs-toast', text: 'Đã chuyển sang cột 2');

        expect($c->get('blocks')[0]['props']['items'][2])->toEqual(['col' => '2'] + $button);
        $c->call('moveColumnPart', 0, 2, 'left')->assertReturned(2);
        expect(cbpCols($c))->toBe(['2', '2', '1']);
    });
});

it('moves a part set past the last column as one of that column', function (): void {
    cbpRun([cbpBlock([['kind' => 'text', 'col' => '3', 'text' => 'past'], ...cbpParts(2, 1)])], function (Testable $c): void {
        $c->call('moveColumnPart', 0, 0, 'up')->assertReturned(0);

        expect(cbpWords($c))->toBe(['past', 'c2-1'])->and(cbpCols($c))->toBe(['2', '2']);
    });
});

it('moves nothing past an end, into a full column or for a part it does not have', function (int $part, string $way): void {
    cbpRun([cbpBlock([...cbpParts(1, 2), ...cbpParts(2, 12)])], function (Testable $c) use ($part, $way): void {
        $before = $c->get('blocks');
        $c->call('moveColumnPart', 0, $part, $way)->assertReturned(null);

        expect($c->get('blocks'))->toBe($before);
    });
})->with([
    'up from the top' => [0, 'up'],
    'down from the foot' => [1, 'down'],
    'left of the first column' => [0, 'left'],
    'right of the last column' => [2, 'right'],
    'into a full column' => [0, 'right'],
    'a part that is not there' => [14, 'up'],
]);

it('moves nothing a way it does not know', function (): void {
    cbpRun([cbpBlock([...cbpParts(1, 2), ...cbpParts(2, 1)])], function (Testable $c): void {
        $before = $c->get('blocks');
        $c->call('moveColumnPart', 0, 1, 'top')->assertReturned(null);

        expect($c->get('blocks'))->toBe($before);
    });
});

it('draws a picture’s link as the action it was set as, else as an address', function (): void {
    $picture = ['kind' => 'image', 'col' => '1', 'alt' => ''];
    cbpRun([cbpBlock([$picture + ['url' => '/a'], $picture + ['url' => null, 'url_do' => ['k' => 'tel', 'phone' => '0915668383']]])], function (Testable $c): void {
        $html = $c->html();

        expect($html)->toMatch('~<input [^>]*="blocks\.0\.props\.items\.0\.url"~')
            ->not->toContain('="blocks.0.props.items.1.url"')
            ->and($html)->toContain('btn-act__card')->toMatch('~btn-act__name">\s*0915~');
    });
});

it('gives the parts of dropped columns to the new last one, after its own, and says so', function (): void {
    $items = [...cbpParts(3, 1), ...cbpParts(1, 1), ...cbpParts(4, 1), ...cbpParts(2, 1)];
    cbpRun([cbpBlock($items, '4')], function (Testable $c): void {
        $c->call('setColumnCount', 0, '2')->assertDispatched('bs-toast', text: 'Đã dồn 2 phần tử của cột 3, 4 xuống cuối cột 2.');

        expect($c->get('blocks')[0]['props']['cols'])->toBe('2')
            ->and(cbpWords($c))->toBe(['c1-1', 'c2-1', 'c3-1', 'c4-1'])
            ->and(cbpCols($c))->toBe(['1', '2', '2', '2']);
    });
});

it('keeps the columns when the new last one would pass its limit', function (): void {
    cbpRun([cbpBlock([...cbpParts(2, 7), ...cbpParts(3, 6)], '3')], function (Testable $c): void {
        $before = $c->get('blocks');
        $c->call('setColumnCount', 0, '2')->assertNotDispatched('bs-toast');

        expect($c->get('blocks'))->toBe($before);
    });
});

it('takes no other number of columns', function (string $cols): void {
    cbpRun([cbpBlock(cbpParts(1, 1))], function (Testable $c) use ($cols): void {
        $c->call('setColumnCount', 0, $cols);

        expect($c->get('blocks')[0]['props']['cols'])->toBe('2');
    });
})->with(['1', '5', 'two']);

it('takes a share of two columns from the listed ones only', function (): void {
    cbpRun([cbpBlock(cbpParts(1, 1))], function (Testable $c): void {
        $c->call('setBlockChoice', 0, 'ratio', '3-1');
        expect($c->get('blocks')[0]['props']['ratio'])->toBe('equal');

        $c->call('setBlockChoice', 0, 'ratio', '1-2');
        expect($c->get('blocks')[0]['props']['ratio'])->toBe('1-2');
    });
});

it('lets only a member who may edit change the parts', function (string $method, array $args): void {
    cbpRun([cbpBlock(cbpParts(1, 2), '3')], function (Testable $c) use ($method, $args): void {
        $viewer = User::factory()->create();
        grantRole($viewer, 'cbp-viewer', ['entries.view']);
        Livewire::actingAs($viewer->fresh() ?? $viewer);

        $c->call($method, ...$args)->assertForbidden();
    });
})->with([
    ['addColumnPart', [0, 'text', 1]],
    ['moveColumnPart', [0, 0, 'down']],
    ['setColumnCount', [0, '2']],
]);

it('starts a new block with parts to write over', function (): void {
    cbpRun([], function (Testable $c): void {
        $c->call('addBlock', 'columns');

        $items = $c->get('blocks')[0]['props']['items'];
        expect(array_column($items, 'kind'))->toBe(['heading', 'text', 'button', 'image'])
            ->and(array_column($items, 'col'))->toBe(['1', '1', '1', '2']);
    });
});

it('lists the parts under the block column by column, and draws the panel of the chosen kind only', function (): void {
    $items = [['kind' => 'divider', 'col' => '2'], ['kind' => 'heading', 'col' => '1', 'text' => 'Gia công', 'level' => 'h2']];
    cbpRun([cbpBlock($items)], function (Testable $c): void {
        $block = $c->get('blocks')[0];
        expect(array_column(OutlineParts::of($block, []), 'label', 'item'))->toBe([1 => 'Cột 1 · Tiêu đề', 0 => 'Cột 2 · Kẻ ngang']);

        $c->assertSeeHtml('data-pb-item="0.items.1"')
            ->assertSeeHtml('wire:model="blocks.0.props.items.1.text"')
            ->assertDontSeeHtml('wire:model="blocks.0.props.items.0.text"')
            ->assertDontSeeHtml('wire:model="blocks.0.props.items.1.kind"')
            ->assertSee(['Cột 1 · 1 phần tử', 'Kẻ ngang không có gì để chỉnh.']);
    });
});

it('says why a column takes no more, and why a smaller number of columns is off', function (): void {
    cbpRun([cbpBlock([...cbpParts(1, 12), ...cbpParts(2, 1)], '3')], function (Testable $c): void {
        $c->assertSee([
            'Đã đủ 12 phần tử — bỏ bớt để thêm cái khác.',
            'Cột bên cạnh đã đủ 12 phần tử.',
            'Cột trống. Trên website cột này để trống.',
            'Ba và bốn cột luôn chia đều.',
        ])->assertDontSee('Không giảm còn');
    });
    cbpRun([cbpBlock([...cbpParts(2, 7), ...cbpParts(3, 6)], '3')], function (Testable $c): void {
        $c->assertSee('Không giảm còn 2 cột được: cột 2 sẽ quá 12 phần tử. Bỏ bớt phần tử trước.');
    });
});

it('says why a column with room takes no more once the block holds all it can', function (): void {
    cbpRun([cbpBlock([...cbpParts(1, 5), ...cbpParts(2, 43)])], function (Testable $c): void {
        $c->assertSee(__('entries.list_full', ['max' => 48]));
    });
});

it('draws in the form of a shared block only the fields of each part\'s kind, and those of another kind once it is chosen', function (): void {
    DB::connection('pgsql_admin')->table('site_modules')->insert(['site_id' => 1, 'module_key' => 'blocks', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    $user = blockLibraryUser(1, 'editor');
    app(Tenancy::class)->enter(1, function () use ($user): void {
        $shared = ContentBlock::query()->create(['key' => 'cbp-khoi', 'name' => 'Khối', 'region' => 'inline', 'status' => 'draft']);
        $part = 'blocks.0.props.items.0.';
        Livewire::actingAs($user)->test(BlockEditor::class, ['ulid' => $shared->ulid])
            ->set('blocks', [cbpBlock([['kind' => 'heading', 'col' => '1', 'text' => 'Chữ lớn', 'level' => 'h3']])])
            ->assertSeeHtml('wire:model.live="'.$part.'kind"')
            ->assertSeeHtml($part.'level')
            ->assertDontSeeHtml($part.'label')
            ->assertDontSeeHtml($part.'size')
            ->set($part.'kind', 'spacer')
            ->assertSeeHtml($part.'size')
            ->assertDontSeeHtml($part.'level');
    });
});
