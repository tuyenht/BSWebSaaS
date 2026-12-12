<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Search;

use App\Modules\Catalog\Support\ProductSearchWords;
use App\Modules\Shared\Support\SiteSearchWords;
use App\Modules\Shared\Support\VietnameseFold;

/**
 * What a member typed into the admin search, read once.
 *
 * - The text as the field shows it again: spaces squeezed, at most MAX_LENGTH characters (a longer
 *   one is cut), empty when it is not valid UTF-8.
 * - The needles: the first MAX_WORDS words, folded and split exactly as the word tables were written
 *   (no accents, lower case), each once, without a word that starts another typed word (the longer one
 *   already asks for it). Every needle must START a stored word of an item, in any order.
 * - The language filter («Ngôn ngữ»): null = every language of the site; it narrows content and products only.
 */
final readonly class SearchQuery
{
    /** Shortest text searched for, in characters. */
    public const int MIN_LENGTH = 2;

    /** Longest text read, in characters (the field's maxlength; a longer one is cut). */
    public const int MAX_LENGTH = 100;

    /** Most words searched for; words typed past them are left out (each adds one probe per candidate). */
    public const int MAX_WORDS = 8;

    /**
     * @param  list<string>  $needles
     */
    private function __construct(
        public string $text,
        public array $needles,
        public ?string $locale,
    ) {}

    public static function from(mixed $raw, ?string $locale = null): self
    {
        $text = trim(mb_substr(is_string($raw) ? self::squeeze($raw) : '', 0, self::MAX_LENGTH));
        if (mb_strlen($text) < self::MIN_LENGTH) {
            return new self($text, [], $locale);
        }
        $words = array_slice(SiteSearchWords::sequence($text), 0, self::MAX_WORDS);

        return new self($text, ProductSearchWords::needles(implode(' ', $words)), $locale);
    }

    /** $raw as it is read: runs of spaces squeezed to one, trimmed; empty when it is not valid UTF-8. */
    public static function squeeze(string $raw): string
    {
        if (preg_match('//u', $raw) !== 1) {
            return '';   // not valid UTF-8
        }

        return trim((string) preg_replace('/\s+/u', ' ', $raw));
    }

    /** Whether there is something to search for. */
    public function searchable(): bool
    {
        return $this->needles !== [];
    }

    /** The text folded like the word tables (no accents, lower case): what the screens and settings are matched with. */
    public function folded(): string
    {
        return VietnameseFold::text($this->text);
    }

    /** Whether $label (a screen or a setting, with its description) holds the whole text typed, accents and case aside. */
    public function inLabel(string ...$labels): bool
    {
        $needle = $this->folded();

        return $needle !== '' && str_contains(VietnameseFold::text(implode(' ', $labels)), $needle);
    }
}
