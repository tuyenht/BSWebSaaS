<?php

declare(strict_types=1);

namespace App\Modules\Cms\Exceptions;

use App\Modules\Shared\Support\Cast;
use DomainException;

/**
 * An official document whose number this issuer already used in the same year on another post of the
 * website (the table's unique key: website, issuer, number, year issued; case ignored). Carries what
 * the screen needs to say so in plain words (userMessage()): the number and the issuer as typed, the
 * year, the ulid of the post that holds them (null when it could not be read back) and whether that
 * post is in the Trash, where the person would not look for it.
 */
final class DuplicateLegalDocumentException extends DomainException
{
    public function __construct(
        public readonly string $docNumber,
        public readonly string $issuer,
        public readonly int $year,
        public readonly ?string $otherEntryUlid = null,
        public readonly bool $otherInTrash = false,
    ) {
        parent::__construct('duplicate');
    }

    /** The sentence to show, in the current locale. */
    public function userMessage(): string
    {
        return Cast::string(__($this->otherInTrash ? 'legal_documents.duplicate_in_trash' : 'legal_documents.duplicate', [
            'number' => $this->docNumber,
            'issuer' => $this->issuer,
            'year' => $this->year,
        ]));
    }
}
