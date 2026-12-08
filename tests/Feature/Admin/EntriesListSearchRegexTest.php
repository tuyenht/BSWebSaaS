<?php

use App\Modules\Admin\Support\Entries\EntryListFilter;
use App\Modules\Admin\Support\Entries\EntryListQuery;
use App\Modules\Cms\Models\Entry;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\VietnameseFold;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/*
 * The list's title search is a regular expression of letter brackets matched on the raw title. It must
 * find exactly what the accent-folding LIKE it replaced found, and must treat every punctuation
 * character in the needle as itself.
 */

beforeEach(function (): void {
    seedTenancy();
});

/**
 * @param  list<string>  $titles
 * @return array<int, string> id => title
 */
function fxTitles(User $author, array $titles): array
{
    $ids = [];
    foreach ($titles as $title) {
        $entry = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'author_id' => $author->id]);
        $entry->translations()->create(['locale' => 'vi', 'title' => $title, 'slug' => 'fx-'.$entry->id, 'status' => 'draft', 'body' => ['blocks' => []]]);
        $ids[$entry->id] = $title;
    }

    return $ids;
}

/** @return list<int> */
function fxFold(string $needle): array
{
    return DB::table('entry_translations as st')->where('st.site_id', 1)
        ->whereRaw(VietnameseFold::sql('st.title').' like ?', [VietnameseFold::like(VietnameseFold::text($needle))])
        ->orderBy('st.entry_id')->pluck('st.entry_id')->map(fn ($id): int => (int) $id)->all();
}

/** @return list<int> */
function fxRegex(string $needle): array
{
    return DB::table('entry_translations as st')->where('st.site_id', 1)
        ->whereRaw('st.title ~ ?', [VietnameseFold::pattern($needle)])
        ->orderBy('st.entry_id')->pluck('st.entry_id')->map(fn ($id): int => (int) $id)->all();
}

it('matches exactly what the accent-folding LIKE matched', function (): void {
    $author = User::factory()->create();
    $letters = mb_str_split('àáạảãâầấậẩẫăằắặẳẵèéẹẻẽêềếệểễìíịỉĩòóọỏõôồốộổỗơờớợởỡùúụủũưừứựửữỳýỵỷỹđ');
    $letters = [...$letters, ...array_map(mb_strtoupper(...), $letters), ...range('a', 'z'), ...range('A', 'Z')];
    $specials = ['%', '_', '.', '[', ']', '(', ')', '\\', '^', '$', '*', '+', '?', '{', '}', '|', '-', ' ', '0', '7', 'ä', 'Ä', 'é'.'́'];

    app(Tenancy::class)->enter(1, function () use ($author, $letters, $specials): void {
        $titles = [];
        foreach ([...$letters, ...$specials] as $c) {
            $titles[] = 'ab'.$c.'cd';
            $titles[] = $c;
        }
        $titles = [...$titles, 'Nguyễn Đức', 'nguyen duc', 'NGUYỄN ĐỨC', 'Việt Nam 50% off', '50_off a.b [x] (y)', 'a\\b ^c$ d*e+f?g{h}i|j', 'a  b', ''];
        fxTitles($author, array_values(array_unique($titles)));

        $needles = [...$letters, ...$specials, 'duc', 'Đức', 'viet nam', 'Việt', '50%', '_off', 'a.b', '[x]', '(y)', 'a\\b', '^c$', 'd*e+f?', '{h}', 'i|j', 'a  b', ' ', 'cd', 'abe'];
        foreach (array_unique($needles) as $needle) {
            expect(fxRegex($needle))->toBe(fxFold($needle), 'needle '.json_encode($needle));
        }
    });
});

it('treats a needle full of regex metacharacters as plain text and never raises a SQL error', function (): void {
    $author = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($author): void {
        $ids = fxTitles($author, ['a.*b', 'axxb', '(a|b)+', 'ab', '[a-z]', 'x\\y', '$^', 'a?b{2}']);
        $byTitle = array_flip($ids);

        foreach (['.*' => 'a.*b', '(a|b)+' => '(a|b)+', '[a-z]' => '[a-z]', '\\' => 'x\\y', '$^' => '$^', '?b{2}' => 'a?b{2}', '*' => 'a.*b'] as $needle => $only) {
            expect(fxRegex((string) $needle))->toBe([$byTitle[$only]], 'needle '.$needle);
        }
        foreach (['(', ')', '[', ']', '{', '}', '\\\\', '|', '+', '++', '**', '(?', '(?:', '[[:alpha:]]', '\\d', '\\1', "\\'", '"', '"; drop table x; --'] as $needle) {
            expect(fxRegex($needle))->toBe(fxFold($needle), 'needle '.$needle);
        }
    });
});

it('builds a bracket of every form of each letter', function (): void {
    expect(VietnameseFold::pattern('zeolit'))->toBe('[zZ][eEèéẹẻẽêềếệểễÈÉẸẺẼÊỀẾỆỂỄ][oOòóọỏõôồốộổỗơờớợởỡÒÓỌỎÕÔỒỐỘỔỖƠỜỚỢỞỠ][lL][iIìíịỉĩÌÍỊỈĨİ][tT]');
});

it('matches the characters whose lower case or fold PostgreSQL treats as the needle letter', function (): void {
    $author = User::factory()->create();
    // each pair was a disagreement between the old LIKE and an earlier regex bracket (either way)
    // escapes, not literals: an editor saving in NFC turns the Kelvin, Ohm and Angstrom signs into K, Ω and Å
    $chars = ['i', 'İ', 'ı', 'I', 'k', 'K', "\u{212A}", 'ω', 'Ω', "\u{2126}", 'å', 'Å', "\u{212B}", 'ß', 'ẞ', 'ǆ', 'ǅ', 'Ǆ', 'ǉ', 'ǈ', 'Ǉ', 'θ', 'ϴ', 'Θ',
        'ſ', 's', 'S', 'µ', 'μ', 'Μ', 'ς', 'σ', 'Σ', 'ẛ', 'ṡ', 'Ṡ',
        // outside the letters: Roman numerals, circled letters and a supplementary-plane script (Deseret)
        "\u{216B}", "\u{217B}", "\u{24B6}", "\u{24D0}", "\u{10400}", "\u{10428}"];

    app(Tenancy::class)->enter(1, function () use ($author, $chars): void {
        $titles = [];
        foreach ($chars as $c) {
            $titles[] = 'x'.$c.'y';
        }
        fxTitles($author, $titles);

        foreach ($chars as $needle) {
            expect(fxRegex($needle))->toBe(fxFold($needle), 'needle '.json_encode($needle));
        }
        expect(fxRegex('i'))->not->toBe([]);
    });
});

it('caps the search term at 100 characters', function (): void {
    $author = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($author): void {
        $ids = fxTitles($author, [str_repeat('a', 100), str_repeat('a', 99).'b', 'zzz']);
        $started = microtime(true);
        $filter = new EntryListFilter('post', 'all', null, str_repeat('a', 100).str_repeat('b', 9900), [], [], [], [], ['vi'], 'vi', null, null);
        $list = new EntryListQuery($filter, 1, fn (Builder $rows) => $rows->select('entries.id'));
        $found = $list->base()->pluck('entries.id')->map(fn ($id): int => (int) $id)->all();

        expect(microtime(true) - $started)->toBeLessThan(2.0)
            ->and($found)->toBe([(int) array_key_first($ids)]);
    });
});
