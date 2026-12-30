<?php

declare(strict_types=1);

namespace App\Modules\Cms\Queries;

use App\Modules\Cms\Components\EntryGridComponent;
use App\Modules\Cms\Enums\EntryStatus;
use App\Modules\Cms\Models\ContentBlock;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryDraft;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Models\TaxonomyTranslation;
use App\Modules\Cms\Routing\PathBuilder;
use App\Modules\Cms\Support\AnchorHost;
use App\Modules\Cms\Support\GridCategoryKey;
use App\Modules\Cms\Support\HiddenSections;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Cms\Support\TemplateSamples;
use App\Modules\Forms\Models\Form;
use App\Modules\Media\Models\Media;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Entitlement\PlanWrites;
use App\Modules\Theme\Components\ButtonLink;
use App\Modules\Theme\Components\ComponentRegistry;
use App\Modules\Theme\Components\DrawsPickedList;
use App\Modules\Theme\Components\HiddenBlocks;
use App\Modules\Theme\Components\ItemFields;
use App\Modules\Theme\Components\ListDisplay;
use App\Modules\Theme\Components\MapLink;
use App\Modules\Theme\Components\SectionProps;
use App\Modules\Theme\Components\SlideButtons;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * «Kiểm tra trước khi đăng» (board 27 `preflight`, owner 01/12): what a page's blocks still hold that
 * should not go on the website. One set of rules for the builder's list («Trước khi đăng: N lỗi phải sửa ·
 * M mục nên xem»), the editor's «Chưa đăng được» and every road that puts content live
 * (PublishBlockedException); saving a draft never asks.
 *
 * Errors (`err`) stop publishing:
 *   - a template's sample text still word for word, or a figure / a price still at the template's value;
 *   - a placeholder still to fill in («[Mã số doanh nghiệp]»);
 *   - a reference that leads nowhere: a form that is gone or switched off, «Danh sách bài» with no
 *     category or one that is gone, a shared block that was deleted, a map that is not a Google Maps link.
 * Items to look at (`warn`) never stop it: the template's texts that may be true of the business, Vietnamese
 * left in another language's version (owner 01/12: a reminder, not a stop), a picture with no description,
 * a button with nowhere to go, a link to a place (#anchor) the page does not have (PageAnchors), a link to
 * a page the website does not have, a shared block still a draft or without this language, a background
 * video with no picture before it, more than one Hero, a hand-picked list of posts or products that draws
 * nothing, a language with no content or with every block hidden.
 *
 * What the save already refuses (a type the website does not know, an unsafe link, a malformed button,
 * a block only a slot may hold) cannot be in a stored body, so it is not checked again.
 *
 * At most eight queries, each only when a block needs it, all inside the site's RLS: picture descriptions,
 * forms, categories, addresses, shared blocks and their languages (two), hand-picked posts, hand-picked products
 * (the errors alone: at most four). The website's settings may add their own read, once per request. A link to a
 * place none of the page's own blocks is asks PageAnchors, which may read the shared blocks' bodies and the layout's
 * slots. While the plans decide what a website shows, that is asked too (HiddenSections: at most three more). The
 * platform's name, which the sample texts carry, may add one read when its shared copy (PlatformBrand) has run out.
 *
 * @phpstan-type Item array{level: 'err'|'warn', locale: string, index: int|null, text: string, at?: string}
 */
final readonly class PublishChecklist
{
    /** The language the templates are written in. */
    public const string TEMPLATE_LOCALE = 'vi';

    /** The builder shows this many items at most (board 27). */
    public const int SHOWN = 30;

    /** Block types drawing the page's main heading (H1). */
    private const array HERO = ['hero', 'hero_slider'];

    /** Keys a text is never read in for language (a link, a picture, a setting): board 27 `viRatio`. */
    private const string TECHNICAL = '/(^|_)(url|href|link|image|img|icon|id|key|kind|variant|bg|scheme|align|anchor|style|layout|source|columns|width|motion|corner|shadow|overlay)$/i';

    /** Vietnamese words with no letter of their own (board 27 `viRatio`). */
    private const array VI_WORDS = ['và', 'các', 'cho', 'của', 'những', 'với', 'được', 'là', 'có', 'không', 'khách', 'hàng', 'năm', 'theo', 'trong', 'một', 'người', 'phẩm', 'công', 'ty', 'chúng', 'tôi', 'bạn', 'nhà', 'máy', 'giá', 'gói', 'tư', 'vấn'];

    public function __construct(
        private ComponentRegistry $components,
        private TemplateSamples $samples,
        private PageAnchors $places,
        private LegalDocumentSection $documents,
    ) {}

    /** Whether an error refuses publishing (config cms.publish_check.enforce); the list shows either way. */
    public static function enforced(): bool
    {
        return config('cms.publish_check.enforce') === true;
    }

    /**
     * The blocks an action is judged on, with a pending change's bodies (the languages it writes) in their
     * place when $change is given. $going: the languages the action puts live; null for every language (the
     * scheduler puts them all live, the builder shows them all).
     *
     * A language already live that the action leaves as it is is never judged, so another language can
     * always be corrected. $keepsLive (by default: the entry is live now) says what is live stays live:
     * then only those of $going not live yet are read. Otherwise the entry is going up, and the languages
     * whose version is already published go live with it. A language still a draft and not in $going is
     * never shown to visitors and is not read.
     *
     * @param  list<string>|null  $going
     * @return array<string, list<array<array-key, mixed>>>
     */
    public static function bodiesOf(Entry $entry, ?EntryDraft $change = null, ?array $going = null, ?bool $keepsLive = null): array
    {
        $bodies = [];
        $keepsLive ??= $entry->status === EntryStatus::Published->value;
        // nothing put live: no query
        if ($going === null || $going !== [] || ! $keepsLive) {
            // read here, body and all: a list may have loaded the translations without their bodies
            $query = $entry->translations()->orderBy('id');
            if ($going !== null && $keepsLive) {
                $query->whereIn('locale', $going)->where('status', '!=', EntryStatus::Published->value);
            } elseif ($going !== null) {
                $query->where(fn ($q) => $q->where('status', EntryStatus::Published->value)->orWhereIn('locale', $going === [] ? [''] : $going));
            }
            foreach ($query->get(['id', 'entry_id', 'locale', 'body']) as $translation) {
                $bodies[$translation->locale] = self::blocksIn($translation->body);
            }
        }
        $locales = $change !== null && is_array($change->content['locales'] ?? null) ? $change->content['locales'] : [];
        foreach ($locales as $locale => $parts) {
            if (array_key_exists('body', $parts)) {
                $bodies[$locale] = self::blocksIn($parts['body']);
            }
        }

        return $bodies;
    }

    /** @return list<array<array-key, mixed>> */
    public static function blocksIn(mixed $body): array
    {
        $blocks = is_array($body) && is_array($body['blocks'] ?? null) ? $body['blocks'] : [];

        return array_values(array_filter($blocks, is_array(...)));
    }

    /**
     * Every item, errors and items to look at, in the order of the languages given, then of the blocks.
     *
     * @param  array<string, list<array<array-key, mixed>>>  $bodies  locale → blocks
     * @param  AnchorHost|null  $host  what the blocks are drawn in (null: a plain page)
     * @return list<Item>
     */
    public function check(array $bodies, ?AnchorHost $host = null): array
    {
        return $this->run($bodies, true, $host ?? AnchorHost::page());
    }

    /**
     * The errors alone: what stops publishing.
     *
     * @param  array<string, list<array<array-key, mixed>>>  $bodies  locale → blocks
     * @return list<Item>
     */
    public function errors(array $bodies): array
    {
        return $this->run($bodies, false, AnchorHost::page());
    }

    /**
     * @param  array<string, list<array<array-key, mixed>>>  $bodies
     * @return list<Item>
     */
    private function run(array $bodies, bool $warn, AnchorHost $host): array
    {
        // a language with a block of its own, hidden or not
        $held = array_map(static fn (array $blocks): bool => $blocks !== [], $bodies);
        $any = in_array(true, $held, true);
        // a block hidden from visitors is not published: nothing is said about it, and a language with
        // nothing else shows an empty page (the places of the others stay the editor's)
        $bodies = array_map(static fn (array $blocks): array => array_filter($blocks, static fn (mixed $block): bool => ! HiddenBlocks::is($block)), $bodies);
        $refs = $this->references($bodies, $warn);
        $out = [];
        foreach ($bodies as $locale => $blocks) {
            if ($blocks === []) {
                if ($warn && $held[$locale]) {
                    // every block hidden: visitors see an empty page, also where it is the page's only language
                    $out[] = self::item('warn', $locale, null, __('entries.pf.all_hidden', ['lang' => self::language($locale)]));
                } elseif ($warn && $any) {
                    // a language with a version of its own but nothing in it: visitors choosing it see an empty page
                    $out[] = self::item('warn', $locale, null, __('entries.pf.empty_locale', ['lang' => self::language($locale)]));
                }

                continue;
            }
            $heroes = 0;
            $lost = $warn ? $this->lostLinks($locale, $blocks, $host) : [];
            foreach ($blocks as $index => $block) {
                $type = is_string($block['type'] ?? null) ? $block['type'] : '';
                if (! $this->components->has($type)) {
                    continue;
                }
                $props = $this->drawn($type, $block);
                $name = self::blockName($type);
                $this->content($out, $locale, $index, $name, $props, $warn);
                $this->links($out, $locale, $index, $name, $type, $props, $refs, $warn);
                if ($warn) {
                    $this->quality($out, $locale, $index, $name, $type, $props, $refs, $heroes);
                    $this->pickedList($out, $locale, $index, $name, $type, $props, $refs);
                    foreach ($lost[$index] ?? [] as [$anchor, $label]) {
                        $out[] = self::item('warn', $locale, $index, $label === ''
                            ? __('entries.pf.anchor_gone_bare', ['block' => $name, 'anchor' => $anchor])
                            : __('entries.pf.anchor_gone', ['block' => $name, 'label' => $label, 'anchor' => $anchor]));
                    }
                }
            }
        }

        return $out;
    }

    /**
     * The props of a block as every check reads them: without what an item of its lists keeps and does not
     * draw. An item that draws a picture and nothing else draws nothing, its link neither, while no picture is chosen.
     *
     * @param  array<array-key, mixed>  $block
     * @return array<array-key, mixed>
     */
    private function drawn(string $type, array $block): array
    {
        $props = is_array($block['props'] ?? null) ? $block['props'] : [];
        if (! $this->components->has($type)) {
            return $props;
        }
        $schema = $this->components->schemaFor($type);
        $props = ItemFields::used($schema, $props);
        foreach ($schema as $key => $spec) {
            if (is_array($spec) && isset($spec['uses']) && is_array($props[$key] ?? null)) {
                // an empty item, so the others keep their number
                $props[$key] = array_map(static function (mixed $item) use ($spec): mixed {
                    $fields = is_array($item) ? ItemFields::of($spec, $item) : [];

                    return isset($fields['image'], $fields['alt']) && ($item['image'] ?? null) === null ? [] : $item;
                }, $props[$key]);
            }
        }

        return $props;
    }

    /**
     * The template's sample content, placeholders and (another language) Vietnamese left in.
     *
     * @param  list<Item>  $out
     * @param  array<array-key, mixed>  $props
     */
    private function content(array &$out, string $locale, int $index, string $name, array $props, bool $warn): void
    {
        $slots = [];
        $err = [];
        $look = [];
        $this->walkSamples($props, $slots, $err, $look);
        if ($slots !== []) {
            $out[] = self::item('err', $locale, $index, __('entries.pf.placeholders', [
                'block' => $name, 'n' => count($slots), 'list' => self::listOf($slots, 3),
            ]));
        }
        if ($err !== []) {
            $out[] = self::item('err', $locale, $index, __('entries.pf.samples', [
                'block' => $name, 'n' => count($err), 'list' => self::listOf($err, 2),
            ]));
        }
        if (! $warn) {
            return;
        }
        if ($look !== []) {
            $out[] = self::item('warn', $locale, $index, __('entries.pf.samples_warn', [
                'block' => $name, 'n' => count($look), 'list' => self::listOf($look, 2),
            ]));
        }
        if ($locale !== self::TEMPLATE_LOCALE) {
            $untranslated = $this->templateTexts($props);
            [$words, $vi] = self::vietnamese($props, '');
            $ratio = $words > 0 ? $vi / $words : 0.0;
            if ($untranslated > 0 || ($words >= 5 && $ratio >= 0.25)) {
                $out[] = self::item('warn', $locale, $index, $untranslated > 0
                    ? __('entries.pf.vi_template', ['block' => $name, 'n' => $untranslated, 'lang' => self::language($locale)])
                    : __('entries.pf.vi_words', ['block' => $name, 'vi' => $vi, 'words' => $words, 'lang' => self::language($locale)]));
            } elseif ($words > 0 && $words < 5 && $vi > 0 && $ratio >= 0.5) {
                $out[] = self::item('warn', $locale, $index, __('entries.pf.vi_short', ['block' => $name, 'lang' => self::language($locale)]));
            }
        }
    }

    /**
     * A form, a category, a shared block or a map that leads nowhere (errors); a shared block not ready in
     * this language (items to look at).
     *
     * @param  list<Item>  $out
     * @param  array<array-key, mixed>  $props
     * @param  array{forms: array<string, true>, categories: array<string, true>, blocks: array<string, array{status: string, locales: list<string>, name: string}>, alts: array<int, array<string, string>>, paths: array<string, true>}  $refs
     */
    private function links(array &$out, string $locale, int $index, string $name, string $type, array $props, array $refs, bool $warn): void
    {
        if ($type === 'form' && ! isset($refs['forms'][self::formKey($props)])) {
            $out[] = self::item('err', $locale, $index, __('entries.pf.form_gone', ['block' => $name]));
        }
        // a hand-picked list needs no category
        if ($type === 'entry_grid' && ! EntryGridComponent::picked($props)) {
            $category = self::categoryRef($locale, $props);
            if ($category === null || ! isset($refs['categories'][$category])) {
                $out[] = self::item('err', $locale, $index, __('entries.pf.category_gone', ['block' => $name]));
            }
        }
        if ($type === 'reusable_ref') {
            $shared = $refs['blocks'][strtoupper(Cast::string($props['block'] ?? ''))] ?? null;
            if ($shared === null) {
                $out[] = self::item('err', $locale, $index, __('entries.pf.shared_gone'));
            } elseif ($warn) {
                if ($shared['status'] !== 'published') {
                    $out[] = self::item('warn', $locale, $index, __('entries.pf.shared_draft', ['name' => $shared['name']]));
                }
                if ($shared['locales'] !== [] && ! in_array($locale, $shared['locales'], true)) {
                    $out[] = self::item('warn', $locale, $index, __('entries.pf.shared_locale', ['name' => $shared['name'], 'lang' => strtoupper($locale)]));
                }
            }
        }
        $map = trim(Cast::string($props['map_embed'] ?? ''));
        if ($map !== '' && ($props['map_source'] ?? 'embed') !== 'branches' && MapLink::embed($map) !== $map) {
            $out[] = self::item('err', $locale, $index, __('entries.pf.map', ['block' => $name]));
        }
    }

    /**
     * A hand-picked list none of whose posts or products a visitor would see (none chosen, or all gone).
     *
     * @param  list<Item>  $out
     * @param  array<array-key, mixed>  $props
     * @param  array{posts: array<string, list<string>>, products: array<string, list<string>>}  $refs
     */
    private function pickedList(array &$out, string $locale, int $index, string $name, string $type, array $props, array $refs): void
    {
        if ($type === 'entry_grid' && EntryGridComponent::picked($props)
            && array_filter(EntryGridComponent::pickedKeys($props['entry_keys'] ?? null), static fn (string $key): bool => in_array($locale, $refs['posts'][$key] ?? [], true)) === []) {
            $out[] = self::item('warn', $locale, $index, __('entries.pf.picked_posts_empty', ['block' => $name]));
        }
        $block = $this->pickedProducts($type, $props);
        if ($block !== null
            && array_filter($block->pickedKeys($props['product_keys'] ?? null), static fn (string $key): bool => in_array($locale, $refs['products'][$key] ?? [], true)) === []) {
            $out[] = self::item('warn', $locale, $index, __('entries.pf.picked_products_empty', ['block' => $name]));
        }
    }

    /**
     * The product grid's component when this block is one with its products picked by hand.
     *
     * @param  array<array-key, mixed>  $props
     */
    private function pickedProducts(string $type, array $props): ?DrawsPickedList
    {
        if ($type !== 'product_grid' || ! $this->components->has($type) || SectionProps::choice($props, 'source', SectionProps::PRODUCT_SOURCES) !== 'picked') {
            return null;
        }
        $block = $this->components->get($type);

        return $block instanceof DrawsPickedList ? $block : null;
    }

    /**
     * What a visitor would miss: a description of a picture, a button's target, a page a link goes to,
     * the picture under a background video, a single main heading.
     *
     * @param  list<Item>  $out
     * @param  array<array-key, mixed>  $props
     * @param  array{forms: array<string, true>, categories: array<string, true>, blocks: array<string, array{status: string, locales: list<string>, name: string}>, alts: array<int, array<string, string>>, paths: array<string, true>}  $refs
     */
    private function quality(array &$out, string $locale, int $index, string $name, string $type, array $props, array $refs, int &$heroes): void
    {
        $schema = $this->components->schemaFor($type);
        $pictures = 0;
        foreach ($this->pictures($schema, $props) as [$id, $item, $list]) {
            if (self::altOf($refs['alts'][$id] ?? [], $locale) === '') {
                $pictures++;
                $out[] = $item === null
                    ? self::item('warn', $locale, $index, __('entries.pf.alt', ['block' => $name]))
                    : self::item('warn', $locale, $index, __('entries.pf.alt_item', ['block' => $name, 'n' => $item + 1])) + ['at' => $list.'.'.$item];
            }
        }
        foreach ($schema as $key => $spec) {
            $label = is_string($spec['action'] ?? null) ? trim(Cast::string($props[$spec['action']] ?? '')) : '';
            if ($label !== '' && ! self::hasTarget($props, $key)) {
                $out[] = self::item('warn', $locale, $index, __('entries.pf.button', ['block' => $name, 'label' => $label]));
            }
        }
        $dead = array_values(array_filter(self::paths($props, ''), fn (string $path): bool => ! self::known($path, $refs['paths'])));
        if ($dead !== []) {
            $out[] = self::item('warn', $locale, $index, __('entries.pf.dead_links', ['block' => $name, 'list' => self::listOf(array_unique($dead), 3)]));
        }
        if (in_array($type, self::HERO, true)) {
            if ($type === 'hero' && ($props['bg_video'] ?? null) !== null && ($props['image_url'] ?? null) === null) {
                $out[] = self::item('warn', $locale, $index, __('entries.pf.video_poster', ['block' => $name]));
            }
            if (++$heroes === 2) {
                $out[] = self::item('warn', $locale, $index, __('entries.pf.two_heroes'));
            }
        }
    }

    /**
     * Placeholders, whole sample texts (to replace / to look at) and sample figures in $value.
     *
     * @param  list<string>  $slots
     * @param  list<string>  $err
     * @param  list<string>  $look
     */
    private function walkSamples(mixed $value, array &$slots, array &$err, array &$look): void
    {
        if (is_string($value)) {
            foreach ($this->samples->lines($value) as $line) {
                foreach ($this->samples->placeholdersIn($line) as $slot) {
                    if (! in_array($slot, $slots, true)) {
                        $slots[] = $slot;
                    }
                }
                if ($this->samples->isErr($line)) {
                    self::push($err, '«'.self::short($line).'»');
                } elseif ($this->samples->isWarn($line)) {
                    self::push($look, '«'.self::short($line).'»');
                }
            }

            return;
        }
        if (! is_array($value)) {
            return;
        }
        if (array_key_exists('kind', $value) && is_int($value['value'] ?? null)
            && $this->samples->isSig('stat', Cast::string($value['label'] ?? ''), $value['value'])) {
            self::push($err, Cast::string(__('entries.pf.sample_stat', ['label' => Cast::string($value['label'] ?? ''), 'value' => $value['value']])));
        }
        if (is_int($value['price'] ?? null) && $this->samples->isSig('price', Cast::string($value['name'] ?? ''), $value['price'])) {
            self::push($err, Cast::string(__('entries.pf.sample_price', ['name' => Cast::string($value['name'] ?? '')])));
        }
        foreach ($value as $child) {
            $this->walkSamples($child, $slots, $err, $look);
        }
    }

    /** How many texts in $value are a template's own text, word for word. */
    private function templateTexts(mixed $value): int
    {
        if (is_string($value)) {
            return count(array_filter($this->samples->lines($value), $this->samples->isTemplateText(...)));
        }
        $n = 0;
        if (is_array($value)) {
            foreach ($value as $child) {
                $n += $this->templateTexts($child);
            }
        }

        return $n;
    }

    /**
     * The words of the texts in $value and how many of them are Vietnamese (board 27 `viRatio`).
     *
     * @return array{int, int}
     */
    private static function vietnamese(mixed $value, string $key): array
    {
        if (is_string($value)) {
            if (preg_match(self::TECHNICAL, $key) === 1) {
                return [0, 0];
            }
            $words = 0;
            $vi = 0;
            $split = preg_split('~[\s.,;:!?()«»"“”/·—–-]+~u', strip_tags(str_replace('<', ' <', $value)));
            foreach ($split === false ? [] : $split as $word) {
                if (preg_match('/\p{L}/u', $word) !== 1) {
                    continue;
                }
                $words++;
                if (preg_match('/[ăđơưĂĐƠƯ\x{1EA0}-\x{1EF9}]/u', $word) === 1 || in_array(mb_strtolower($word), self::VI_WORDS, true)) {
                    $vi++;
                }
            }

            return [$words, $vi];
        }
        $words = 0;
        $vi = 0;
        if (is_array($value)) {
            foreach ($value as $k => $child) {
                [$w, $v] = self::vietnamese($child, is_string($k) ? $k : $key);
                $words += $w;
                $vi += $v;
            }
        }

        return [$words, $vi];
    }

    /**
     * The pictures of a block a visitor sees and the library has to describe (its background, a style, is
     * decoration): a top-level image prop, and each item's of a list. An item with a field for its own
     * words is left out when it has them, or when it has none and is no link: then it only decorates.
     *
     * @param  array<string, mixed>  $schema
     * @param  array<array-key, mixed>  $props
     * @return list<array{int, int|null, string}> media id, the item's place in its list (null: the block's own), the prop
     */
    private function pictures(array $schema, array $props): array
    {
        $found = [];
        foreach ($schema as $key => $spec) {
            if (! is_array($spec) || ($spec['group'] ?? null) === 'style') {
                continue;
            }
            if (($spec['type'] ?? null) === 'image' && is_int($props[$key] ?? null)) {
                $found[] = [$props[$key], null, $key];
            }
            if (($spec['type'] ?? null) === 'list' && is_array($spec['of'] ?? null) && is_array($props[$key] ?? null)) {
                foreach (array_values($props[$key]) as $n => $item) {
                    if (! is_array($item)) {
                        continue;
                    }
                    $fields = ItemFields::of($spec, $item);
                    if (isset($fields['alt']) && (trim(Cast::string($item['alt'] ?? '')) !== '' || ! self::hasTarget($item, 'url'))) {
                        continue;
                    }
                    foreach ($fields as $sub => $subSpec) {
                        if (is_array($subSpec) && ($subSpec['type'] ?? null) === 'image' && is_int($item[$sub] ?? null)) {
                            $found[] = [$item[$sub], $n, $key];
                        }
                    }
                }
            }
        }

        return $found;
    }

    /**
     * What the rules need from the database, read once for every language and block, each only when a
     * block asks (the class says how many queries at most).
     *
     * @param  array<string, array<int, array<array-key, mixed>>>  $bodies
     * @return array{forms: array<string, true>, categories: array<string, true>, blocks: array<string, array{status: string, locales: list<string>, name: string}>, alts: array<int, array<string, string>>, paths: array<string, true>, posts: array<string, list<string>>, products: array<string, list<string>>}
     */
    private function references(array $bodies, bool $warn): array
    {
        $forms = [];
        $languages = [];
        $keys = [];
        $slugs = [];
        $ulids = [];
        $media = [];
        $paths = [];
        $posts = [];
        $products = [];
        $grid = null;
        foreach ($bodies as $locale => $blocks) {
            foreach ($blocks as $block) {
                $type = Cast::string($block['type'] ?? '');
                $props = $this->drawn($type, $block);
                if ($type === 'form') {
                    $forms[self::formKey($props)] = true;
                } elseif ($type === 'entry_grid' && ! EntryGridComponent::picked($props)) {
                    $key = GridCategoryKey::of($props['taxonomy_key'] ?? null);
                    $slug = GridCategoryKey::legacySlug(['type' => $type, 'props' => $props]);
                    if ($key !== null) {
                        $keys[$key] = true;
                    } elseif ($slug !== null) {
                        $slugs[$slug] = true;
                    }
                    if ($key !== null || $slug !== null) {
                        $languages[$locale] = true;
                    }
                } elseif ($type === 'reusable_ref' && is_string($props['block'] ?? null)) {
                    $ulids[strtoupper($props['block'])] = true;
                }
                if ($warn && $type === 'entry_grid' && EntryGridComponent::picked($props)) {
                    $posts += array_flip(EntryGridComponent::pickedKeys($props['entry_keys'] ?? null));
                }
                $picker = $warn ? $this->pickedProducts($type, $props) : null;
                if ($picker !== null) {
                    $grid = $picker;
                    $products += array_flip($picker->pickedKeys($props['product_keys'] ?? null));
                }
                if ($warn && $this->components->has($type)) {
                    foreach ($this->pictures($this->components->schemaFor($type), $props) as [$id]) {
                        $media[$id] = true;
                    }
                    foreach (self::paths($props, '') as $path) {
                        foreach (self::candidates($path) as $candidate) {
                            $paths[$candidate] = true;
                        }
                    }
                }
            }
        }

        return [
            'forms' => $forms === [] ? [] : array_fill_keys(Form::query()->whereIn('key', array_keys($forms))->where('status', 'active')->pluck('key')->map(Cast::string(...))->all(), true),
            'categories' => $languages === [] ? [] : $this->categories(array_map(strval(...), array_keys($languages)), array_map(strval(...), array_keys($keys)), array_map(strval(...), array_keys($slugs))),
            'blocks' => $ulids === [] ? [] : $this->sharedBlocks(array_keys($ulids)),
            'alts' => $media === [] ? [] : Media::query()->whereIn('id', array_keys($media))->get(['id', 'alt'])
                ->mapWithKeys(static fn (Media $m): array => [$m->id => array_map(Cast::string(...), $m->alt)])->all(),
            'paths' => $paths === [] ? [] : $this->openPaths(array_map(strval(...), array_keys($paths))),
            'posts' => $posts === [] ? [] : app(EntryGridComponent::class)->publishedLanguages(array_map(strval(...), array_keys($posts))),
            'products' => $grid === null ? [] : $grid->drawnLanguages(array_map(strval(...), array_keys($products))),
        ];
    }

    /**
     * How «Danh sách bài» finds its category (EntryGridComponent): by its key when it names one, else by the
     * slug, either way among the categories named in the block's language. Null when it names none.
     *
     * @param  array<array-key, mixed>  $props
     */
    private static function categoryRef(string $locale, array $props): ?string
    {
        $key = GridCategoryKey::of($props['taxonomy_key'] ?? null);
        if ($key !== null) {
            return $locale."\0key\0".$key;
        }
        $slug = GridCategoryKey::legacySlug(['type' => 'entry_grid', 'props' => $props]);

        return $slug === null ? null : $locale."\0slug\0".$slug;
    }

    /**
     * The categories named by these keys or slugs, in these languages, one query. Slugs are read as text:
     * a leakproof `=` that RLS lets the (site_id, locale, (slug::text)) index serve. A category of the
     * «Văn bản» section the website's plan leaves out is not found, as in the block.
     *
     * @param  list<string>  $locales
     * @param  list<string>  $keys
     * @param  list<string>  $slugs
     * @return array<string, true>
     */
    private function categories(array $locales, array $keys, array $slugs): array
    {
        $found = [];
        $rows = TaxonomyTranslation::query()
            ->join('taxonomies', 'taxonomies.id', '=', 'taxonomy_translations.taxonomy_id')
            ->whereIn('taxonomy_translations.locale', $locales)
            ->where(fn ($query) => $query->whereIn('taxonomies.ulid', $keys)->orWhereIn(DB::raw('taxonomy_translations.slug::text'), $slugs))
            ->whereRaw(...$this->documents->openCategory('taxonomy_translations.taxonomy_id'))
            ->get(['taxonomy_translations.locale', 'taxonomy_translations.slug', 'taxonomies.ulid']);
        foreach ($rows as $row) {
            $found[$row->locale."\0key\0".strtoupper(Cast::string($row->getAttribute('ulid')))] = true;
            $found[$row->locale."\0slug\0".mb_strtolower(Cast::string($row->slug))] = true;
        }

        return $found;
    }

    /**
     * Which of these addresses the website answers, one query: a post, a category or a product its plan does
     * not show is a missing page (RouteResolver).
     *
     * @param  list<string>  $paths
     * @return array<string, true>
     */
    private function openPaths(array $paths): array
    {
        // both by the context at each use: this class may be kept while the website changes
        $hidden = app(HiddenSections::class);
        [$shown, $bindings] = $hidden->filedSql('routes.entry_id');
        $open = SiteRoute::query()->whereIn('path', $paths)
            ->whereRaw(...$this->documents->openEntry('routes.entry_id'))
            ->when($shown !== '', static fn (Builder $query) => $query->whereRaw("(routes.entry_id is null or (true{$shown}))", $bindings))
            ->where(fn (Builder $query) => $query->whereNull('routes.taxonomy_id')->orWhere(fn (Builder $category) => $category
                ->whereRaw(...$this->documents->openCategory('routes.taxonomy_id'))
                ->tap(static fn (Builder $visible) => $hidden->exceptCategories($visible, 'routes.taxonomy_id'))))
            ->when(! app(PlanWrites::class)->productsShown(), static fn (Builder $query) => $query->whereNull('routes.product_id'))
            ->distinct()->pluck('path')->map(Cast::string(...))->all();

        return array_fill_keys($open, true);
    }

    /**
     * @param  list<string>  $ulids
     * @return array<string, array{status: string, locales: list<string>, name: string}>
     */
    private function sharedBlocks(array $ulids): array
    {
        $out = [];
        foreach (ContentBlock::query()->whereIn('ulid', $ulids)->with('translations:id,content_block_id,locale')->get(['id', 'ulid', 'name', 'status']) as $block) {
            $out[strtoupper($block->ulid)] = [
                'status' => $block->status,
                'name' => $block->name,
                'locales' => array_values(array_map(static fn (mixed $l): string => strtolower(Cast::string($l)), $block->translations->pluck('locale')->all())),
            ];
        }

        return $out;
    }

    /**
     * The links of each block that lead to a place the page in $locale does not have, each said once.
     *
     * @param  array<int, array<array-key, mixed>>  $blocks
     * @return array<int, list<array{string, string}>> the block's place → its links (anchor, words)
     */
    private function lostLinks(string $locale, array $blocks, AnchorHost $host): array
    {
        $links = [];
        foreach ($blocks as $index => $block) {
            $type = is_string($block['type'] ?? null) ? $block['type'] : '';
            if ($this->components->has($type)) {
                $props = $this->drawn($type, $block);
                // a slider's older band buttons are drawn on the slides that have none of their own
                $links[$index] = $this->anchorLinks($this->components->schemaFor($type), $type === SlideButtons::TYPE ? SlideButtons::move($props) : $props);
            }
        }
        $links = array_filter($links);
        if ($links === []) {
            return [];
        }
        $gone = $this->places->missing(array_column(array_merge(...$links), 0), $blocks, $locale, $host);

        return array_map(static fn (array $of): array => array_values(array_unique(
            array_filter($of, static fn (array $link): bool => in_array($link[0], $gone, true)), SORT_REGULAR
        )), $links);
    }

    /**
     * Every link of a block that leads to a place on the page, lists included: a button's typed value
     * (or its older plain address) and a plain link field. A button with no words is not drawn on the
     * website, so it is left out.
     *
     * @param  array<array-key, mixed>  $schema
     * @param  array<array-key, mixed>  $props
     * @return list<array{string, string}> the anchor, the button's words ('' for a plain link field)
     */
    private function anchorLinks(array $schema, array $props): array
    {
        $found = [];
        foreach ($schema as $key => $spec) {
            if (! is_array($spec)) {
                continue;
            }
            $labelProp = ButtonLink::labelProp($spec);
            // the link of a picture has no words of its own: its item does not use the label
            $labelProp = isset($schema[$labelProp ?? '']) ? $labelProp : null;
            if ($labelProp !== null || ($spec['type'] ?? null) === 'url') {
                $do = $props[$key.ButtonLink::SUFFIX] ?? null;
                $plain = trim(Cast::string($props[$key] ?? ''));
                $anchor = match (true) {
                    is_array($do) => ($do['k'] ?? null) === 'anchor' ? trim(Cast::string($do['anchor'] ?? '')) : '',
                    str_starts_with($plain, '#') => substr($plain, 1),
                    default => '',
                };
                $label = $labelProp === null ? '' : trim(Cast::string($props[$labelProp] ?? ''));
                if ($anchor !== '' && ($labelProp === null || $label !== '')) {
                    $found[] = [$anchor, $label];
                }

                continue;
            }
            $of = ($spec['type'] ?? null) === 'list' ? ($spec['of'] ?? null) : null;
            if (is_array($of) && ! isset($of['type']) && is_array($props[$key] ?? null)) {
                foreach ($props[$key] as $item) {
                    if (is_array($item)) {
                        array_push($found, ...$this->anchorLinks(ItemFields::of($spec, $item), $item));
                    }
                }
            }
        }

        return $found;
    }

    /** A block's name as the builder shows it (board 27 `R.label`). */
    private static function blockName(string $type): string
    {
        $key = 'entries.block.'.$type;
        $name = __($key);

        return is_string($name) && $name !== $key ? $name : Cast::string(__('entries.block.other'));
    }

    /** A language's name as the builder writes it in a sentence (board 27 `langName`): «Tiếng Anh». */
    private static function language(string $locale): string
    {
        $key = 'entries.language_'.$locale;
        $name = __($key);

        return is_string($name) && $name !== $key ? $name : strtoupper($locale);
    }

    /** @param  array<array-key, mixed>  $props */
    private static function formKey(array $props): string
    {
        return is_string($props['form_key'] ?? null) && $props['form_key'] !== '' ? $props['form_key'] : 'contact';
    }

    /**
     * A picture's description in $locale, else in the templates' language (board 27 `altOf`).
     *
     * @param  array<string, string>  $alt
     */
    private static function altOf(array $alt, string $locale): string
    {
        $own = trim($alt[$locale] ?? '');

        return $own !== '' ? $own : trim($alt[self::TEMPLATE_LOCALE] ?? '');
    }

    /** @param  array<array-key, mixed>  $props */
    private static function hasTarget(array $props, string $key): bool
    {
        // the button of a list block draws fewer plain addresses than the other buttons do
        if ($key === 'view_all_url') {
            return ListDisplay::hasViewAllLink($props);
        }
        $do = $props[$key.'_do'] ?? null;
        if (is_array($do)) {
            return array_any(array_diff_key($do, ['k' => true, 'blank' => true, 'subject' => true]), static fn (mixed $v): bool => $v !== null && $v !== '');
        }
        $url = trim(Cast::string($props[$key] ?? ''));

        return $url !== '' && $url !== '#';
    }

    /**
     * The website addresses ($key ends in `url`, starts with `/`) a block links to, without query or
     * fragment or trailing slash (board 27 `deadLinks`).
     *
     * @return list<string>
     */
    private static function paths(mixed $value, string $key): array
    {
        if (is_string($value)) {
            if (preg_match('/url$/i', $key) === 1 && str_starts_with($value, '/') && ! str_starts_with($value, '//') && ! str_starts_with($value, '/_blob/')) {
                $path = rtrim(Cast::string(preg_split('/[?#]/', $value)[0] ?? ''), '/');

                return [$path === '' ? '/' : $path];
            }

            return [];
        }
        $out = [];
        if (is_array($value)) {
            foreach ($value as $k => $child) {
                array_push($out, ...self::paths($child, is_string($k) ? $k : $key));
            }
        }

        return $out;
    }

    /**
     * The addresses that make $path a page of the website: itself or a page above it, with or without
     * a language prefix.
     *
     * @return list<string>
     */
    private static function candidates(string $path): array
    {
        $out = [];
        foreach (array_unique([$path, Cast::string(preg_replace('#^/[a-z]{2}(?=/|$)#', '', $path))]) as $p) {
            $p = $p === '' ? '/' : $p;
            while ($p !== '' && $p !== '/') {
                $out[] = $p;
                $p = substr($p, 0, (int) strrpos($p, '/'));
            }
        }

        return $out;
    }

    /** @param  array<string, true>  $known */
    private static function known(string $path, array $known): bool
    {
        $bare = Cast::string(preg_replace('#^/[a-z]{2}(?=/|$)#', '', $path));
        if (in_array($path, ['/', PathBuilder::SEARCH_PATH], true) || in_array($bare, ['', '/', PathBuilder::SEARCH_PATH], true)) {
            return true;
        }

        return array_any(self::candidates($path), static fn (string $c): bool => isset($known[$c]));
    }

    /** @param  list<string>  $list */
    private static function push(array &$list, string $text): void
    {
        if (! in_array($text, $list, true)) {
            $list[] = $text;
        }
    }

    private static function short(string $text): string
    {
        $text = str_replace("\n", ' · ', $text);

        return mb_strlen($text) > 40 ? mb_substr($text, 0, 38).'…' : $text;
    }

    /** @param  array<array-key, string>  $list */
    private static function listOf(array $list, int $shown): string
    {
        $list = array_values($list);

        return implode(', ', array_slice($list, 0, $shown)).(count($list) > $shown ? '…' : '');
    }

    /** @return Item */
    private static function item(string $level, string $locale, ?int $index, mixed $text): array
    {
        return ['level' => $level === 'err' ? 'err' : 'warn', 'locale' => $locale, 'index' => $index, 'text' => Cast::string($text)];
    }
}
