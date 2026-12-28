<?php

declare(strict_types=1);

namespace App\Modules\Cms\Data;

use App\Modules\Cms\Enums\LegalDocumentValidity;
use Carbon\CarbonImmutable;
use Normalizer;

/**
 * The facts of an official document as a screen submits them: its number («Số hiệu»), the day it was
 * issued, the day it takes effect (null: the day it was issued), who issued it and whether it is still in
 * force. Only the calendar day of each date is kept.
 *
 * A draft may leave the number, the day issued and the issuer out (null; an empty text counts as left
 * out): a post goes on the website only with all of them (LegalDocumentPublication).
 *
 * The number and the issuer are tidied as they come in (normalized(): Unicode NFC, outer spaces cut,
 * inner runs of spaces made one), so the same number typed twice, with its accents composed one way
 * or the other, meets the duplicate check as the same text. Length is the screen's to
 * check; the table's CHECKs refuse what slips through.
 */
final readonly class LegalDocumentData
{
    public ?string $docNumber;

    public ?string $issuer;

    public function __construct(
        ?string $docNumber = null,
        public ?CarbonImmutable $issuedOn = null,
        ?string $issuer = null,
        public ?CarbonImmutable $effectiveOn = null,
        public LegalDocumentValidity $validity = LegalDocumentValidity::InForce,
    ) {
        $this->docNumber = self::textOrNull($docNumber);
        $this->issuer = self::textOrNull($issuer);
    }

    private static function textOrNull(?string $text): ?string
    {
        $text = self::normalized($text ?? '');

        return $text === '' ? null : $text;
    }

    /** $text in NFC, its outer spaces cut and each inner run of white space made one space. */
    public static function normalized(string $text): string
    {
        $composed = class_exists(Normalizer::class) ? Normalizer::normalize($text, Normalizer::FORM_C) : false;

        return trim((string) preg_replace('/\s+/u', ' ', is_string($composed) ? $composed : $text));
    }
}
