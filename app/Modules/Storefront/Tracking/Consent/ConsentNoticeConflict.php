<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Tracking\Consent;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * A publish of every language refused because the website published another version after the editor
 * read the number it meant to publish under (ConsentNotices::publishAll with $expected): the newest
 * version, when it was published and by whom (null: none recorded, or the account is gone). Nothing
 * was written.
 */
final class ConsentNoticeConflict extends InvalidArgumentException
{
    public function __construct(public readonly string $version, public readonly CarbonImmutable $at, public readonly ?string $author)
    {
        parent::__construct("Consent notice version {$version} was published meanwhile; read it before publishing again.");
    }
}
