<?php

declare(strict_types=1);

namespace App\Modules\Import\WordPress;

use App\Modules\Import\Support\OldHtml;
use App\Modules\Import\Support\SourceAddress;
use DateTimeImmutable;
use DateTimeZone;
use UnexpectedValueException;

/**
 * One entry of a WordPress REST answer as a WpItem. Nothing in it is trusted: each field has the type, the shape
 * and the length WordPress gives, or the entry is refused with the name of that field. A field that is absent
 * (a plugin is not there, a list without texts) is empty, never guessed.
 */
final readonly class WpRestFields
{
    /** Bytes. WordPress keeps 200 characters of a slug, percent-encoded. */
    private const int MAX_SLUG = 2_000;

    private const int MAX_TITLE = 4_000;

    private const int MAX_EXCERPT = 100_000;

    private const int MAX_LANGUAGES = 100;

    private const string LANGUAGE = '/\A[a-z]{2,3}(?:[-_][a-z0-9]{2,8}){0,2}\z/i';

    /**
     * @param  string  $type  the type asked for
     * @param  bool  $withText  whether the text was asked for, so that it must be there
     *
     * @throws UnexpectedValueException its message is the name of the field
     */
    public static function item(mixed $raw, string $type, SourceHost $host, bool $withText = false, ?string $cover = null): WpItem
    {
        if (! is_array($raw)) {
            throw new UnexpectedValueException('id');
        }
        $id = self::id($raw['id'] ?? null) ?? throw new UnexpectedValueException('id');
        if (($raw['type'] ?? null) !== $type) {
            throw new UnexpectedValueException('type');
        }
        if (self::rendered($raw, 'content', PHP_INT_MAX) === null && $withText) {
            throw new UnexpectedValueException('content');
        }
        $content = $raw['content'] ?? null;
        if (is_array($content) && ($content['protected'] ?? false) !== false) {
            throw new UnexpectedValueException('protected');
        }
        if (! in_array($raw['featured_media'] ?? 0, [0, '0', false], true) && self::id($raw['featured_media']) === null) {
            throw new UnexpectedValueException('featured_media');
        }
        $seo = $raw['yoast_head_json'] ?? [];
        if (! is_array($seo)) {
            throw new UnexpectedValueException('yoast_head_json');
        }

        return new WpItem(
            id: $id,
            type: $type,
            link: self::link($raw['link'] ?? null, $host) ?? throw new UnexpectedValueException('link'),
            slug: self::text($raw['slug'] ?? '', 'slug', self::MAX_SLUG),
            title: self::plain(self::rendered($raw, 'title', self::MAX_TITLE) ?? ''),
            html: self::rendered($raw, 'content', PHP_INT_MAX) ?? '',
            excerpt: self::plain(self::rendered($raw, 'excerpt', self::MAX_EXCERPT) ?? ''),
            seoTitle: self::plain(self::text($seo['title'] ?? '', 'yoast_head_json', self::MAX_TITLE)),
            seoDescription: self::plain(self::text($seo['description'] ?? '', 'yoast_head_json', self::MAX_TITLE)),
            publishedAt: self::utc($raw['date_gmt'] ?? null, 'date_gmt'),
            modifiedAt: self::utc($raw['modified_gmt'] ?? null, 'modified_gmt'),
            parentId: self::parent($raw['parent'] ?? 0),
            language: self::language($raw['lang'] ?? null),
            translations: self::translations($raw['translations'] ?? []),
            coverUrl: $cover,
        );
    }

    /** An id WordPress can give, as a number or in digits; null for anything else. */
    public static function id(mixed $raw): ?int
    {
        return (is_int($raw) || is_string($raw)) && preg_match('/\A[1-9]\d{0,17}\z/', (string) $raw) === 1 ? (int) $raw : null;
    }

    /** The address of an item, when it is a full one on the old website itself. */
    public static function link(mixed $raw, SourceHost $host): ?string
    {
        return is_string($raw) && SourceAddress::of($raw) !== null && SourceAddress::pathOn(trim($raw), [$host->name]) !== null ? trim($raw) : null;
    }

    /** @param array<mixed> $raw */
    private static function rendered(array $raw, string $field, int $max): ?string
    {
        if (! isset($raw[$field])) {
            return null;
        }
        $value = $raw[$field];

        return self::text(is_array($value) ? $value['rendered'] ?? null : null, $field, $max);
    }

    /** Without control characters: the database refuses one of them, and nobody sees the others. Two are spaces. */
    private static function text(mixed $raw, string $field, int $max): string
    {
        return is_string($raw) && strlen($raw) <= $max
            ? (string) preg_replace('/[\x00-\x08\x0E-\x1F\x7F]++/', '', strtr($raw, "\x0B\x0C", '  '))
            : throw new UnexpectedValueException($field);
    }

    /**
     * A title or a summary as a person reads it. Only what is written like a tag is taken out: in «ống <10mm»
     * the sign is text.
     */
    private static function plain(string $html): string
    {
        $text = (string) preg_replace(['~<(?:br|/p|/div|/li)\b[^<>]*+>~i', '~</?[a-z][^<>]*+>~i'], [' ', ''], $html);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return OldHtml::composed(trim((string) preg_replace('/[\x00-\x20\x7F\x{A0}]++/u', ' ', $text)));
    }

    private static function utc(mixed $raw, string $field): ?DateTimeImmutable
    {
        // what an old import into WordPress leaves when there was no date
        if ($raw === null || (is_string($raw) && preg_match('/\A(?:0000-|-0001-)/', $raw) === 1)) {
            return null;
        }
        $date = is_string($raw) && preg_match('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\z/', $raw) === 1
            ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', $raw, new DateTimeZone('UTC'))
            : false;
        // a day such as 31/02 would otherwise become another day
        if ($date === false || $date->format('Y-m-d\TH:i:s') !== $raw) {
            throw new UnexpectedValueException($field);
        }

        return $date;
    }

    private static function parent(mixed $raw): int
    {
        return $raw === 0 || $raw === '0' ? 0 : self::id($raw) ?? throw new UnexpectedValueException('parent');
    }

    private static function language(mixed $raw): ?string
    {
        // `false`: the plugin is there and the item has no language
        if ($raw === null || $raw === false || $raw === '') {
            return null;
        }

        return is_string($raw) && preg_match(self::LANGUAGE, $raw) === 1 ? $raw : throw new UnexpectedValueException('lang');
    }

    /** @return array<string, int> */
    private static function translations(mixed $raw): array
    {
        if ($raw === false) {
            return [];
        }
        if (! is_array($raw) || count($raw) > self::MAX_LANGUAGES) {
            throw new UnexpectedValueException('translations');
        }
        $ids = [];
        foreach ($raw as $language => $id) {
            if (! is_string($language) || preg_match(self::LANGUAGE, $language) !== 1) {
                throw new UnexpectedValueException('translations');
            }
            // no item in that language
            if (! in_array($id, [null, false, 0, '0'], true)) {
                $ids[$language] = self::id($id) ?? throw new UnexpectedValueException('translations');
            }
        }

        return $ids;
    }
}
