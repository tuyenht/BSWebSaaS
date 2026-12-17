<?php

declare(strict_types=1);

namespace App\Modules\Cms\Exceptions;

use DomainException;

/**
 * An official document whose number this issuer already used in the same year on another post of the
 * website (the table's unique key: website, issuer, number, year issued; case ignored). Carries what
 * the screen needs to say so in plain words: the number and the issuer as typed, the year, and the
 * ulid of the post that holds them (null when it could not be read back), which may be in the Trash.
 */
final class DuplicateLegalDocumentException extends DomainException
{
    public function __construct(
        public readonly string $docNumber,
        public readonly string $issuer,
        public readonly int $year,
        public readonly ?string $otherEntryUlid = null,
    ) {
        parent::__construct('duplicate');
    }
}
