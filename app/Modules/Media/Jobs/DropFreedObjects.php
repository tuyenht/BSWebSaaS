<?php

declare(strict_types=1);

namespace App\Modules\Media\Jobs;

use App\Modules\Media\Models\Media;
use App\Modules\Media\Support\MediaKey;
use App\Modules\Media\Support\ObjectClaims;
use App\Modules\Media\Support\PurgedObjects;
use App\Modules\Media\Support\RawAddresses;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Deletes stored objects a website seems to need no more: the file a row held before «Thay tệp», the
 * copy of an upload or a replace that rolled back. It runs well after the fact (DELAYS), because pages
 * kept at the edge and forms left open still show the old address, and it deletes an object only when,
 * at that moment, in the website's own transaction:
 *
 *   - no row of the website names the key (PurgedObjects::named), the Trash included: not a row
 *     replaced back to the same file, nor an upload that got the same key since;
 *   - no row gave the key up a moment ago (a row replaced, put back and replaced again);
 *   - no text of the website holds the address (RawAddresses): a product's description keeps it;
 *   - nobody is storing a file there for a row not committed yet (ObjectClaims).
 *
 * Anything else, a search that took too long or failed included, leaves the object and looks again
 * later, a few times; then the object stays for good. A job that is lost, fails or runs twice deletes
 * nothing it should not: an object no one needs may stay, one somebody needs never goes. A shared seed
 * file is never deleted.
 *
 * It enters the website itself, once per key, instead of through the job middleware: a failure in one
 * transaction must not lose the next look, and no lock is held over another key's work.
 */
final class DropFreedObjects implements ShouldQueue
{
    use Queueable;

    /** Minutes before each look. */
    public const array DELAYS = [15, 60, 360, 1440, 4320];

    private const int SEARCH_MS = 20_000;

    private const int LOOK_MS = 5_000;

    public int $tries = 1;

    public int $timeout = 50;

    /**
     * @param  list<string>  $keys
     * @param  int|null  $rowId  the row the objects belonged to: its own old address (`meta.moved_from`) does not keep them
     * @param  bool  $texts  whether a text that holds the address keeps the object (not for a file deleted for good)
     * @param  int  $notBefore  Unix time: a queue that runs its jobs at once looks at nothing
     */
    public function __construct(
        public readonly int $siteId,
        public readonly string $disk,
        public readonly array $keys,
        public readonly ?int $rowId,
        public readonly bool $texts,
        public readonly int $try,
        public readonly int $notBefore,
    ) {}

    /**
     * Queues the look, now: a caller whose own work may still roll back registers it after its commit.
     * Never throws: an object nobody comes back for is a leak, not a failure of the caller's work.
     *
     * @param  array<array-key, string>  $keys
     */
    public static function later(int $siteId, string $disk, array $keys, ?int $rowId = null, bool $texts = true, int $try = 0): void
    {
        $keys = array_values(array_filter($keys, static fn (string $key): bool => $key !== '' && ! MediaKey::isSeedKey($key)));
        if ($keys === [] || ! isset(self::DELAYS[$try])) {
            return;
        }
        try {
            $at = Carbon::now()->addMinutes(self::DELAYS[$try]);
            dispatch(new self($siteId, $disk, $keys, $rowId, $texts, $try, (int) $at->getTimestamp())->delay($at)->beforeCommit());
        } catch (Throwable $e) {
            report($e);
        }
    }

    public function handle(Tenancy $tenancy): void
    {
        if (Carbon::now()->getTimestamp() < $this->notBefore) {
            return;
        }

        $again = [];
        foreach ($this->keys as $key) {
            try {
                $gone = ! MediaKey::isSeedKey($key) && $tenancy->enter($this->siteId, fn (): bool => $this->drop($key));
            } catch (Throwable $e) {
                report($e);
                $gone = false;
            }
            if (! $gone) {
                $again[] = $key;
            }
        }

        self::later($this->siteId, $this->disk, $again, $this->rowId, $this->texts, $this->try + 1);
    }

    /** Whether the object is gone. The texts are read before the key is taken: an upload never waits for that search. */
    private function drop(string $key): bool
    {
        if ($this->justFreed($key) || ($this->texts && RawAddresses::held([$key], self::SEARCH_MS) !== false)) {
            return false;
        }

        DB::select("select set_config('statement_timeout', ?, true)", [(string) self::LOOK_MS]);
        if (! isset(ObjectClaims::take([$key])[$key]) || PurgedObjects::isNamed($key, $this->rowId)) {
            return false;
        }

        return Storage::disk($this->disk)->delete($key);
    }

    /** Whether the row gave the key up less than the first delay ago (MediaKey's PREVIOUS_KEYS). */
    private function justFreed(string $key): bool
    {
        $meta = $this->rowId === null ? null : Media::query()->withTrashed()->whereKey($this->rowId)->first(['id', 'meta'])?->meta;
        $since = Carbon::now()->subMinutes(self::DELAYS[0])->getTimestamp();
        foreach (Cast::arr($meta[MediaKey::PREVIOUS_KEYS] ?? null) as $previous) {
            $previous = Cast::arr($previous);
            if (($previous['key'] ?? null) === $key && Cast::int($previous['at'] ?? null) > $since) {
                return true;
            }
        }

        return false;
    }
}
