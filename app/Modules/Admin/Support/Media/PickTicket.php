<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Media;

use Carbon\CarbonImmutable;
use SensitiveParameter;

/**
 * One pick of pictures at another service, as PickTickets read it for the member, website and session it
 * belongs to. It holds the service's access token: it stays inside one request and never goes into a
 * component's properties, an answer or a log line. What a browser may be told is the state, how many files
 * there are and whether more were chosen; it names a file by its place in the list.
 */
final readonly class PickTicket
{
    /** Reasons of PickState::Failed. */
    public const string NOT_READY = 'not_ready';     // the source was switched off meanwhile

    public const string PROVIDER = 'provider';       // the service answered with an error

    public const string EXCHANGE = 'exchange';       // the service gave no access token for its code

    /**
     * @param  string  $key  where PickTickets keeps it: the hash of the pick code, never the code itself
     * @param  list<string>  $ids  the service's ids of the chosen files
     * @param  bool  $more  whether more files were chosen than one pick takes
     * @param  CarbonImmutable  $endsAt  when the ticket goes, and the access token with it
     */
    public function __construct(
        public string $key,
        public string $source,
        public ?int $folderId,
        public PickState $state,
        public ?string $reason,
        public array $ids,
        public bool $more,
        #[SensitiveParameter] public ?string $accessToken,
        public CarbonImmutable $endsAt,
    ) {}

    /** The file at this place of the list, or null when there is none or the pick is not ready. */
    public function idAt(int $place): ?string
    {
        return $this->state === PickState::Ready ? ($this->ids[$place] ?? null) : null;
    }
}
