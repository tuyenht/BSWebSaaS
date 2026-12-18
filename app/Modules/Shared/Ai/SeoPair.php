<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai;

use App\Modules\Shared\Support\PlainText;
use Normalizer;

/** A Google title and description a SeoSuggester wrote: plain text, one line each. Holds values only. */
final readonly class SeoPair
{
    public function __construct(public string $title, public string $description) {}

    /** The pair as it may be shown: entities read as characters, tags and invisible characters out, one line each. */
    public static function clean(string $title, string $description): self
    {
        return new self(self::line($title), self::line($description));
    }

    private static function line(string $value): string
    {
        $value = html_entity_decode(mb_scrub($value, 'UTF-8'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $value = preg_replace('/<\/?[a-z!][^>]*>/iu', ' ', $value) ?? $value;
        $value = PlainText::label($value);
        $composed = Normalizer::normalize($value, Normalizer::FORM_C);

        return is_string($composed) ? $composed : $value;
    }
}
