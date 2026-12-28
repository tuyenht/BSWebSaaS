<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Support;

use App\Modules\Import\Support\SourceAddress;

/**
 * One item of a call of import_drafts as the application sent it: a page or post of the old website by its number,
 * or one typed out, by its address. A text that was not sent is null and is taken from the old item; an empty one
 * is an empty field. of() judges the form of the whole list, by hand: a rule for each field of each item would be
 * spread over a list of any length first. What the editor would refuse in a text is said later, for its item alone.
 */
final readonly class DraftRequest
{
    /** Characters of the text of one item, and of all of a call. */
    public const int MAX_HTML = 100_000;

    public const int MAX_HTML_CALL = 300_000;

    /** Characters of any other field: more than the editor takes of each, so what is a little too long is told for its item. */
    public const int MAX_FIELD = 2000;

    /** The texts an item may bring, all of them text. */
    private const array TEXTS = ['category', 'slug', 'title', 'html', 'excerpt', 'seo_title', 'seo_description'];

    private const array NUMBERED = ['old_id', 'locale', 'translation_of', ...self::TEXTS];

    private const array TYPED = ['old_url', 'kind', 'locale', 'parent_url', 'translation_of_url', ...self::TEXTS];

    private function __construct(
        public string $locale,
        public int $oldId = 0,
        public string $oldUrl = '',
        public string $kind = '',
        public ?int $translationOf = null,
        public ?string $translationOfUrl = null,
        public ?string $parentUrl = null,
        public ?string $category = null,
        public ?string $slug = null,
        public ?string $title = null,
        public ?string $html = null,
        public ?string $excerpt = null,
        public ?string $seoTitle = null,
        public ?string $seoDescription = null,
    ) {}

    /** Whether it is typed out, not read from the old website. */
    public function isTyped(): bool
    {
        return $this->oldUrl !== '';
    }

    /**
     * The items of a call; null when one of them is not right, they are of both kinds, or one stands there twice.
     *
     * @param  list<string>  $kinds  the types an item may have
     * @param  string  $locale  the pattern of a language code
     * @return non-empty-list<self>|null
     */
    public static function of(mixed $items, array $kinds, string $locale, int $maxId): ?array
    {
        if (! is_array($items) || $items === [] || ! array_is_list($items)) {
            return null;
        }
        $typed = is_array($items[0]) && array_key_exists('old_url', $items[0]);
        $requests = $seen = [];
        $length = 0;
        foreach ($items as $item) {
            if (! is_array($item) || array_diff_key($item, array_flip($typed ? self::TYPED : self::NUMBERED)) !== []) {
                return null;
            }
            $long = $item['html'] ?? null;
            $length += is_string($long) ? mb_strlen($long) : 0;
            if ($length > self::MAX_HTML_CALL || (is_string($long) && mb_strlen($long) > self::MAX_HTML)) {
                return null;
            }
            $texts = [];
            foreach (['locale', 'old_url', 'kind', 'parent_url', 'translation_of_url', ...self::TEXTS] as $field) {
                if (! array_key_exists($field, $item)) {
                    continue;
                }
                if (! is_string($item[$field]) || ($field !== 'html' && mb_strlen($item[$field]) > self::MAX_FIELD)) {
                    return null;
                }
                $texts[$field] = $item[$field];
            }
            $id = $item['old_id'] ?? null;
            $of = $item['translation_of'] ?? null;
            $right = preg_match($locale, $texts['locale'] ?? '') === 1 && ($typed
                ? self::typedRight($texts, $kinds)
                : is_int($id) && $id >= 1 && $id <= $maxId && (! array_key_exists('translation_of', $item) || (is_int($of) && $of >= 1 && $of <= $maxId && $of !== $id)));
            $key = ($typed ? SourceAddress::of($texts['old_url'] ?? '')?->key : (is_int($id) ? $id : null)).' '.($texts['locale'] ?? '');
            if (! $right || isset($seen[$key])) {
                return null;
            }
            $seen[$key] = true;
            $requests[] = new self(
                $texts['locale'] ?? '', is_int($id) ? $id : 0, $texts['old_url'] ?? '', $texts['kind'] ?? '', is_int($of) ? $of : null,
                $texts['translation_of_url'] ?? null, $texts['parent_url'] ?? null, $texts['category'] ?? null, $texts['slug'] ?? null, $texts['title'] ?? null,
                $texts['html'] ?? null, $texts['excerpt'] ?? null, $texts['seo_title'] ?? null, $texts['seo_description'] ?? null,
            );
        }

        return $requests;
    }

    /**
     * That the addresses are on the old website is asked by areOn(), once its name is judged. No item is its own
     * parent or another language of itself.
     *
     * @param  array<string, string>  $texts
     * @param  list<string>  $kinds
     */
    private static function typedRight(array $texts, array $kinds): bool
    {
        $of = $texts['translation_of_url'] ?? null;
        $own = SourceAddress::of($texts['old_url'] ?? '');

        return $own !== null && isset($texts['title'], $texts['html']) && in_array($texts['kind'] ?? null, $kinds, true)
            && (! isset($texts['parent_url']) || ! in_array(SourceAddress::of($texts['parent_url'])?->key, [null, $own->key], true))
            && ($of === null || ! in_array(SourceAddress::of($of)?->key, [null, $own->key], true));
    }

    /**
     * Whether every address the items name is one of this host.
     *
     * @param  list<self>  $requests
     */
    public static function areOn(string $host, array $requests): bool
    {
        return array_all($requests, static fn (self $one): bool => array_all(
            array_filter([$one->oldUrl, $one->parentUrl, $one->translationOfUrl], static fn (?string $url): bool => $url !== null && $url !== ''),
            static fn (string $url): bool => SourceAddress::pathOn(trim($url), [$host]) !== null,
        ));
    }
}
