<?php

declare(strict_types=1);

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Support\Builder\PageFigures;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Support\BuilderPreview;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Theme\Components\ComponentRegistry;
use App\Modules\Theme\Rendering\BlockRenderer;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * Numbers, prices and contact lines typed on the page in «Trình dựng»: which fields the server offers,
 * where the page names them (the builder's frame only) and what is stored. The typing itself is the
 * browser's (builder-figures.js, tests/js/builder-figures.test.mjs, builder-type.test.mjs).
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
});

/** @return list<array{type: string, props: array<string, mixed>}> */
function pageFigureBlocks(): array
{
    $stats = [['label' => ''], ['value' => 25, 'suffix' => '+', 'label' => 'Năm'], ['kind' => 'years', 'value' => 2010, 'label' => 'Tuổi'], ['kind' => 'year', 'value' => 2010, 'label' => 'Lập'], ['value' => 2000, 'suffix' => 'm²', 'label' => 'Xưởng']];

    return [
        ['type' => 'stats', 'props' => ['heading' => 'Số liệu', 'items' => $stats]],
        ['type' => 'cta', 'props' => ['heading' => 'Gọi', 'cta_label' => 'Gọi', 'cta_url' => '/lien-he', 'side' => 'stats', 'side_items' => [['value' => 98, 'suffix' => '%', 'label' => 'Hài lòng']]]],
        ['type' => 'pricing', 'props' => ['plans' => [['name' => ''], ['name' => 'A', 'price' => 3500000], ['name' => 'B', 'price' => null]]]],
        ['type' => 'contact', 'props' => ['phone' => 'tel:0912345678', 'email' => 'mailto:a@b.vn', 'zalo' => '0912345678']],
        ['type' => 'contact', 'props' => ['variant' => 'cards', 'phone' => '0912 345 678', 'email' => 'a@b.vn']],
    ];
}

/** The editor of a draft page of $blocks. */
function pageFigureEditor(array $blocks): Testable
{
    $user = User::factory()->create();
    grantRole($user, 'editor', ['entries.view', 'entries.create', 'entries.edit.any']);
    $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $user->id, 'meta' => []]);
    $entry->translations()->create(['locale' => 'vi', 'title' => 'Bảng giá', 'slug' => 'bang-gia', 'status' => 'draft', 'body' => ['blocks' => $blocks]]);

    return Livewire::actingAs($user->fresh() ?? $user)->test(Editor::class, ['ulid' => $entry->ulid])->call('openBuilder')->assertHasNoErrors();
}

/** @return list<array<string, mixed>> the props stored, by block */
function pageFigureStored(): array
{
    return array_column(EntryTranslation::query()->firstOrFail()->body['blocks'], 'props');
}

it('offers the figures, the prices and the contact lines of the blocks, and nothing else', function (): void {
    $registry = app(ComponentRegistry::class);
    $schemas = [];
    foreach ($registry->types() as $type) {
        $schemas[$type] = $registry->schemaFor($type);
    }
    $figures = PageFigures::of($schemas);
    ksort($figures);

    expect($figures)->toEqual([
        'contact' => ['phone' => 'phone', 'email' => 'email'],
        'cta' => ['side_items.*.value' => 'num'],
        'pricing' => ['plans.*.price' => 'price'],
        'stats' => ['items.*.value' => 'num'],
    ]);
});

