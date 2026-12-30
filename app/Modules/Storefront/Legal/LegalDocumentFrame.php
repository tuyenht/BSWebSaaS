<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Legal;

use App\Modules\Media\Support\MediaKey;
use App\Modules\Shared\Support\Cast;

/**
 * Whether this response printed the frame that shows an official document's PDF, and what the page's policy
 * (Support\PageCsp) must then let a frame reach: the website itself, whose address the frame asks, and the
 * one storage host that address leads to (a browser checks a frame's address again after each redirect).
 * Every other page keeps its frame-src as it is. Registered scoped (StorefrontServiceProvider).
 */
final class LegalDocumentFrame
{
    private bool $printed = false;

    /** Notes that the page prints the frame; false when the storage host cannot be named, and the page then prints none. */
    public function take(): bool
    {
        return $this->printed = self::hosts() !== null;
    }

    /** @return array<string, list<string>> */
    public function sources(): array
    {
        return $this->printed ? ['frame-src' => self::hosts() ?? []] : [];
    }

    /** @return list<string>|null */
    private static function hosts(): ?array
    {
        $disk = Cast::arr(config('filesystems.disks.'.MediaKey::disk()));
        if (($disk['driver'] ?? null) !== 's3') {
            return ["'self'"];   // the website streams the file itself
        }
        $parts = parse_url(Cast::string($disk['endpoint'] ?? null, ''));
        if (($disk['use_path_style_endpoint'] ?? false) !== true || ! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        return ["'self'", $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '')];
    }
}
