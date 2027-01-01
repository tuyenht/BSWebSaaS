<?php

use App\Modules\Theme\Chrome\Rows\ItemType;
use App\Modules\Theme\Chrome\Rows\RowsCheck;
use App\Modules\Theme\Chrome\Rows\RowsRejected;
use App\Modules\Theme\Chrome\Rows\RowTemplates;
use App\Modules\Theme\Chrome\Rows\SiteFacts;
use App\Modules\Theme\Chrome\Rows\TemplateFitter;

/*
 * Every ready-made header and footer, fitted to websites that have much, little or nothing: always
 * something that can be saved as it is, holding only what the website has.
 */

/** @return array<string, SiteFacts> */
function rowWebsites(): array
{
    return [
        'full' => new SiteFacts(['vi', 'en', 'ja'], 'vi', true, true, true, true, true, ['kho-1', 'kho-2'], ['g1', 'g2', 'g3'], ['01JGZZZZZZZZZZZZZZZZZZZZZF'], '01JGZZZZZZZZZZZZZZZZZZZZZC'),
        'small' => new SiteFacts(['en'], 'en', headquarters: true, menus: ['only']),
        'japanese' => new SiteFacts(['ja', 'vi'], 'ja', branches: ['kho-1'], contactPage: '01JGZZZZZZZZZZZZZZZZZZZZZC'),
        'new' => new SiteFacts(['vi'], 'vi'),
    ];
}

/** @return list<array<string, mixed>> every item of a fitted header or footer, in order */
function rowItems(array $value): array
{
    $rows = [...$value['rows'], ...(isset($value['phone_row']) ? [$value['phone_row']] : [])];

    return [...array_merge(...array_map(static fn (array $row): array => array_merge(...$row['cells']), $rows)), ...($value['drawer']['items'] ?? [])];
}

/** @return list<string> */
function rowKinds(array $value): array
{
    return array_column(rowItems($value), 't');
}

it('fits every template to every website as something that can be saved', function () {
    expect(RowTemplates::headers())->toHaveCount(12)->and(RowTemplates::footers())->toHaveCount(10);

    foreach (rowWebsites() as $site) {
        foreach (array_keys(RowTemplates::headers()) as $key) {
            $value = TemplateFitter::header($key, $site);
            expect(RowsCheck::header($value, $site->default))->toBe($value)
                ->and(rowKinds($value))->toContain('logo', 'nav', 'burger')
                ->and(array_unique(array_column(rowItems($value), 'tpl')))->toBe([true]);
        }
        foreach (array_keys(RowTemplates::footers()) as $key) {
            $value = TemplateFitter::footer($key, $site);
            expect(RowsCheck::footer($value, $site->default))->toBe($value)->and($value['rows'])->not->toBe([]);
        }
    }
    expect(TemplateFitter::header('gone', rowWebsites()['full']))->toBeNull()
        ->and(TemplateFitter::footer('gone', rowWebsites()['full']))->toBeNull();
});

it('names an existing footer as the pair of every header', function () {
    foreach (RowTemplates::headers() as $header) {
        expect(RowTemplates::footers())->toHaveKey($header['pair']);
    }
});

it('keeps every item of a template for a website that has everything', function () {
    $kinds = static fn (array $rows): array => array_map(
        static fn (string|array $item): string => is_string($item) ? $item : $item['t'],
        array_merge(...array_map(static fn (array $row): array => array_merge(...$row['cells']), $rows)),
    );
    foreach (RowTemplates::footers() as $key => $template) {
        expect(rowKinds(TemplateFitter::footer($key, rowWebsites()['full'])))->toBe($kinds($template['rows']));
    }
    foreach (RowTemplates::headers() as $key => $template) {
        expect(rowKinds(TemplateFitter::header($key, rowWebsites()['full'])))
            ->toBe($kinds([...$template['rows'], ['cells' => $template['phone']], ['cells' => [$template['drawer']]]]));
    }
});

it('leaves out what a website does not have', function () {
    ['full' => $full, 'small' => $small, 'new' => $new] = rowWebsites();
    $all = static fn (SiteFacts $site): array => array_unique(array_merge(
        ...array_map(static fn (string $key): array => rowKinds(TemplateFitter::header($key, $site)), array_keys(RowTemplates::headers())),
        ...array_map(static fn (string $key): array => rowKinds(TemplateFitter::footer($key, $site)), array_keys(RowTemplates::footers())),
    ));

    expect($all($full))->toContain('cart', 'lang', 'btn', 'app', 'bct', 'form', 'menu', 'branch', 'map')
        ->and(array_values(array_intersect($all($new), ['cart', 'lang', 'btn', 'app', 'bct', 'form', 'menu', 'branch', 'map'])))->toBe([]);

    foreach (array_keys(RowTemplates::footers()) as $key) {
        foreach (rowItems(TemplateFitter::footer($key, $small)) as $item) {
            expect(ItemType::from($item['t'])->suits($small))->toBeTrue();
        }
    }
    // the words that invite to a form go with it
    expect(TemplateFitter::footer('shop', $new)['rows'])->toHaveCount(1);
});

