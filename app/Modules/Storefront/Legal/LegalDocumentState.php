<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Legal;

use App\Modules\Cms\Enums\LegalDocumentValidity;
use App\Modules\Cms\Models\LegalDocumentDetail;

/**
 * The state of an official document as a visitor reads it («Hiệu lực»): the one staff chose, and, for a
 * document marked in force whose first day in force (the day set, else the day issued) is still to come
 * in the website's time zone, «Chưa có hiệu lực». Worked out when read, never stored.
 */
enum LegalDocumentState: string
{
    case InForce = 'in_force';
    case NotYet = 'not_yet';
    case Partial = 'partial';
    case Expired = 'expired';

    /** @param  string  $today  the website's day, `Y-m-d` */
    public static function of(LegalDocumentDetail $document, string $today): self
    {
        return match ($document->validity) {
            LegalDocumentValidity::Partial => self::Partial,
            LegalDocumentValidity::Expired => self::Expired,
            LegalDocumentValidity::InForce => ($document->inForceFrom()?->toDateString() ?? $today) > $today ? self::NotYet : self::InForce,
        };
    }

    /**
     * The same rule as a condition on the facts `d` of a document, and its bindings.
     *
     * @return array{0: literal-string, 1: list<string>}
     */
    public function condition(string $today): array
    {
        $chosen = $this === self::NotYet ? LegalDocumentValidity::InForce->value : $this->value;

        return match ($this) {
            self::NotYet => ['d.validity = ? and (d.effective_on > ?::date or (d.effective_on is null and d.issued_on > ?::date))', [$chosen, $today, $today]],
            self::InForce => ['d.validity = ? and coalesce(d.effective_on, d.issued_on) <= ?::date', [$chosen, $today]],
            default => ['d.validity = ?', [$chosen]],
        };
    }

    public function label(): string
    {
        return __('storefront.legal_documents.state.'.$this->value);
    }
}
