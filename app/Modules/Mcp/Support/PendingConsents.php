<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Support;

use App\Modules\Shared\Support\Cast;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * The consent screens a person has open, kept in their session under a random key each. The form sends the
 * key and the choice, nothing else, so what was shown is what is allowed. A key serves its own person, once,
 * for ten minutes.
 */
final readonly class PendingConsents
{
    private const string SESSION = 'mcp.consents';

    private const int SECONDS = 600;

    private const int MOST = 5;

    /** @return string the key the form sends back */
    public function open(Session $session, ConsentRequest $asked, int $siteId, int $userId): string
    {
        $now = now()->getTimestamp();
        $open = array_filter($this->all($session), static fn (mixed $one): bool => is_array($one) && Cast::int($one['until'] ?? 0) > $now);
        $key = Str::random(40);
        $open[$key] = ['asked' => $asked->toArray(), 'site' => $siteId, 'user' => $userId, 'until' => $now + self::SECONDS];
        $session->put(self::SESSION, array_slice($open, -self::MOST, null, true));

        return $key;
    }

    /**
     * Takes the key, so no other request can: two sent at the same moment both read the same session, and
     * the shared store lets one of them through.
     *
     * @return array{asked: ConsentRequest, site: int}|null null when it is unknown, late, used or another person's
     */
    public function claim(Session $session, string $key, int $userId): ?array
    {
        $one = $this->all($session)[$key] ?? null;
        $asked = is_array($one) && is_array($one['asked'] ?? null) ? ConsentRequest::fromArray($one['asked']) : null;
        if ($asked === null
            || Cast::int($one['user'] ?? 0) !== $userId
            || Cast::int($one['until'] ?? 0) <= now()->getTimestamp()
            || ! Cache::add($this->claimed($key), true, self::SECONDS + 60)) {
            return null;
        }

        return ['asked' => $asked, 'site' => Cast::int($one['site'] ?? 0)];
    }

    /** The choice could not be saved: the same screen may be sent once more. */
    public function release(string $key): void
    {
        Cache::forget($this->claimed($key));
    }

    /** The choice was made: the key is gone from the session, and stays taken in the shared store. */
    public function close(Session $session, string $key): void
    {
        $open = $this->all($session);
        unset($open[$key]);
        $session->put(self::SESSION, $open);
    }

    /** @return array<array-key, mixed> */
    private function all(Session $session): array
    {
        $open = $session->get(self::SESSION);

        return is_array($open) ? $open : [];
    }

    private function claimed(string $key): string
    {
        return 'mcp-consent:'.hash('sha256', $key);
    }
}
