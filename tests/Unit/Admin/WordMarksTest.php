<?php

use App\Modules\Admin\Support\Builder\WordMarks;
use App\Modules\Shared\Contracts\Component;
use App\Modules\Theme\Components\ComponentRegistry;
use App\Modules\Theme\Components\SectionProps;

/*
 * The unseen marks that name the field of each text in the builder's preview: they change nothing the page
 * draws, and a mark in a block's own words is always one the server put there.
 */

/** @param array<string, mixed> $props */
function wordMarksPut(array $props, string $type = 'plans'): array
{
    $registry = new ComponentRegistry;
    $registry->register('plans', new class implements Component
    {
        public function view(): string
        {
            return '';
        }

        public function data(array $props): array
        {
            return $props;
        }

        public function schema(): array
        {
            return [
                'heading' => ['type' => 'text'],
                'link' => ['type' => 'url'],
                'plans' => ['type' => 'list', 'of' => ['name' => ['type' => 'text'], 'features' => ['type' => 'textarea']]],
            ];
        }
    });

    return (new WordMarks($registry))->put([['type' => $type, 'props' => $props]])[0]['props'];
}

it('stands right after the last character that shows', function (string $value, string $shown, string $rest): void {
    expect(wordMarksPut(['heading' => $value])['heading'])->toBe($shown.WordMarks::of('heading').$rest);
})->with([
    'nothing after' => ['Chào bạn', 'Chào bạn', ''],
    'a line end' => ["Một\nHai\n", "Một\nHai", "\n"],
    'Windows line ends' => ["Một\r\n\r\n", 'Một', "\r\n\r\n"],
    'spaces no key types' => ["  Một\u{00A0}\u{3000} \t", '  Một', "\u{00A0}\u{3000} \t"],
    'letters of several bytes' => ["Việt\u{1F600}\n", "Việt\u{1F600}", "\n"],
]);

it('leaves a value with nothing to see as it is', function (string $value): void {
    expect(wordMarksPut(['heading' => $value])['heading'])->toBe($value);
})->with(['', ' ', "\n", "\u{00A0}"]);

it('gives a value drawn line by line the lines the website draws', function (string $value): void {
    $marked = wordMarksPut(['plans' => [['name' => 'A', 'features' => $value]]])['plans'][0]['features'];

    expect($marked)->toContain(WordMarks::of('plans.0.features'))
        ->and(count(SectionProps::lines($marked)))->toBe(count(SectionProps::lines($value)));
})->with(["Một\nHai\n", "Một\nHai", "\nMột\n \nHai\n \n", "Một\n\u{00A0}"]);

it('takes separators already there out of every string, a text field or not, however deep', function (): void {
    $foreign = WordMarks::of('heading');
    $open = mb_substr($foreign, 0, -1);
    $bare = str_replace("\u{2063}", '', $foreign);

    expect(wordMarksPut(['heading' => 'Y'.$open, 'link' => '/a'.$foreign, 'plans' => [['name' => 'B'.$foreign, 'other' => ['deep' => 'C'.$foreign, 'n' => 3]]]]))->toBe([
        'heading' => 'Y'.$bare.WordMarks::of('heading'),
        'link' => '/a'.$bare,
        'plans' => [['name' => 'B'.$bare.WordMarks::of('plans.0.name'), 'other' => ['deep' => 'C'.$bare, 'n' => 3]]],
    ])->and(wordMarksPut(['heading' => 'Y'.$foreign], 'unknown'))->toBe(['heading' => 'Y'.$bare]);
});

it('marks a long value as quickly as a short one', function (): void {
    $long = 'a'.str_repeat(' ', 150_000).'b'.str_repeat("\n", 50_000);

    expect(strlen(wordMarksPut(['heading' => $long])['heading']))->toBe(strlen($long) + strlen(WordMarks::of('heading')));
});
