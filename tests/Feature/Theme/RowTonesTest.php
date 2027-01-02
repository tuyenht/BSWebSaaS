<?php

use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Chrome\Printing\RowTones;
use App\Modules\Theme\Theming\ReadableColor;
use App\Modules\Theme\Theming\ThemeResolver;

/*
 * Every row of the header and footer reads on every background, whatever brand colour the website
 * has. The roles are the ones ThemeResolver prints for that brand.
 */

beforeEach(fn () => seedTenancy());

/**
 * The roles of a website with these theme tokens, for each brand colour.
 *
 * @param  list<string>  $brands
 * @param  array<string, string>  $tokens
 * @return array<string, array<string, string>>
 */
function rowToneRoles(array $brands, array $tokens = []): array
{
    return app(Tenancy::class)->enter(1, function () use ($brands, $tokens): array {
        SiteSetting::query()->updateOrCreate(['group_name' => 'theme', 'key' => 'tokens'], ['value' => $tokens]);
        $theme = app(ThemeResolver::class);

        return array_combine($brands, array_map($theme->cssVariablesFor(...), $brands));
    });
}

/** The brand colours a website may come with: pale, deep, yellow, grey, in between, and the extremes. */
const ROW_TONE_BRANDS = [
    'blue' => '#3b82f6', 'amber' => '#f59e0b', 'yellow' => '#ffee00', 'near white' => '#fafafa', 'white' => '#ffffff',
    'near black' => '#0a0a0a', 'black' => '#000000', 'grey' => '#808080', 'light grey' => '#c8c8c8', 'pale blue' => '#cfe3ff',
    'mint' => '#a7f3d0', 'red' => '#dc2626', 'green' => '#16a34a', 'navy' => '#1e3a8a', 'pink' => '#ff8fb1', 'orange' => '#ff7a00',
];

it('keeps text, button words and button shapes readable on every row', function (array $tokens): void {
    foreach (rowToneRoles(array_values(ROW_TONE_BRANDS), $tokens) as $brand => $roles) {
        foreach (RowTones::TONES as $tone) {
            $row = RowTones::for($tone, $roles);
            $where = "{$brand} on {$tone}";

            expect(ReadableColor::ratio($row['ink'], $row['bg']))->toBeGreaterThanOrEqual(4.5, "text, {$where}")
                ->and(ReadableColor::ratio($row['buttonInk'], $row['button']))->toBeGreaterThanOrEqual(4.5, "button words, {$where}")
                ->and(ReadableColor::ratio($row['outline'] ?? $row['button'], $row['bg']))->toBeGreaterThanOrEqual(3.0, "button shape, {$where}");
        }
    }
})->with([
    'the colours a new website has' => [[]],
    'a blue-black dark colour' => [['ink' => '#1f2b4d']],
    'a middling grey dark colour' => [['ink' => '#4a4a4a']],
    'a cream surface with its own tint' => [['surface' => '#fff8ec', 'color-surface-tint' => '#f3e6d0']],
]);

it('paints a row from the website’s own colours', function (): void {
    $roles = rowToneRoles(['#1e3a8a'], ['ink' => '#1f2b4d', 'surface' => '#fffdf8'])['#1e3a8a'];

    expect(RowTones::for('light', $roles))->toMatchArray(['bg' => '#fffdf8', 'ink' => '#1f2b4d', 'dark' => false, 'button' => '#1e3a8a', 'outline' => null])
        ->and(RowTones::for('brand', $roles))->toMatchArray(['bg' => '#1e3a8a', 'ink' => '#ffffff', 'dark' => true, 'button' => '#ffffff'])
        ->and(RowTones::for('dark', $roles))->toMatchArray(['bg' => '#1f2b4d', 'ink' => '#ffffff', 'dark' => true, 'button' => '#ffffff']);
});

it('draws a button that would vanish into its row in the row’s text colour', function (): void {
    $row = RowTones::for('brand', rowToneRoles(['#ffee00'])['#ffee00']);

    expect($row['bg'])->toBe('#ffee00')->and($row['dark'])->toBeFalse()->and($row['button'])->toBe($row['ink']);
});

it('takes a background it does not know for the light one, and the brand’s for the second colour', function (): void {
    $roles = rowToneRoles(['#dc2626'])['#dc2626'];

    expect(RowTones::for('neon', $roles))->toBe(RowTones::for('light', $roles))
        ->and(RowTones::for('second', $roles))->toBe(RowTones::for('brand', $roles));
});

it('uses the website’s roles as they are when a colour cannot be measured', function (): void {
    $roles = rowToneRoles(['rebeccapurple'], ['ink' => 'rgb(20 20 20)'])['rebeccapurple'];

    expect(RowTones::for('dark', $roles))->toMatchArray(['bg' => 'rgb(20 20 20)', 'ink' => '#ffffff', 'dark' => true])
        ->and(RowTones::for('light', $roles))->toMatchArray(['bg' => '#ffffff', 'ink' => 'rgb(20 20 20)', 'dark' => false, 'button' => 'rebeccapurple']);
});

it('hands the colours to the stylesheet as the row’s own properties', function (): void {
    expect(RowTones::style('light', rowToneRoles(['#1e3a8a'])['#1e3a8a']))
        ->toBe('--rw-bg:#ffffff;--rw-ink:#111111;--rw-btn:#1e3a8a;--rw-btn-ink:#ffffff;--rw-btn-line:transparent');
});

it('keeps white readable on a row over a picture, at every point of its veil, whatever the picture', function (): void {
    $roles = rowToneRoles(['#ffee00'])['#ffee00'];
    $row = RowTones::for('over', $roles);
    expect($row)->toMatchArray(['ink' => '#ffffff', 'dark' => true, 'button' => '#ffffff'])
        ->and(ReadableColor::ratio($row['buttonInk'], $row['button']))->toBeGreaterThanOrEqual(4.5);

    // the veil as it is printed, and the thicker one of a row that stays while the page scrolls
    $veils = RowTones::style('over', $roles).(string) file_get_contents(resource_path('css/sf-rows.css'));
    expect(preg_match_all('~rgb\((\d+) (\d+) (\d+) ?/ ?(0?\.\d+)\)~', strstr($veils, 'linear-gradient') ?: '', $stops, PREG_SET_ORDER))->toBeGreaterThanOrEqual(4);
    foreach ($stops as [$stop, $r, $g, $b, $alpha]) {
        if ((float) $alpha < 0.5) {
            continue; // a shadow
        }
        // over a white picture, the palest one there is
        $mixed = sprintf('#%02x%02x%02x', ...array_map(static fn (string $c): int => (int) round((float) $alpha * (int) $c + (1 - (float) $alpha) * 255), [$r, $g, $b]));
        expect(ReadableColor::ratio('#ffffff', $mixed))->toBeGreaterThanOrEqual(4.5, $stop)
            // and no paler than the ground the row's colours are worked out on
            ->and(ReadableColor::ratio('#ffffff', $mixed))->toBeGreaterThanOrEqual(ReadableColor::ratio('#ffffff', $row['bg']) - 0.1, $stop);
    }
});
