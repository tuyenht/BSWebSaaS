<?php

declare(strict_types=1);

namespace App\Modules\Media\Exceptions;

use App\Modules\Media\Support\MediaKey;
use App\Modules\Tenancy\Context\CurrentSite;
use DomainException;
use Illuminate\Support\Facades\Log;

/**
 * A file or a link refused for a reason the person adding it can act on, shown to them in their own
 * language. Its own type, so the upload endpoints show exactly these — never the text of an
 * unexpected failure, which can name buckets, paths or hosts. The message IS the reason key, one of
 * REASONS.
 */
final class MediaRejectedException extends DomainException
{
    public const array REASONS = [
        'unsupported_type', 'too_large', 'image_too_large', 'file_invalid', 'svg_refused',
        'upload_session_invalid', 'upload_missing', 'storage_failed', 'in_trash',
        'url_invalid', 'host_unresolvable', 'private_address', 'redirect_invalid', 'too_many_redirects',
        'fetch_failed', 'fetch_unreachable', 'fetch_slow', 'empty_response', 'not_an_image', 'storage_full',
        'replace_group', 'replace_same', 'replace_duplicate', 'replace_in_trash', 'replace_gone', 'replace_held',
    ];

    /** Reasons whose sentence already existed under another key (the upload form's own rules). */
    private const array KEYS = [
        'unsupported_type' => 'media.err_mimes',
        'too_large' => 'media.err_max',
        'url_invalid' => 'media.picker_url_invalid',
    ];

    /**
     * @param  array<string, int|string>  $replace  placeholders of the sentence, e.g. the HTTP status
     * @param  int  $taken  how many bytes had been downloaded when a link was refused, where that is known
     */
    public function __construct(public readonly string $reason, private readonly array $replace = [], public readonly int $taken = 0)
    {
        parent::__construct($reason);
    }

    /**
     * Storage did not keep a file. The person is asked to try again, and the operator gets one line in the
     * app log: the media disk neither throws nor reports its failures (config/filesystems.php), and every
     * caller turns this exception into a message for the person only. The line names the website and the
     * step, never the object's address or the file.
     */
    public static function storageFailed(string $step): self
    {
        $current = app(CurrentSite::class);
        Log::warning('Media storage did not keep a file', [
            'step' => $step,
            'site_id' => $current->hasId() ? $current->id() : null,
            'disk' => MediaKey::disk(),
        ]);

        return new self('storage_failed');
    }

    /** The HTTP status a link answered with; null when that is not why it was refused. */
    public function status(): ?int
    {
        $status = $this->replace['status'] ?? null;

        return is_int($status) ? $status : null;
    }

    /**
     * The file's size and the space left, as written, when it is refused for space while some is left; else null.
     *
     * @return array{size: string, left: string}|null
     */
    public function room(): ?array
    {
        $size = $this->replace['size'] ?? null;
        $left = $this->replace['left'] ?? null;

        return $this->reason === 'storage_full' && is_string($size) && is_string($left) ? ['size' => $size, 'left' => $left] : null;
    }

    /** The sentence to show, in the current locale. */
    public function userMessage(): string
    {
        // a refusal for space that names the room left has its own sentence
        $key = $this->reason === 'storage_full' && isset($this->replace['left'])
            ? 'media.err_quota_left'
            : (self::KEYS[$this->reason] ?? 'media.err_'.$this->reason);

        return __($key, $this->replace);
    }
}
