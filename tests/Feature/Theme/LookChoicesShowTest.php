<?php

declare(strict_types=1);

use App\Modules\Admin\Support\BlockKinds;
use App\Modules\Admin\Support\Builder\LookRows;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteModule;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Components\BlockReference;
use App\Modules\Theme\Components\ComponentRegistry;
use App\Modules\Theme\Components\ListDisplay;
use App\Modules\Theme\Components\SectionComponent;
use App\Modules\Theme\Components\StyleProps;
use App\Modules\Theme\Rendering\BlockStyles;
use Illuminate\Support\Facades\View;
use Tests\Fixtures\StorefrontCards;

/*
 * Every choice the builder's «Trình bày» shows for a block changes what a visitor sees: the drawn HTML
 * differs, each class that makes the difference has a rule in a stylesheet the page loads, and a colour
 * set reaches a block that paints its own ground. The choices are read from what the panel reads
 * (StyleProps, LookRows); the block is drawn with sample content made from its schema.
 */

/**
 * Classes with no rule of their own (rules scoped to an article's prose or the partners band aside):
 * each marks a default look or a kind, or wraps elements that carry the rules.
 */
const LOOK_SHOW_UNSTYLED = [
    'about__cta-arrow', 'contact--cards', 'cta__copy', 'cta__inner', 'sf-band--none', 'sf-cards', 'sf-faq__list--1',
    'sf-cards--icon', 'sf-cards--job', 'sf-cards--news', 'sf-cards--product-overlay', 'sf-cards--project', 'sf-jobs',
    'sf-gallery--overlay', 'sf-gallery__list--2', 'sf-qlinks__list--grid-2x2', 'sf-rail__list--grid', 'sf-zigzag',
];

/** @return list<array{selector: string, body: string}> every style rule of a stylesheet, media queries opened */
function lookShowRules(string $file): array
{
    static $cache = [];

    return $cache[$file] ??= (function () use ($file): array {
        $css = (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents(base_path($file)));
        preg_match_all('~([^{};]+)\{([^{}]*)\}~', $css, $matches, PREG_SET_ORDER);
        $rules = [];
        foreach ($matches as [, $list, $body]) {
            // a comma inside brackets belongs to its selector
            foreach (preg_split('~,(?![^(]*\))~', trim($list)) ?: [] as $selector) {
                $rules[] = ['selector' => trim($selector), 'body' => $body];
            }
        }

        return $rules;
    })();
}

/** @return list<string> the classes the storefront's motion script puts on a section or looks for */
function lookShowScripted(): array
{
    static $classes = null;
    if ($classes === null) {
        preg_match_all('~sf-s--[a-z-]*[a-z]~', (string) file_get_contents(resource_path('js/sections.js')), $matches);
        $classes = array_values(array_unique($matches[0]));
    }

    return $classes;
}

/** @return list<string> the classes of the HTML */
function lookShowClasses(string $html): array
{
    preg_match_all('~\sclass="([^"]*)"~', $html, $matches);

    return array_values(array_unique(preg_split('~\s+~', implode(' ', $matches[1]), -1, PREG_SPLIT_NO_EMPTY) ?: []));
}

/** Whether a page with these classes can match the selector (the order of the elements is not checked). */
function lookShowMatches(string $selector, array $classes): bool
{
    do {
        $before = $selector;
        $selector = (string) preg_replace('~:not\((?:[^()]|\([^()]*\))*\)~', '', $selector);
    } while ($selector !== $before);
    while (preg_match('~:(?:is|where)\(((?:[^()]|\([^()]*\))*)\)~', $selector, $group) === 1) {
        $any = array_filter(explode(',', $group[1]), static fn (string $option): bool => lookShowMatches(trim($option), $classes));
        if ($any === []) {
            return false;
        }
        $selector = str_replace($group[0], '', $selector);
    }
    preg_match_all('~\[class\*=["\']([^"\']+)["\']\]~', $selector, $parts);
    foreach ($parts[1] as $part) {
        if (array_filter($classes, static fn (string $class): bool => str_contains($class, $part)) === []) {
            return false;
        }
    }
    preg_match_all('~\.([A-Za-z_][A-Za-z0-9_-]*)~', (string) preg_replace('~\[[^\]]*\]~', '', $selector), $named);

    return array_diff($named[1], $classes) === [];
}