it('names each figure by its own place in the builder’s frame, a year never, and leaves a visitor’s page as it was', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $draw = fn (): array => array_map(fn (array $block): string => app(BlockRenderer::class)->render(['blocks' => [$block]]), pageFigureBlocks());
        $public = $draw();
        BuilderPreview::enable(request(), str_repeat('0', 32));
        $frame = $draw();

        $named = array_map(function (string $html): array {
            preg_match_all('/ data-pb-f="([^"]*)"/', $html, $found);

            return $found[1];
        }, $frame);
        expect($named)->toBe([['items.1.value', 'items.4.value'], ['side_items.0.value'], ['plans.1.price', 'plans.2.price'], ['phone', 'email'], ['phone', 'email']])
            ->and(implode('', $public))->not->toContain('data-pb-f')
            ->and(array_map(fn (string $html): string => (string) preg_replace('/ data-pb-f="[^"]*"/', '', $html), $frame))->toBe($public)
            ->and($public[0])->toContain('<span class="sf-stat__value" aria-hidden="true"><span data-count="25">25</span><span class="sf-stat__suffix">+</span></span>'."\n".'<span class="sr-only">25+</span>')
            ->and($public[2])->toContain('<p class="sf-plan__price"><span class="sf-plan__amount">3.500.000'."\u{A0}".'₫</span></p>')
            ->and($public[3])->toContain('<a class="contact__phone" href="tel:0912345678">0912345678</a>', '<a class="contact__email" href="mailto:a@b.vn">a@b.vn</a>')
            ->and($public[4])->toContain('<a class="sf-contact-card__value" href="tel:0912345678">0912 345 678</a>');
    });
});

it('stores a figure and a price as whole numbers and a contact line as it was typed', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $c = pageFigureEditor(pageFigureBlocks());
        $c->set('blocks.0.props.items.1.value', 2000)->set('blocks.0.props.items.1.suffix', '+')
            ->set('blocks.2.props.plans.1.price', 4500000)
            ->set('blocks.3.props.phone', '0987 654 321')->set('blocks.3.props.email', 'moi@b.vn')
            ->set('blocks.4.props.phone', '')
            ->call('save')->assertHasNoErrors();

        $stored = pageFigureStored();
        expect($stored[0]['items'][1]['value'])->toBe(2000)
            ->and($stored[0]['items'][1]['suffix'])->toBe('+')
            ->and($stored[2]['plans'][1]['price'])->toBe(4500000)
            ->and($stored[3]['phone'])->toBe('0987 654 321')
            ->and($stored[3]['email'])->toBe('moi@b.vn')
            ->and($stored[4]['phone'] ?? '')->toBe('');
    });
});

it('refuses a number past the block’s limits', function (int $block, string $field, int $value): void {
    app(Tenancy::class)->enter(1, function () use ($block, $field, $value): void {
        $c = pageFigureEditor(pageFigureBlocks());
        $was = pageFigureStored();
        $c->set("blocks.{$block}.props.{$field}", $value)->call('save');

        expect($c->errors()->isNotEmpty())->toBeTrue()
            ->and(data_get(pageFigureStored(), "{$block}.{$field}"))->toBe(data_get($was, "{$block}.{$field}"));
    });
})->with([[0, 'items.1.value', -1], [2, 'plans.1.price', 1_000_000_000_000]]);

it('starts a slider with two slides that save, and a new feature with an icon to press', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $c = pageFigureEditor([['type' => 'features', 'props' => ['items' => []]]]);
        $c->call('addItem', 0, 'items')->assertSet('blocks.0.props.items.0.icon', 'check')
            ->set('blocks.0.props.items.0.title', 'Nhanh')
            ->call('addBlock', 'hero_slider')->call('save')->assertHasNoErrors();

        $slides = pageFigureStored()[1]['slides'];
        expect(array_column($slides, 'heading'))->toBe(['Thông điệp ảnh 1', 'Thông điệp ảnh 2'])
            ->and(array_column($slides, 'cta_label'))->toBe(['Liên hệ', 'Liên hệ'])
            ->and(array_column($slides, 'cta_url'))->toBe(['/lien-he', '/lien-he'])
            ->and(array_filter(array_column($slides, 'image_url')))->toBe([]);
    });
});

it('starts a slider in the language of the page, whatever the member reads', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $c = pageFigureEditor([['type' => 'features', 'props' => ['items' => []]]]);
        app()->setLocale('en');
        $c->call('addBlock', 'hero_slider')->assertSet('blocks.1.props.slides.0.heading', 'Thông điệp ảnh 1')->assertSet('blocks.1.props.slides.1.cta_label', 'Liên hệ');
    });
});