it('gives two websites two different footers from one template', function () {
    ['full' => $full, 'small' => $small] = rowWebsites();
    $picks = static fn (array $value, string $kind): array => array_values(array_map(
        static fn (array $i): string => $i['pick'] ?? ItemType::from($kind)->pickDefault(),
        array_filter(rowItems($value), static fn (array $i): bool => $i['t'] === $kind),
    ));

    $one = TemplateFitter::footer('branches_first', $full);
    $two = TemplateFitter::footer('branches_first', $small);
    expect($picks($one, 'menu'))->toBe(['g1', 'g2'])->and($picks($two, 'menu'))->toBe(['only'])
        ->and($picks($one, 'branch'))->toBe(['all'])                 // the footer shows the address already
        ->and(rowKinds($two)[0])->toBe('contact')                    // no branch: its contact lines stand there
        ->and($picks(TemplateFitter::footer('branch_lines', $full), 'branch'))->toBe(['allhq'])
        ->and($picks(TemplateFitter::footer('branch_lines', $small), 'branch'))->toBe(['allhq'])
        ->and($picks(TemplateFitter::footer('map', $full), 'map'))->toBe(['allhq'])
        ->and($two['rows'][1]['cells'][2])->toBe([]);                // the second group of links is missing, its column stays empty
});

it('writes a button once and lets the phone name it', function () {
    $value = TemplateFitter::header('company', rowWebsites()['full']);
    $buttons = array_values(array_filter(rowItems($value), static fn (array $i): bool => $i['t'] === 'btn'));
    expect($buttons)->toHaveCount(2)
        ->and($buttons[0]['do'])->toBe(['k' => 'page', 'page' => '01JGZZZZZZZZZZZZZZZZZZZZZC'])
        ->and($buttons[1])->toBe(['id' => $buttons[1]['id'], 't' => 'btn', 'ref' => $buttons[0]['id'], 'tpl' => true]);
});

it('gives no id of the header or footer it takes the place of, so that what is kept stays itself', function () {
    $site = rowWebsites()['full'];
    $ids = static fn (array $value): array => [...array_column(rowItems($value), 'id'), ...array_column($value['rows'], 'id'), ...(isset($value['phone_row']) ? [$value['phone_row']['id']] : [])];

    foreach (['header' => RowTemplates::headers(), 'footer' => RowTemplates::footers()] as $part => $templates) {
        $now = TemplateFitter::$part('company', $site);
        // the same one again too, and the ids of the first are free once it is gone
        foreach ([...array_keys($templates), 'company'] as $key) {
            $next = TemplateFitter::$part($key, $site, $now);
            expect(array_values(array_intersect($ids($next), $ids($now))))->toBe([])->and(array_unique($ids($next)))->toBe($ids($next));
            $now = $next;
        }
        expect(TemplateFitter::$part('company', $site, []))->toBe(TemplateFitter::$part('company', $site));
    }

    // a button of the website's own and the phone's share of it, carried into another template
    $own = ['id' => 'h3', 't' => 'btn', 'text' => ['vi' => 'Gọi kho'], 'do' => ['k' => 'tel']];
    $share = ['id' => 'h8', 't' => 'btn', 'ref' => 'h3'];
    $old = ['rows_version' => 1, 'rows' => [['id' => 'hr1', 'bg' => 'light', 'cells' => [[$own], [], []]]], 'phone_row' => ['id' => 'h-phone', 'cells' => [[], [], []]], 'drawer' => ['items' => [$share]]];
    $new = TemplateFitter::header('clinic', $site, $old);
    $twins = array_values(array_filter(rowItems($new), static fn (array $i): bool => $i['t'] === 'btn'));
    expect($twins[1]['ref'])->toBe($twins[0]['id']);

    $new['rows'][0]['cells'][1][] = $own;
    $new['drawer']['items'][] = $share;
    expect(RowsCheck::header($new, 'vi'))->toBe($new);

    // an item that lost the one it names is refused, never given the words of another
    array_pop($new['rows'][0]['cells'][1]);
    expect(fn () => RowsCheck::header($new, 'vi'))->toThrow(RowsRejected::class, 'The item it shares its words with is not in the header.');
});

it('offers no search on a website whose search is off', function () {
    $facts = static fn (bool $search): SiteFacts => new SiteFacts(['vi', 'en'], 'vi', cart: true, contactPage: '01JGZZZZZZZZZZZZZZZZZZZZZC', search: $search);
    $found = static fn (bool $search): array => array_values(array_filter(
        array_keys(RowTemplates::headers()),
        static fn (string $key): bool => array_intersect(rowKinds(TemplateFitter::header($key, $facts($search))), ['search', 'sbox']) !== [],
    ));

    expect($found(true))->toContain('company', 'shop', 'school')->and($found(false))->toBe([])
        ->and(ItemType::Search->suits($facts(false)))->toBeFalse()->and(ItemType::SearchBox->suits($facts(false)))->toBeFalse()
        ->and(ItemType::Search->suits(new SiteFacts(['vi'], 'vi')))->toBeTrue();
});

it('speaks the languages of the website', function () {
    $button = static fn (string $site): array => current(array_filter(rowItems(TemplateFitter::footer('invitation', rowWebsites()[$site])), static fn (array $i): bool => $i['t'] === 'text'))['text'];
    expect(array_keys($button('full')))->toBe(['vi', 'en'])
        ->and(array_keys($button('small')))->toBe(['en'])
        ->and(array_keys($button('japanese')))->toBe(['ja', 'vi'])
        ->and($button('japanese')['ja'])->toBe($button('small')['en']);
});