/** @return list<array{selector: string, body: string}> the rules of the files the page loads that can match it */
function lookShowApplying(string $html): array
{
    static $cache = [];
    $classes = [...lookShowClasses($html), ...lookShowScripted()];
    $files = ['resources/css/storefront.css', ...BlockStyles::needed($html)];
    $key = implode(' ', [...$classes, ...$files]);
    if (isset($cache[$key])) {
        return $cache[$key];
    }
    $rules = [];
    foreach ($files as $file) {
        foreach (lookShowRules($file) as $rule) {
            if (lookShowMatches($rule['selector'], $classes)) {
                $rules[] = $rule;
            }
        }
    }

    return $cache[$key] = $rules;
}

function lookShowNames(string $selector, string $class): bool
{
    if (preg_match('~\.'.preg_quote($class, '~').'(?![A-Za-z0-9_-])~', $selector) === 1) {
        return true;
    }
    preg_match_all('~\[class\*=["\']([^"\']+)["\']\]~', $selector, $parts);

    return array_filter($parts[1], static fn (string $part): bool => str_contains($class, $part)) !== [];
}

/** A colour set reaches the block: one of its own rules reads a role, or it stands on the page's ground. */
function lookShowTakesSet(string $html, string $section): bool
{
    $own = lookShowClasses($section);
    preg_match('~<(?!script|style|template|link|meta)[a-z][^>]*?\sclass="([^"]*)"~', $section, $root);
    $rootClasses = preg_split('~\s+~', $root[1] ?? '', -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $paints = false;
    foreach (lookShowApplying($html) as $rule) {
        $named = array_filter($own, static fn (string $class): bool => lookShowNames($rule['selector'], $class));
        // painted with a role, not only handed on in a variable of its own
        if ($named !== [] && preg_match('~(?:^|;)\s*(?!--)[a-z-]+\s*:[^;]*var\(--s(?:ch|f-plain)-~', $rule['body']) === 1) {
            return true;
        }
        $subject = (string) preg_replace('~^.*[\s>+\~](?![^(]*\))~', '', $rule['selector']);
        if (preg_match('~(?:^|;)\s*background(?:-color)?\s*:(?!\s*(?:none|transparent))~', $rule['body']) === 1
            && array_filter($rootClasses, static fn (string $class): bool => $subject === '.'.$class) !== []) {
            $paints = true;
        }
    }

    return ! $paints;
}

/** How strongly a selector binds: its classes, attributes and states first, then its tags. */
function lookShowWeight(string $selector): int
{
    $selector = (string) preg_replace('~:where\((?:[^()]|\([^()]*\))*\)|::[a-z-]+~', '', $selector);
    while (preg_match('~:(?:is|not)\(([^()]*)\)~', $selector, $group) === 1) {
        // the strongest of the options counts
        $options = explode(',', $group[1]);
        usort($options, static fn (string $a, string $b): int => lookShowWeight($b) <=> lookShowWeight($a));
        $selector = str_replace($group[0], ' '.$options[0].' ', $selector);
    }

    return 100 * (int) preg_match_all('~\.[A-Za-z_-]|\[|:[a-z]~', $selector) + (int) preg_match_all('~(?<![\w.:#\[="\'-])[a-z][a-z0-9]*~', $selector);
}

/** The rule that wins on an element, of those whose body matches: the strongest, then the last loaded. */
function lookShowWinner(array $rules, DOMElement $element, string $body): ?array
{
    $own = static fn (DOMElement $of): array => preg_split('~\s+~', $of->getAttribute('class'), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $around = [];
    for ($outer = $element; $outer instanceof DOMElement; $outer = $outer->parentNode) {
        $around = [...$around, ...$own($outer)];
    }
    $winner = null;
    foreach ($rules as $rule) {
        if (preg_match($body, $rule['body']) !== 1) {
            continue;
        }
        $last = (string) preg_replace('~^.*[\s>+\~](?![^(]*\))~', '', $rule['selector']);
        if (lookShowMatches($last, $own($element)) && lookShowMatches($rule['selector'], $around)
            && (preg_match('~^(?::(?:is|where)\()?([a-z][a-z0-9]*(?:\s*,\s*[a-z][a-z0-9]*)*)(?=$|[).:\[])~', $last, $tags) !== 1
                || in_array($element->tagName, preg_split('~\s*,\s*~', $tags[1]) ?: [], true))
            && lookShowWeight($rule['selector']) >= ($winner['weight'] ?? 0)) {
            $winner = $rule + ['weight' => lookShowWeight($rule['selector'])];
        }
    }

    return $winner;
}

/**
 * Whether some words of the block follow the alignment, or the width, that a look class of its wrapper sets:
 * going up from the words, no element comes first that aligns them itself, or that holds them in a narrower
 * column of its own in the middle. (An element whose winning rule is the look's own follows it.)
 */
function lookShowWordsFollow(string $html, string $property, string $look): bool
{
    $rules = lookShowApplying($html);
    $sets = '~(?:^|;)\s*'.$property.'\s*:(?!\s*inherit)~';
    $page = new DOMDocument;
    @$page->loadHTML('<?xml encoding="UTF-8"><body>'.$html.'</body>');
    foreach ((new DOMXPath($page))->query('//text()[normalize-space() and not(ancestor::script or ancestor::style or ancestor::template or ancestor::noscript or ancestor::button)]') ?: [] as $words) {
        $follows = true;
        for ($element = $words->parentNode; $element instanceof DOMElement && $element->tagName !== 'body'; $element = $element->parentNode) {
            $classes = ' '.$element->getAttribute('class').' ';
            if (str_contains($classes, ' sf-s ')) {
                break;
            }
            $rule = lookShowWinner($rules, $element, $sets);
            if ($rule !== null && lookShowNames($rule['selector'], $look)) {
                break;
            }
            $free = $rule === null || ($property === 'max-width' && (preg_match('~max-width\s*:\s*none~', $rule['body']) === 1
                || preg_match('~margin[a-z-]*\s*:[^;]*\bauto\b~', lookShowWinner($rules, $element, '~(?:^|;)\s*margin(?:-inline|-left)?\s*:~')['body'] ?? '') !== 1));
            if (str_contains($classes, ' sr-only ') || ! $free) {
                $follows = false;
                break;
            }
        }
        if ($follows) {
            return true;
        }
    }

    return false;
}

/**
 * Sample content for every field of a schema: eight items in a list (or as many as it takes), every
 * other item without a picture.
 *
 * @param  array<string, mixed>  $schema
 * @return array<string, mixed>
 */
function lookShowSample(array $schema, int $at = 0): array
{
    $props = [];
    foreach ($schema as $key => $spec) {
        $value = match ($spec['type'] ?? null) {
            'text', 'textarea' => $key === 'icon' ? 'shield' : 'Mẫu '.$key,
            'html' => '<p>Mẫu</p>',
            'url' => match (true) {
                ($spec['video'] ?? false) === true => 'https://youtu.be/dQw4w9WgXcQ',
                str_contains($key, 'phone'), $key === 'zalo' => '0912345678',
                str_contains($key, 'email') => 'mau@example.com',
                default => '/lien-he',
            },
            'image' => $at % 2 === 0 ? 'https://files.test/mau.webp' : null,
            'int' => $spec['default'] ?? 3,
            'enum' => $spec['default'] ?? null,
            'list' => array_map(
                static fn (int $i): mixed => isset($spec['of']['type']) ? 'Mẫu '.$i : lookShowSample($spec['of'], $i),
                range(0, min($spec['max'] ?? 8, 8) - 1),
            ),
            default => null,
        };
        if ($value !== null && ! ($spec['replaced'] ?? false) && ($spec['group'] ?? null) !== 'style' && ($spec['group'] ?? null) !== 'heading') {
            $props[$key] = $value;
        }
    }

    return $props;
}

/** The content the data-bound blocks read: a site with posts or products, and branches; returns its id. */
function lookShowSite(string $type): int
{
    StorefrontCards::reset();
    StorefrontCards::pinMediaConfig();
    $siteId = StorefrontCards::site();
    app(Tenancy::class)->enter($siteId, function () use ($type): void {
        $photo = StorefrontCards::media('mau');
        $news = StorefrontCards::news();
        $goods = StorefrontCards::category('Sản phẩm', 'san-pham', vocabulary: 'product_cat');
        StorefrontCards::catalog($goods);
        if ($type === 'hero_slider') {
            // the list beside the slides: two categories, one with a picture, and the product a list needs
            SiteModule::query()->updateOrCreate(['module_key' => 'catalog'], ['enabled' => true]);
            StorefrontCards::category('Có ảnh', 'co-anh', $goods, vocabulary: 'product_cat')->update(['cover_media_id' => $photo->id]);
            StorefrontCards::category('Không ảnh', 'khong-anh', $goods, vocabulary: 'product_cat');
            StorefrontCards::product('Hàng', 'hang', $goods, $photo);
        }
        foreach (range(1, 8) as $n) {
            match ($type) {
                'product_grid' => StorefrontCards::product('Hàng '.$n, 'hang-'.$n, $goods, $photo, summary: 'Tóm tắt'),
                default => StorefrontCards::post($news, 'Bài '.$n, 'bai-'.$n, excerpt: 'Tóm tắt', cover: $photo),
            };
        }
        SiteSetting::query()->create(['group_name' => 'storefront', 'key' => 'footer', 'value' => ['factories' => [
            ['key' => 'mot', 'title' => 'Xưởng Một', 'address' => 'Hà Nội', 'maps_query' => 'Hà Nội', 'image_media_id' => $photo->id],
            ['key' => 'hai', 'title' => 'Xưởng Hai', 'address' => 'Đà Nẵng', 'maps_query' => 'Đà Nẵng'],
        ]]]);
    });

    return $siteId;
}

/**
 * One block as the page draws it below the first one: the section, and the section inside its look wrapper.
 *
 * @param  array<string, mixed>  $props
 * @return array{section: string, html: string, count: int}
 */
function lookShowDraw(string $type, array $props, ?int $siteId): array
{
    $registry = app(ComponentRegistry::class);
    $component = $registry->get($type);
    $draw = function () use ($component, $type, $props, $registry): array {
        // the heading anchors and numbers of one page start afresh
        request()->attributes->replace([]);
        $sample = [['title' => 'Mẫu', 'name' => 'Mẫu', 'url' => '/lien-he', 'href' => '/lien-he', 'image' => 'https://files.test/mau.webp', 'date' => '01/10/2026', 'datetime' => '2026-10-01', 'count' => 3]];
        $data = $component->data($props);
        $section = View::make($component->view(), $data + [
            'srcsets' => [], 'thumbs' => [], 'alts' => [], 'dims' => [],
            'sfSlot' => ['recent' => $sample, 'categories' => $sample, 'posts' => $sample, 'contact' => []],
        ])->render();
        $image = ($props['bg'] ?? null) === 'image' ? ($props['bg_image'] ?? null) : null;
        $wrapper = StyleProps::wrapper($props, $type, false, $image, $registry->slotOnly($type));
        $html = $wrapper === null ? $section : View::make('theme::partials.sf-section', ['wrapper' => $wrapper, 'section' => $section, 'srcset' => null, 'eager' => false])->render();

        return ['section' => $section, 'html' => $html, 'count' => count($data['items'] ?? $data['branches'] ?? range(1, 8))];
    };
    static $cache = [];

    return $cache[serialize([$type, $props, $siteId])] ??= $siteId === null ? $draw() : app(Tenancy::class)->enter($siteId, $draw);
}

/**
 * The choices of the look every block shares, as the panel writes them, the ones that say what the
 * block already does left out.
 *
 * @param  array<string, mixed>  $props
 * @return array<string, array{from: array<string, mixed>, to: array<string, mixed>, idle?: bool}>
 */
function lookShowShared(string $type, array $props): array
{
    $registry = app(ComponentRegistry::class);
    $schema = $registry->schemaFor($type);
    $takes = static fn (string $key): bool => ($schema[$key] ?? null) === (StyleProps::SCHEMA[$key] ?? false);
    $photo = $takes('bg_image') && $takes('overlay') ? ['bg' => 'image', 'bg_image' => 'https://files.test/nen.webp'] + $props : null;
    $now = StyleProps::motion($props, $type, false, $registry->slotOnly($type));

    $choices = $photo === null ? [] : ['bg=image' => ['from' => $props, 'to' => $photo]];
    foreach (StyleProps::CHOICES as $prop => $values) {
        if (! $takes($prop === 'spacing' ? 'spacing_top' : $prop) || ($prop === 'overlay' && $photo === null)) {
            continue;
        }
        foreach ($values as $value) {
            if ($value === (StyleProps::SCHEMA[$prop]['default'] ?? null) && ! in_array($prop, ['scheme', 'motion'], true)) {
                continue;
            }
            if ($prop === 'motion' && in_array($value, ['auto', $now], true)) {
                continue;
            }
            $from = $prop === 'overlay' ? $photo : $props;
            $to = match ($prop) {
                'scheme' => ['bg' => 'scheme', 'scheme' => $value],
                'spacing' => ['spacing_top' => $value, 'spacing_bottom' => $value],
                default => [$prop => $value],
            };
            $choices["{$prop}={$value}"] = ['from' => $from, 'to' => $to + $from, 'idle' => LookRows::idle($type, $prop, $value, $from)];
        }
    }

    return $choices;
}

/**
 * Whether the two draw the same list: a choice that names what `auto` already resolves to.
 *
 * @param  array<string, mixed>  $from
 * @param  array<string, mixed>  $to
 * @param  int  $count  the items the block draws
 */
function lookShowSameList(string $type, array $from, array $to, int $count): bool
{
    $kind = ListDisplay::kind($type, $from);
    if ($kind === null || $kind !== ListDisplay::kind($type, $to)) {
        return false;
    }
    $plan = ListDisplay::plan($kind, $from, $count, $count);

    return $plan !== null && $plan === ListDisplay::plan($kind, $to, $count, $count);
}

/**
 * The choices of the block's own schema on «Trình bày» (LookRows), under each of its layouts.
 *
 * @param  array<string, mixed>  $props
 * @return list<array{name: string, from: array<string, mixed>, to: array<string, mixed>}>
 */
function lookShowOwn(string $type, array $props, ?int $siteId): array
{
    $schema = app(ComponentRegistry::class)->schemaFor($type);
    $layout = LookRows::layout($type, $schema, $props);
    $bases = [$props];
    foreach ($layout['options'] ?? [] as $option) {
        $bases[] = [$layout['prop'] => $option['value']] + $props;
    }

    $choices = [];
    foreach ($bases as $base) {
        $rows = [
            ...array_filter([LookRows::layout($type, $schema, $base)]),
            ...LookRows::choices($type, $schema, $base),
            ...LookRows::display($type, $schema, $base),
            ...($type === 'partners' ? [LookRows::logoSizes($base)] : []),
        ];
        foreach ($rows as $row) {
            foreach ($row['options'] as $option) {
                $kept = LookRows::kept($type, $row['prop'], $schema[$row['prop']] ?? [], $option['value']) ?? $option['value'];
                $to = [$row['prop'] => $kept] + $base;
                if ($option['value'] === $row['now'] || lookShowSameList($type, $base, $to, lookShowDraw($type, $base, $siteId)['count'])) {
                    continue;
                }
                $choices[] = ['name' => "{$row['prop']}={$option['value']}", 'from' => $base, 'to' => $to];
            }
        }
    }

    return $choices;
}

/** Why a choice does not reach the visitor, or null when it does. */
function lookShowFault(string $type, string $name, array $from, array $to, ?int $siteId): ?string
{
    $before = lookShowDraw($type, $from, $siteId);
    $after = lookShowDraw($type, $to, $siteId);
    if ($before['html'] === $after['html']) {
        return 'the HTML does not change';
    }
    $added = array_diff(lookShowClasses($after['html']), lookShowClasses($before['html']), LOOK_SHOW_UNSTYLED);
    $page = $added !== [] ? $after : $before;
    $differ = $added !== [] ? $added : array_diff(lookShowClasses($before['html']), lookShowClasses($after['html']), LOOK_SHOW_UNSTYLED);
    $rules = lookShowApplying($page['html']);
    foreach (array_diff($differ, lookShowScripted()) as $class) {
        if (array_filter($rules, static fn (array $rule): bool => lookShowNames($rule['selector'], $class)) === []) {
            return "no rule for .{$class} applies to the block";
        }
    }
    if (str_starts_with($name, 'scheme=') && ! lookShowTakesSet($after['html'], $after['section'])) {
        return 'no rule of the block reads a colour role and it paints its own ground';
    }
    if ($name === 'align=center' && ! lookShowWordsFollow($after['html'], 'text-align', 'sf-s--a-center')) {
        return 'all words of the block are aligned by its own rules';
    }
    if ($name === 'width=full' && ! lookShowWordsFollow($after['html'], 'max-width', 'sf-s--w-full')) {
        return 'all words of the block keep a column of their own';
    }

    return null;
}

/** The kinds the builder names, one case each. */
// A shared block draws the blocks it holds, so it has no look to try here.
dataset('look choice block types', array_values(array_diff(array_keys((new ReflectionClassConstant(BlockKinds::class, 'KINDS'))->getValue()), [BlockReference::TYPE])));

it('covers every block type that has a look of its own', function (): void {
    $types = array_values(array_diff(app(ComponentRegistry::class)->types(), [BlockReference::TYPE]));

    expect(array_values(array_diff($types, array_keys((new ReflectionClassConstant(BlockKinds::class, 'KINDS'))->getValue()))))->toBe([]);
});

it('names as unstyled only classes no stylesheet has', function (): void {
    $selectors = [];
    foreach (['resources/css/storefront.css', ...array_keys(BlockStyles::FILES)] as $file) {
        $selectors = [...$selectors, ...array_column(lookShowRules($file), 'selector')];
    }
    $selectors = preg_grep('~\.(?:sf-prose--article|partners)(?![A-Za-z0-9_-])~', $selectors, PREG_GREP_INVERT) ?: [];
    foreach (LOOK_SHOW_UNSTYLED as $class) {
        expect(preg_grep('~\.'.preg_quote($class, '~').'(?![A-Za-z0-9_-])~', $selectors))->toBe([], $class);
    }
});

it('shows the visitor every choice «Trình bày» offers', function (string $type): void {
    $registry = app(ComponentRegistry::class);
    app()->setLocale('vi');
    $data = ! $registry->get($type) instanceof SectionComponent;
    $siteId = $data ? lookShowSite($type) : null;
    $schema = $registry->schemaFor($type);
    $props = lookShowSample($registry->get($type)->schema());
    if ($data) {
        $props = $type === 'hero_slider' ? ['cat_from' => 'cats'] + $props : array_intersect_key($props, ['heading' => true, 'variant' => true]) + match ($type) {
            'entry_grid' => ['taxonomy_slug' => 'tin-tuc'],
            'product_grid' => ['taxonomy_slug' => 'san-pham'],
            default => [],
        };
    }
    if (isset($schema['layout']) && ($schema['layout']['group'] ?? null) === 'display' && ! ListDisplay::applies($props)) {
        $props = ListDisplay::begin($type, $props, false);
    }

    expect(trim(lookShowDraw($type, $props, $siteId)['section']))->not->toBe('', "{$type} draws nothing with its sample content");

    // once with every field filled and once without the block's own pictures: a choice may need either
    $bare = array_diff_key($props, array_filter($registry->get($type)->schema(), static fn (array $spec): bool => ($spec['type'] ?? null) === 'image'));
    $faults = [];
    $reached = [];
    $hidden = [];
    foreach ($bare === $props ? [$props] : [$props, $bare] as $sample) {
        $choices = lookShowOwn($type, $sample, $siteId);
        foreach (lookShowShared($type, $sample) as $name => $choice) {
            $choices[] = ['name' => $name] + $choice;
        }
        // what one of the block's layouts leaves out is tried under that layout
        $layout = LookRows::layout($type, $schema, $sample);
        foreach ($layout['options'] ?? [] as $option) {
            foreach (lookShowShared($type, [$layout['prop'] => $option['value']] + $sample) as $name => $choice) {
                if ($choice['idle'] ?? false) {
                    $choices[] = ['name' => $name] + $choice;
                } elseif (in_array($name, ['align=center', 'width=full'], true)
                    && ($fault = lookShowFault($type, $name, $choice['from'], $choice['to'], $siteId)) !== null) {
                    // these two stop at what a layout sets itself: one layout does not speak for another
                    $faults["{$name} under {$option['value']}"] = $fault;
                }
            }
        }
        foreach ($choices as $choice) {
            $fault = lookShowFault($type, $choice['name'], $choice['from'], $choice['to'], $siteId);
            if ($choice['idle'] ?? false) {
                // the panel leaves it out: that is right only while it changes nothing
                $hidden[$choice['name']] = ($hidden[$choice['name']] ?? true) && $fault !== null;
            } elseif ($fault === null) {
                $reached[$choice['name']] = true;
            } else {
                $faults[$choice['name']] ??= $fault;
            }
        }
    }

    expect(array_diff_key($faults, $reached))->toBe([], "{$type} has choices that do not reach the visitor: give the class a rule in the block's stylesheet, or list it in LOOK_SHOW_UNSTYLED (needs no rule), or leave the choice out of the panel (LookRows::idle)")
        ->and(array_keys($hidden, false, true))->toBe([], "{$type} hides choices that do reach the visitor")
        // the panel's sentence about the widths is not said where «Tràn viền» does nothing
        ->and(isset($hidden['width=full']) && LookRows::widerOnly($type, []))->toBeFalse();
})->with('look choice block types');

it('says the widths differ on a wider screen only for a block that really grows there', function (string $type, array $props, bool $grows): void {
    expect(LookRows::widerOnly($type, $props))->toBe($grows);
})->with([
    'words' => ['richtext', [], true],
    'questions that fold keep a reading column' => ['faq', [], false],
    'questions shown open fill the column' => ['faq', ['style' => 'open'], true],
    'the standard player keeps its width' => ['video', [], false],
    'the wide player fills the column' => ['video', ['player_width' => 'wide'], true],
    'a heading at the left stands at the edge' => ['faq', ['heading' => 'Hỏi đáp', 'heading_align' => 'left'], true],
    'an alignment without a heading' => ['faq', ['heading_align' => 'left'], false],
]);

it('widens a player and a list of questions once something in them leaves their own column', function (string $type, array $with): void {
    $registry = app(ComponentRegistry::class);
    app()->setLocale('vi');
    $props = ['caption' => '', ...$with] + lookShowSample($registry->get($type)->schema());

    expect(LookRows::idle($type, 'width', 'full', $props))->toBeFalse()
        ->and(lookShowFault($type, 'width=full', $props, ['width' => 'full'] + $props, null))->toBeNull();
})->with([
    'questions shown open' => ['faq', ['style' => 'open']],
    'questions under a heading at the left' => ['faq', ['heading_align' => 'left']],
    'the wide player' => ['video', ['player_width' => 'wide']],
    'a player under a heading at the left' => ['video', ['heading_align' => 'left']],
    'a player over a line' => ['video', ['caption' => 'Nguồn: kênh của công ty']],
]);

it('keeps the widest column away from a player and questions that stay in their own', function (string $type, array $with): void {
    app()->setLocale('vi');
    $props = [...lookShowSample(app(ComponentRegistry::class)->get($type)->schema()), ...$with];

    expect(LookRows::idle($type, 'width', 'full', $props))->toBeTrue()
        ->and(lookShowFault($type, 'width=full', $props, ['width' => 'full'] + $props, null))->toBe('all words of the block keep a column of their own');
})->with([
    'questions that fold, under a heading in the middle' => ['faq', ['style' => 'accordion', 'heading_align' => 'center']],
    'the standard player with no line under it' => ['video', ['player_width' => 'standard', 'heading_align' => 'center', 'caption' => '']],
]);

it('knows a rule that names only tags from one that reaches every element', function (): void {
    $page = new DOMDocument;
    $page->loadHTML('<div class="box"><p>a</p><span>b</span></div>');
    $rule = ['selector' => '.box :is(p, ul)', 'body' => 'max-width: 10rem'];
    $find = static fn (string $tag): ?array => lookShowWinner([$rule], $page->getElementsByTagName($tag)->item(0), '~max-width~');

    expect($find('p'))->not->toBeNull()->and($find('span'))->toBeNull();
});

it('knows whether a member gave the block an edge that shows its corners', function (array $props, bool $edge): void {
    expect(LookRows::edgeChosen($props))->toBe($edge);
})->with([
    'nothing chosen' => [[], false],
    'the page\'s own colour' => [['bg' => 'scheme', 'scheme' => 'light'], false],
    'a colour set' => [['bg' => 'scheme', 'scheme' => 'soft'], true],
    'a set no longer listed, drawn as the page\'s own' => [['bg' => 'scheme', 'scheme' => 'gone'], false],
    'a set kept while the ground is off' => [['scheme' => 'dark'], false],
    'a photo' => [['bg' => 'image', 'bg_image' => 5], true],
    'a photo band without its photo' => [['bg' => 'image', 'bg_image' => null], false],
    'a shadow' => [['shadow' => 'soft'], true],
    'a ground from an older layout' => [['bg' => 'dark'], false],
]);

it('leaves out a choice that would do nothing, and keeps one the block already holds', function (string $type, string $prop, string $value, array $props, bool $idle): void {
    expect(LookRows::idle($type, $prop, $value, $props))->toBe($idle);
})->with([
    'a side box fills its column' => ['recent_posts', 'width', 'narrow', [], true],
    'a side box takes a set' => ['recent_posts', 'scheme', 'dark', [], false],
    'a side box with a ground of its own' => ['consult', 'scheme', 'dark', [], true],
    'the same box, the set it already holds' => ['consult', 'scheme', 'soft', ['scheme' => 'soft'], false],
    'the same box, the set that takes it back' => ['consult', 'scheme', 'light', ['scheme' => 'soft'], false],
    'the same box, one more set' => ['consult', 'scheme', 'dark', ['scheme' => 'soft'], true],
    'a photo no one would see behind the box' => ['consult', 'bg_image', '', [], true],
    'a photo the box already holds' => ['consult', 'bg_image', '', ['bg_image' => 5], false],
    'a photo behind another block' => ['features', 'bg_image', '', [], false],
    'the slider is edge to edge' => ['hero_slider', 'width', 'full', [], true],
    'the slider with a narrow text' => ['hero_slider', 'width', 'narrow', [], false],
    'the slider with a narrow text is not offered the widest' => ['hero_slider', 'width', 'full', ['width' => 'narrow'], true],
    'the whole width row of the slider' => ['hero_slider', 'width', '', [], false],
    'the plain call to action' => ['cta', 'width', 'full', [], true],
    'the call to action with numbers beside it' => ['cta', 'width', 'full', ['side' => 'stats', 'side_items' => [['value' => '15', 'label' => 'năm']]], false],
    'the same without a number yet' => ['cta', 'width', 'full', ['side' => 'stats', 'side_items' => []], true],
    'numbers kept from before, not shown' => ['cta', 'width', 'full', ['side_items' => [['value' => '15', 'label' => 'năm']]], true],
    'the split call to action' => ['cta', 'width', 'full', ['variant' => 'split'], false],
    'the card call to action' => ['cta', 'width', 'full', ['variant' => 'card'], false],
    'any other block' => ['features', 'width', 'full', [], false],
    'questions that fold keep their column' => ['faq', 'width', 'full', [], true],
    'questions that fold, in a narrower one' => ['faq', 'width', 'narrow', [], false],
    'questions shown open' => ['faq', 'width', 'full', ['style' => 'open'], false],
    'questions with their heading at the left' => ['faq', 'width', 'full', ['heading' => 'Hỏi đáp', 'heading_align' => 'left'], false],
    'questions with an alignment but no heading' => ['faq', 'width', 'full', ['heading_align' => 'left'], true],
    'the standard player' => ['video', 'width', 'full', [], true],
    'the wide player' => ['video', 'width', 'full', ['player_width' => 'wide'], false],
    'the standard player with a line under it' => ['video', 'width', 'full', ['caption' => 'Nguồn: kênh của công ty'], false],
    'a player with its heading at the left' => ['video', 'width', 'full', ['heading' => 'Phim', 'heading_align' => 'left'], false],
    'words the block aligns itself' => ['page_header', 'align', '', [], true],
    'the same, an alignment it already holds' => ['page_header', 'align', '', ['align' => 'center'], false],
    'points with an icon above, each centred' => ['features', 'align', 'center', ['variant' => 'icon-cards'], true],
    'points as plain cards' => ['features', 'align', 'center', [], false],
    'posts as icon cards' => ['entry_grid', 'align', 'center', ['variant' => 'icon-cards'], true],
    'posts as a plain list' => ['entry_grid', 'align', 'center', [], false],
]);

it('draws the alignment and the decoration chosen for the heading of a plain list', function (): void {
    $draw = static fn (array $props): string => View::make('theme::sections.entry_grid', ['props' => ['heading' => 'Tin tức'] + $props, 'items' => [], 'variant' => 'list'])->render();

    // none chosen: the heading the list always had
    expect($draw([]))->toContain('<h2 class="entry-grid__heading">Tin tức</h2>')->not->toContain('sf-section-head')
        ->and($draw(['heading_align' => 'center']))->toContain('<div class="sf-section-head">')->not->toContain('entry-grid__heading')
        ->and($draw(['heading_decor' => 'inherit']))->toBe($draw([]))
        // a decoration alone leaves the heading at the left, where it stood
        ->and($draw(['heading_decor' => 'none']))->toContain('<div class="sf-section-head sf-section-head--left">')->not->toContain('sf-section-head__rule')
        ->and(LookRows::headingLeft('entry_grid', [], false))->toBeTrue()
        ->and(LookRows::headingLeft('entry_grid', [], true))->toBeFalse()
        ->and(LookRows::headingLeft('entry_grid', ['variant' => 'news-cards'], false))->toBeFalse()
        ->and(LookRows::headingLeft('product_grid', [], false))->toBeTrue();
});
