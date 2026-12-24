<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Legal;

use App\Modules\Cms\Enums\LegalDocumentValidity;
use App\Modules\Cms\Models\LegalDocumentDetail;
use Illuminate\Contracts\Database\Query\Builder;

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

    /** The same rule as a condition on legal_document_details. */
    public function narrow(Builder $query, string $today): void
    {
        $from = 'coalesce(legal_document_details.effective_on, legal_document_details.issued_on)';
        $query->where('legal_document_details.validity', $this === self::NotYet ? LegalDocumentValidity::InForce->value : $this->value);
        match ($this) {
            self::NotYet => $query->whereRaw("{$from} > ?::date", [$today]),
            self::InForce => $query->whereRaw("{$from} <= ?::date", [$today]),
            default => null,
        };
    }

    public function label(): string
    {
        return __('storefront.legal_documents.state.'.$this->value);
    }
}
