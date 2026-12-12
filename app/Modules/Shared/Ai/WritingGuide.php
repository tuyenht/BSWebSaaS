<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai;

use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use JsonException;

/**
 * The platform's house writing guide for AI work on website text: one Markdown text, platform-wide
 * (platform_settings, group `ai`, key `writing_guide`), set and cleared by staff with `ai:writing-guide`.
 * Its text lives only in the database, never in the repository. The translator adds it to the AI's
 * instructions as guidance on wording only (TextTranslationAgent); with no guide set nothing changes.
 *
 * The version names the exact text and the day it was set: the first 12 hex characters of the
 * text's SHA-256, a dash, the date (`3fa9c1d2e4b5-2026-12-12`).
 */
final readonly class WritingGuide
{
    public const string GROUP = 'ai';

    public const string KEY = 'writing_guide';

    /** The longest guide, in characters: about 8,000 tokens of Vietnamese, sent (from the prompt cache) with every call. */
    public const int MAX_CHARS = 24_000;

    public function __construct(
        public string $text,
        public string $version,
    ) {}

    /** The version of $text set on $day. */
    public static function versionOf(string $text, DateTimeInterface $day): string
    {
        return substr(hash('sha256', $text), 0, 12).'-'.$day->format('Y-m-d');
    }

    /** The guide set now, read from the database (null when none is set or the row cannot be read). */
    public static function stored(): ?self
    {
        return self::fromValue(DB::table('platform_settings')->where('group_name', self::GROUP)->where('key', self::KEY)->value('value'));
    }

    /** The guide in a stored row's value (jsonb, as the driver returns it): null when it holds no usable text. */
    public static function fromValue(mixed $value): ?self
    {
        if (is_string($value)) {
            try {
                $value = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                return null;
            }
        }
        if (! is_array($value)) {
            return null;
        }
        $text = $value['text'] ?? null;
        $version = $value['version'] ?? null;
        if (! is_string($text) || trim($text) === '' || ! is_string($version) || $version === '') {
            return null;
        }

        return new self($text, $version);
    }
}
