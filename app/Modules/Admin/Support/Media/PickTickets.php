<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Media;

use App\Modules\Admin\Support\OAuthRoundTrip;
use App\Modules\Admin\Support\SecretCipher;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * The tickets of the picks under way (PickTicket): kept on the server only, encrypted, under the hash of the
 * pick code, and gone MINUTES after they were opened at the latest, whatever happened to them since.
 *
 * The picker holds the pick code (mint()). A ticket is read only for the website, the member as they signed
 * in then (User::signInFingerprint()) and the browser session it was opened for: for anyone else, and once it
 * ended or cannot be read, there is no ticket. It changes state once, from waiting; one that was
 * forgotten meanwhile is never brought back.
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

    /** A new pick code. */
    public static function mint(): string
    {
        return Str::random(40);
    }

    /** Whether this has the shape of a pick code; it says nothing of whether the server minted it. */
    public static function isCode(mixed $code): bool
    {
        return is_string($code) && preg_match(self::CODE, $code) === 1;
    }

    /** Where the ticket of this pick code is kept: what a flow carries on the server in place of the code. */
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
            'answer_by' => now()->getTimestamp() + OAuthRoundTrip::answerSeconds(PictureSources::DRIVE_PURPOSE),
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
            more: ($held['more'] ?? null) === true,
            accessToken: is_string($held['token'] ?? null) ? $held['token'] : null,
            endsAt: CarbonImmutable::createFromTimestamp(Cast::int($held['ends_at'] ?? null)),
        );
    }

    /**
     * The files were chosen: the ticket now ends with the access token, when that is sooner.
     *
     * @param  list<string>  $ids
     */
    public function ready(PickTicket $ticket, #[SensitiveParameter] string $accessToken, int $seconds, array $ids, bool $more): bool
    {
        return $this->settle($ticket, [
            'state' => PickState::Ready->value,
            'token' => $accessToken,
            'ids' => $ids,
            'more' => $more,
        ], now()->getTimestamp() + $seconds);
    }

    public function cancel(PickTicket $ticket): bool
    {
        return $this->settle($ticket, ['state' => PickState::Cancelled->value]);
    }

    /** @param  string  $reason  one of PickTicket's reasons */
    public function fail(PickTicket $ticket, string $reason): bool
    {
        return $this->settle($ticket, ['state' => PickState::Failed->value, 'reason' => $reason]);
    }

    /** The pick is over: the ticket goes, with its access token. */
    public function forget(PickTicket $ticket): void
    {
        self::alone($ticket->key, static fn (): bool => Cache::forget(self::at($ticket->key)));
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

            return $seconds > 0 && Cache::put(self::at($ticket->key), self::seal([...$held, ...$change, 'ends_at' => $ends]), $seconds);
        });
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
