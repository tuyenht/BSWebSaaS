<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Media;

use App\Modules\Admin\Support\OAuthRoundTrip;
use App\Modules\Admin\Support\SecretCipher;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use SensitiveParameter;

/**
 * The tickets of the picks under way (PickTicket): kept on the server only, encrypted, under the hash of the
 * pick code, and gone MINUTES after they were opened at the latest, whatever happened to them since.
 *
 * The picker makes the pick code itself, since Google's window has to open inside the click. The code is only
 * a handle and proves nothing: a ticket is read only for the website, the member as they signed in then
 * (User::signInFingerprint()) and the browser session it was opened for. For anyone else, and once it ended
 * or cannot be read, there is no ticket. It changes state once, from waiting; a ready one then gathers what
 * is known of its files and which of them came in. One that was forgotten meanwhile is never brought back.
 */
final readonly class PickTickets
{
    /** The longest a ticket lives. Longer than the way out and back may take (OAuthRoundTrip). */
    public const int MINUTES = 30;

    /**
     * How long a code that began a pick stays used, in seconds: longer than any flow it began can still come
     * back, so what an earlier pick left on its way never meets a later one.
     */
    private const int USED = self::MINUTES * 60 * 2;

    private const string CODE = '/\A[A-Za-z0-9]{40}\z/';

    /** Whether this has the shape of a pick code: 40 letters or digits. */
    public static function isCode(mixed $code): bool
    {
        return is_string($code) && preg_match(self::CODE, $code) === 1;
    }

    /**
     * Where the ticket of this pick code is kept: what a flow carries on the server in place of the code, and the
     * mark by which the picker tells the return page of that pick to close. It opens nothing: it is no pick code.
     */
    public static function keyOf(string $code): string
    {
        return hash('sha256', $code);
    }

    /** Opens the ticket of a pick that starts now; false when it is no pick code or began one before, even one forgotten since. */
    public function open(Request $request, string $code, string $source, ?int $folderId): bool
    {
        $holder = self::holder($request);
        if ($holder === null || ! self::isCode($code)) {
            return false;
        }
        $seconds = self::MINUTES * 60;
        $at = self::at(self::keyOf($code));
        // add() is an atomic set-if-absent: of two starts with one code only the first opens a ticket
        if (! Cache::add($at.':used', 1, self::USED)) {
            return false;
        }

        return Cache::put($at, self::seal([
            ...$holder,
            'source' => $source,
            'folder' => $folderId,
            'state' => PickState::Waiting->value,
            // a minute more: an answer at the last moment still has to be exchanged with the service
            'answer_by' => now()->getTimestamp() + OAuthRoundTrip::answerSeconds(PictureSources::DRIVE_PURPOSE) + 60,
            'ends_at' => now()->getTimestamp() + $seconds,
        ]), $seconds);
    }

    /** The ticket of the pick code the picker holds. */
    public function ofCode(Request $request, mixed $code): ?PickTicket
    {
        return is_string($code) && self::isCode($code) ? $this->ofKey($request, self::keyOf($code)) : null;
    }

    /** The ticket kept under this key (keyOf()). */
    public function ofKey(Request $request, string $key): ?PickTicket
    {
        $holder = self::holder($request);
        $held = self::held($key);
        if ($holder === null || $held === null) {
            return null;
        }
        foreach ($holder as $name => $value) {
            if (($held[$name] ?? null) !== $value) {
                return null;
            }
        }
        $state = PickState::tryFrom(Cast::string($held['state'] ?? null));

        return $state === null ? null : new PickTicket(
            key: $key,
            source: Cast::string($held['source'] ?? null),
            folderId: is_int($held['folder'] ?? null) ? $held['folder'] : null,
            state: $state,
            reason: is_string($held['reason'] ?? null) ? $held['reason'] : null,
            ids: Cast::strings($held['ids'] ?? null),
            chosen: Cast::int($held['chosen'] ?? null),
            files: self::files($held['files'] ?? null),
            imported: self::imports($held['imported'] ?? null),
            accessToken: is_string($held['token'] ?? null) ? $held['token'] : null,
        );
    }

    /**
     * The files were chosen: the ticket now ends with the access token, when that is sooner.
     *
     * @param  list<string>  $ids
     */
    public function ready(PickTicket $ticket, #[SensitiveParameter] string $accessToken, int $seconds, array $ids): bool
    {
        return $this->settle($ticket, [
            'state' => PickState::Ready->value,
            'token' => $accessToken,
            'ids' => $ids,
            'chosen' => count($ids),
        ], now()->getTimestamp() + $seconds);
    }

    public function cancel(PickTicket $ticket): bool
    {
        return $this->settle($ticket, ['state' => PickState::Cancelled->value]);
    }

    /**
     * @param  string  $reason  one of PickTicket's reasons
     * @param  int  $chosen  how many files were chosen, where that is why
     */
    public function fail(PickTicket $ticket, string $reason, int $chosen = 0): bool
    {
        return $this->settle($ticket, ['state' => PickState::Failed->value, 'reason' => $reason, 'chosen' => $chosen]);
    }

    /**
     * Keeps what the service says of the files at these places of the list.
     *
     * @param  array<int, array{name: string, size: int|null, mime: string, width: int|null, height: int|null, error: string|null}>  $files
     */
    public function describe(PickTicket $ticket, array $files): void
    {
        $this->gather($ticket, 'files', $files);
    }

    /** Keeps which library file (its ulid) the file at this place of the list became. */
    public function imported(PickTicket $ticket, int $place, string $ulid): void
    {
        $this->gather($ticket, 'imported', [$place => $ulid]);
    }

    /** The pick is over: the ticket goes, with its access token. It waits for no change under way: write() sees the mark. */
    public function forget(PickTicket $ticket): void
    {
        try {
            Cache::put(self::at($ticket->key).':over', 1, self::MINUTES * 60);
        } finally {
            Cache::forget(self::at($ticket->key)); // also when the store has no room for the mark
        }
    }

    /**
     * Writes how a waiting pick ended; false when it no longer waits.
     *
     * @param  array<string, mixed>  $change
     */
    private function settle(PickTicket $ticket, #[SensitiveParameter] array $change, ?int $endsAt = null): bool
    {
        return self::alone($ticket->key, static function () use ($ticket, $change, $endsAt): bool {
            $held = self::held($ticket->key);
            if ($held === null || ($held['state'] ?? null) !== PickState::Waiting->value) {
                return false;
            }
            $ends = Cast::int($held['ends_at'] ?? null);
            $ends = $endsAt === null ? $ends : min($ends, $endsAt);
            $seconds = $ends - now()->getTimestamp();

            return $seconds > 0 && self::write($ticket->key, [...$held, ...$change, 'ends_at' => $ends], $seconds);
        });
    }

    /**
     * Adds these entries to a part of a ready ticket, whose end stays as it was. Nothing is kept when the
     * pick is over, or when the ticket is being changed all the while: it can be asked for again.
     *
     * @param  array<int, mixed>  $entries
     */
    private function gather(PickTicket $ticket, string $part, array $entries): void
    {
        if ($entries === []) {
            return;
        }

        try {
            self::alone($ticket->key, static function () use ($ticket, $part, $entries): bool {
                $held = self::held($ticket->key);
                if ($held === null || ($held['state'] ?? null) !== PickState::Ready->value) {
                    return false;
                }
                $before = $held[$part] ?? null;
                $held[$part] = $entries + (is_array($before) ? $before : []);

                return self::write($ticket->key, $held, Cast::int($held['ends_at'] ?? null) - now()->getTimestamp());
            });
        } catch (LockTimeoutException) {
            // asked for again when it is needed
        }
    }

    /**
     * Whose a ticket is in this request, or null when it can be nobody's.
     *
     * @return array{site: int, user: int, account: string, session: string}|null
     */
    private static function holder(Request $request): ?array
    {
        $member = $request->user();
        $current = app(CurrentSite::class);

        return ! $member instanceof User || ! $current->hasId() || ! $request->hasSession() ? null : [
            'site' => $current->id(),
            'user' => $member->id,
            'account' => $member->signInFingerprint(),
            'session' => hash('sha256', $request->session()->getId()),
        ];
    }

    /**
     * @return array<array-key, mixed>|null what is kept under this key while it has not ended: a pick still
     *                                      waiting ends when its answer can no longer come
     */
    private static function held(string $key): ?array
    {
        $sealed = Cache::get(self::at($key));
        $held = is_string($sealed) ? json_decode(SecretCipher::decrypt($sealed), true) : null;

        if (! is_array($held)) {
            return null;
        }
        $end = $held[($held['state'] ?? null) === PickState::Waiting->value ? 'answer_by' : 'ends_at'] ?? null;

        return Cast::int($end) > now()->getTimestamp() ? $held : null;
    }

    /** @return array<int, array{name: string, size: int|null, mime: string, width: int|null, height: int|null, error: string|null}> */
    private static function files(mixed $held): array
    {
        $files = [];
        foreach (is_array($held) ? $held : [] as $place => $file) {
            if (is_int($place) && is_array($file)) {
                $files[$place] = [
                    'name' => Cast::string($file['name'] ?? null),
                    'size' => is_int($file['size'] ?? null) ? $file['size'] : null,
                    'mime' => Cast::string($file['mime'] ?? null),
                    // null too in a ticket written before they were kept
                    'width' => is_int($file['width'] ?? null) ? $file['width'] : null,
                    'height' => is_int($file['height'] ?? null) ? $file['height'] : null,
                    'error' => is_string($file['error'] ?? null) ? $file['error'] : null,
                ];
            }
        }

        return $files;
    }

    /** @return array<int, string> */
    private static function imports(mixed $held): array
    {
        return array_filter(is_array($held) ? $held : [], static fn (mixed $ulid, int|string $place): bool => is_int($place) && is_string($ulid), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * Writes a changed ticket; false when its pick was forgotten since it was read. The mark is looked for after
     * the write: forget() sets it before it deletes, so whichever comes last, the ticket is gone.
     *
     * @param  array<array-key, mixed>  $ticket
     */
    private static function write(string $key, #[SensitiveParameter] array $ticket, int $seconds): bool
    {
        $written = Cache::put(self::at($key), self::seal($ticket), $seconds);
        if (Cache::has(self::at($key).':over')) {
            Cache::forget(self::at($key));

            return false;
        }

        return $written;
    }

    /** @param  array<array-key, mixed>  $ticket */
    private static function seal(#[SensitiveParameter] array $ticket): string
    {
        return SecretCipher::encrypt(json_encode($ticket, JSON_THROW_ON_ERROR));
    }

    /**
     * Read, then written: the changes of one ticket go one at a time.
     *
     * @param  callable(): bool  $change
     */
    private static function alone(string $key, callable $change): bool
    {
        return Cache::lock(self::at($key).':change', 10)->block(5, $change) === true;
    }

    private static function at(string $key): string
    {
        return 'media-pick:'.$key;
    }
}
