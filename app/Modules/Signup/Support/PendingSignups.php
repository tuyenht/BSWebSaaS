<?php

declare(strict_types=1);

namespace App\Modules\Signup\Support;

use App\Modules\Shared\Support\Cast;
use App\Modules\Signup\Data\GoogleAccount;
use App\Modules\Signup\Notifications\SignupCodeNotification;
use App\Modules\Tenancy\Support\ContactPhone;
use App\Modules\Tenancy\Support\EmailAddress;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Notification;
use LogicException;
use SensitiveParameter;
use Throwable;

/**
 * Sign-ups waiting for their email code, and the limits around them. Held only in a cache store
 * shared by every worker (config signup.store), never in the database: an address nobody has
 * proved leaves no row behind.
 *
 * Each sign-up is found by an opaque random token (never the email, which must not travel in an
 * address); the cache key is a hash of the token. The sign-up itself is written once, with its token,
 * and never again, so nothing done in parallel can bring back one that was forget()-ten. Its code
 * lives beside it under its own key: kept only as an HMAC under a key derived from the application
 * key, bound to the sign-up, for 10 minutes. A sign-up passes its code once: the first right check
 * claims it with one atomic add, and any other check, parallel or later, finds it used. Changing the
 * email (changeEmail()) ends a sign-up by the same claim and goes on as a new one, so of a right code
 * and a change of email at the same moment only one passes, and of two changes only one mails a code.
 *
 * A sign-up made with Google holds that Google account in place of a password. When Google runs its
 * mailbox, the account proves it and no code is mailed (proveByGoogle()); any other address needs its code.
 *
 * The limits are the signed rules of the sign-up board, counted per person (EmailAddress::identity,
 * so an+1@… and an+2@… share them) and never per sign-up, so starting over resets nothing:
 *  - a new code at most every 60 seconds, and at most 5 codes per email in 24 hours;
 *  - 5 wrong codes lock the email for 15 minutes: no code is checked or sent meanwhile, and the
 *    code that was out is dropped;
 *  - each network address may start config(signup.per_ip_per_hour) sign-ups an hour, have
 *    config(signup.mails_per_ip_per_hour) codes mailed an hour, and send
 *    config(signup.posts_per_ip_per_minute) form posts a minute (mayPost()): an IPv4 address counts
 *    alone, an IPv6 address by its /64 (what one line or one machine is given). The mail cap keeps
 *    one address from mailing many people; it does not keep it from using up the five codes a day of
 *    one email it names, which the five-a-day rule allows;
 *  - when the codes mailed in a one-hour window, over all networks and people, reach
 *    config(signup.mail_alert_per_hour), that is reported once for the window (SignupMailSurge) and
 *    they are still sent: these codes leave through the same outbox as the sign-in codes and password
 *    links of every website;
 *  - one sign-up may change its email EMAIL_CHANGES times, however many networks ask: with the limits
 *    above, that bounds how many addresses one sign-up can have a code mailed to;
 *  - each code takes at most 5 checks of its own (a count kept beside it and dropped with it), so
 *    however the person's count lapses and restarts while a code is out, no code is guessed at more
 *    than five times.
 *
 * A sign-up remembers the browser session that started it (a hash of the session id), so a second
 * start by the same person from the same session within the resend wait (a double press of
 * «Tiếp tục», Back and the form sent again, a second tab) can go on with the sign-up whose code was
 * mailed (sibling()) instead of one that has no code.
 */
final class PendingSignups
{
    public const int PENDING_MINUTES = 60;

    public const int CODE_MINUTES = 10;

    public const int RESEND_SECONDS = 60;

    public const int MAILS_PER_DAY = 5;

    public const int WRONG_CODES = 5;

    public const int LOCK_MINUTES = 15;

    public const int EMAIL_CHANGES = 5;

    /** In place of a proof (usedKey()): the sign-up goes on as the one whose encrypted token follows. */
    private const string MOVED = 'moved:';

    /**
     * Starts a sign-up and returns its token, without sending a code (sendCode()). The values are
     * expected to have passed the form's checks; the email and phone are normalised here again.
     *
     * It holds a password or the Google account it was made with, one of them: a sign-up with neither
     * would make an account nobody can sign in to.
     */
    public function start(
        string $name,
        string $email,
        ?string $phone,
        #[SensitiveParameter] ?string $password,
        ?string $plan,
        ?string $cycle,
        string $termsVersion,
        bool $marketingOptIn,
        string $ip,
        ?string $session = null,
        ?GoogleAccount $google = null,
    ): string|SignupRefusal {
        if (($password === null || $password === '') === ($google === null)) {
            throw new LogicException('A sign-up holds a password or a Google account, one of them.');
        }

        $address = EmailAddress::normalize($email);
        $identity = EmailAddress::identity($email);
        if ($address === null || $identity === null) {
            return SignupRefusal::InvalidEmail;
        }

        $e164 = null;
        if ($phone !== null && trim($phone) !== '') {
            $e164 = ContactPhone::normalize($phone);
            if ($e164 === null) {
                return SignupRefusal::InvalidPhone;
            }
        }

        // counted before the check (one atomic increment), so parallel requests cannot slip past
        if ($this->limiter()->hit('signup:ip:'.$this->network($ip), 3600) > $this->perIpPerHour()) {
            return SignupRefusal::IpLimit;
        }

        $token = bin2hex(random_bytes(20));
        $this->put($token, [
            'name' => trim($name),
            'email' => $address,
            'identity' => $identity,
            'phone' => $e164,
            'password' => $password === null || $password === '' ? null : Crypt::encryptString($password),
            'google' => $google?->toArray(),
            'plan' => $plan,
            'cycle' => $cycle,
            'terms_version' => $termsVersion,
            'marketing_opt_in' => $marketingOptIn,
            'session' => $session === null ? null : $this->sessionKey($session),
        ]);

        return $token;
    }

    public function find(string $token): ?PendingSignup
    {
        $record = $this->record($token);

        return $record === null ? null : $this->toSignup($token, $record);
    }

    /**
     * Mails a new code (the one sent before stops working), for a request from $ip. Null when sent;
     * otherwise why not, with resendIn() / lockedFor() telling how long to wait.
     */
    public function sendCode(string $token, string $ip): ?SignupRefusal
    {
        $record = $this->record($token);
        if ($record === null || $this->used($token)) {
            return SignupRefusal::Unknown;
        }

        $refusal = $this->mailRefusal(Cast::string($record['identity']), $ip);
        if ($refusal !== null) {
            return $refusal;
        }
        $this->mailCode($token, $record);

        return null;
    }

    /**
     * «Đổi email»: the sign-up goes on under another email, everything else as it was given, and a code
     * is mailed there. Returns the token of the sign-up that goes on; the one named by $token is over from
     * that moment, its code included. Refused, it is left as it was, and its code still works.
     *
     * It counts as a sign-up started from this network and as a code mailed to that email, like starting
     * again at step 1 with it, so changing back and forth passes no limit. Whether the email has an
     * account is not looked at here, as at step 1.
     *
     * Each change keeps the sign-up for a fresh PENDING_MINUTES, on purpose: EMAIL_CHANGES bounds how long.
     * A change refused for its email still counts for the network, on purpose: counting first is the strict side.
     *
     * $session: the browser session that asked, the only one latest() leads on from the old sign-up.
     */
    public function changeEmail(string $token, string $email, string $ip, string $session): string|SignupRefusal
    {
        $record = $this->record($token);
        if ($record === null || $this->used($token)) {
            return SignupRefusal::Unknown;
        }
        $address = EmailAddress::normalize($email);
        $identity = EmailAddress::identity($email);
        if ($address === null || $identity === null) {
            return SignupRefusal::InvalidEmail;
        }
        // carried from one sign-up to the next, each of which is left once, so no count is lost
        $changes = Cast::int($record['changes'] ?? null, 0) + 1;
        if ($changes > self::EMAIL_CHANGES) {
            return SignupRefusal::ChangeLimit;
        }
        if ($this->limiter()->hit('signup:ip:'.$this->network($ip), 3600) > $this->perIpPerHour()) {
            return SignupRefusal::IpLimit;
        }
        $refusal = $this->mailRefusal($identity, $ip);
        if ($refusal !== null) {
            return $refusal;
        }

        $next = bin2hex(random_bytes(20));
        $record = [...$record, 'email' => $address, 'identity' => $identity, 'session' => $this->sessionKey($session), 'changes' => $changes];
        $this->put($next, $record);
        // the claim a right code makes too (verify()): whichever comes second finds the sign-up over
        if (! $this->store()->add($this->usedKey($token), self::MOVED.Crypt::encryptString($next), now()->addMinutes(self::PENDING_MINUTES))) {
            $this->forget($next);

            return SignupRefusal::Unknown;
        }
        try {
            $this->mailCode($next, $record);
        } catch (Throwable $e) {
            // No code went out: the sign-up and the code it has go on. A request of the same browser may
            // have the new token by now, so that one leads back (latest()). It cannot when that request
            // changed the email once more: then the sign-up goes on from there, and this one is over.
            if ($this->store()->add($this->usedKey($next), self::MOVED.Crypt::encryptString($token), now()->addMinutes(self::PENDING_MINUTES))) {
                $this->forget($next);
                $this->store()->forget($this->usedKey($token));
            } else {
                $this->forget($token);
            }

            throw $e;
        }
        $this->forget($token);

        return $next;
    }

    /**
     * The sign-up $token goes on as, after its email was changed (once or more) from this browser session;
     * $token itself when it was not, or when another session asks. An answer that raced the change may
     * leave the old token in the session: this leads it on. It also leads back from a change that came to
     * nothing (its code could not be mailed) to the sign-up it was made from.
     */
    public function latest(string $token, string $session): string
    {
        $last = $token;
        // one step more than the changes: the step back from a change that came to nothing
        for ($i = 0; $i <= self::EMAIL_CHANGES; $i++) {
            $next = $this->movedTo($last);
            // back at the start: a change is being undone at this moment
            if ($next === null || $next === $token) {
                break;
            }
            $last = $next;
        }
        if ($last === $token) {
            return $token;
        }
        $owner = $this->record($last)['session'] ?? null;

        return is_string($owner) && hash_equals($owner, $this->sessionKey($session)) ? $last : $token;
    }

    /** Whether this sign-up has a code out that may still be checked. */
    public function codeOut(string $token): bool
    {
        return $this->store()->has($this->codeKey($token));
    }

    /** Whether the email of this sign-up was mailed its codes of the day: none can be sent until the day is over. */
    public function mailsUsedUp(string $token): bool
    {
        $record = $this->record($token);

        return $record !== null
            && $this->limiter()->tooManyAttempts('signup:mail-day:'.$this->person(Cast::string($record['identity'])), self::MAILS_PER_DAY);
    }

    /** Counts a request from $ip for a code to this person, and says why none may be sent (null: one may). */
    private function mailRefusal(string $identity, string $ip): ?SignupRefusal
    {
        // counted before anything else is looked at, so every request for a code from this network
        // counts, whoever's email it names
        if ($this->limiter()->hit('signup:ip-mail:'.$this->network($ip), 3600) > $this->mailsPerIpPerHour()) {
            return SignupRefusal::IpLimit;
        }

        $person = $this->person($identity);
        if ($this->locked($person)) {
            return SignupRefusal::Locked;
        }
        // each limit is counted before it is checked (one atomic increment), so two clicks at once
        // cannot both send
        if ($this->limiter()->hit('signup:resend:'.$person, self::RESEND_SECONDS) > 1) {
            return SignupRefusal::ResendTooSoon;
        }
        if ($this->limiter()->hit('signup:mail-day:'.$person, 86400) > self::MAILS_PER_DAY) {
            return SignupRefusal::DailyMailCap;
        }

        return null;
    }

    /**
     * Makes a new code for a sign-up and mails it.
     *
     * @param  array<string, mixed>  $record
     */
    private function mailCode(string $token, array $record): void
    {
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $this->store()->put($this->codeKey($token), [
            'code_hmac' => $this->codeHmac($token, $code),
            'expires_at' => now()->addMinutes(self::CODE_MINUTES)->getTimestamp(),
        ], now()->addMinutes(self::CODE_MINUTES));
        // a new code starts with all of its own checks
        $this->limiter()->clear($this->triesKey($token));

        // the person's newest code, so a second start from the same session can find it (sibling())
        $this->store()->put($this->newestKey($this->person(Cast::string($record['identity']))), Crypt::encryptString($token), now()->addMinutes(self::CODE_MINUTES));

        $mail = new SignupCodeNotification(Cast::string($record['name']), $code, self::CODE_MINUTES);
        $mail->locale(app()->getLocale());
        Notification::route('mail', Cast::string($record['email']))->notify($mail);

        if ($this->limiter()->hit('signup:mail-all', 3600) === Cast::int(config('signup.mail_alert_per_hour'), 100)) {
            report(new SignupMailSurge);
        }
    }

    /**
     * Checks a code. On success the sign-up is used up and returned (the caller creates the account
     * from it, then forget()s it; a used sign-up passes no code again, so a failed account creation
     * means starting over); otherwise why not.
     *
     * Each check is counted (one atomic increment) before the code is compared, and a check whose
     * count is past five is refused uncompared, so however many run in parallel, at most five
     * guesses per person reach a code in the window. The count is never reset (neither by the lock
     * nor by a right code); it lapses on its own. The lock is looked at again after the compare, so a right code that raced
     * the fifth wrong one still loses to the lock.
     */
    public function verify(string $token, string $code): PendingSignup|SignupRefusal
    {
        $record = $this->record($token);
        if ($record === null) {
            return SignupRefusal::Unknown;
        }

        $person = $this->person(Cast::string($record['identity']));
        if ($this->locked($person)) {
            return SignupRefusal::Locked;
        }
        $sent = $this->store()->get($this->codeKey($token));
        if (! is_array($sent) || ! is_string($sent['code_hmac'] ?? null) || Cast::int($sent['expires_at'] ?? null, 0) <= now()->getTimestamp()) {
            return SignupRefusal::Expired;
        }

        $attempts = $this->limiter()->hit('signup:attempts:'.$person, self::LOCK_MINUTES * 60);
        if ($attempts > self::WRONG_CODES) {
            $this->lock($token, $person);

            return SignupRefusal::Locked;
        }
        // the code's own count, kept no longer than the code lives; past five it is dropped uncompared
        $tries = $this->limiter()->hit($this->triesKey($token), self::CODE_MINUTES * 60);
        if ($tries > self::WRONG_CODES) {
            $this->dropCode($token);

            return SignupRefusal::Expired;
        }

        // typed in groups or pasted with spaces ("482 913") is the same code
        $typed = (string) preg_replace('/\s+/u', '', $code);
        $right = preg_match('/\A\d{6}\z/', $typed) === 1 && hash_equals($sent['code_hmac'], $this->codeHmac($token, $typed));

        if ($this->locked($person)) {
            return SignupRefusal::Locked;
        }

        if ($right) {
            // one atomic claim: of two checks with the right code at once, only the first passes. The proof
            // is held by no session yet: the caller hands it to the session it renews (holdProof())
            if (! $this->store()->add($this->usedKey($token), '', now()->addMinutes(self::PENDING_MINUTES))) {
                return SignupRefusal::Expired;
            }
            // the code proves the mailbox as of when it was mailed, however late it is typed: what the account's
            // holder proved in between is newer
            $this->markProved($token, Cast::int($sent['expires_at']) - self::CODE_MINUTES * 60);
            $this->dropCode($token);

            return $this->toSignup($token, $record);
        }

        if ($attempts >= self::WRONG_CODES) {
            $this->lock($token, $person);

            return SignupRefusal::Locked;
        }
        if ($tries >= self::WRONG_CODES) {
            $this->dropCode($token);

            return SignupRefusal::Expired;
        }

        return SignupRefusal::WrongCode;
    }

    /**
     * Passes step 2 without a code, for a sign-up made with Google: only when Google runs the mailbox itself
     * and it is still the address the sign-up goes on with. The proof is handed to $session at once. False
     * leaves the sign-up as it was: it needs a code like any other. The email is proved as of Google's answer,
     * not of this moment: the card it filled may have been left open while the email was proved elsewhere.
     */
    public function proveByGoogle(string $token, string $session): bool
    {
        $record = $this->record($token);
        $google = GoogleAccount::fromArray($record['google'] ?? null);
        if ($record === null || $google === null || ! $google->vouched
            || EmailAddress::normalize($google->email) !== $record['email']) {
            return false;
        }

        // the claim a right code makes too (verify())
        if (! $this->store()->add($this->usedKey($token), $this->sessionKey($session), now()->addMinutes(self::PENDING_MINUTES))) {
            return false;
        }
        $this->markProved($token, $google->at);

        return true;
    }

    /**
     * When the email of this sign-up was proved (a timestamp), kept until the sign-up is forgotten; null
     * when it was not, or nobody knows any more.
     */
    public function provedAt(string $token): ?int
    {
        $at = $this->store()->get($this->provedAtKey($token));

        return is_numeric($at) ? (int) $at : null;
    }

    /**
     * A sign-up whose code was proved and that is still kept (the step that makes the account has not
     * forgotten it yet); null otherwise.
     */
    public function proved(string $token): ?PendingSignup
    {
        $record = $this->record($token);

        $proof = $record === null ? null : $this->store()->get($this->usedKey($token));

        // a sign-up left by a change of email is over too, but nobody proved it
        return $record !== null && is_string($proof) && ! str_starts_with($proof, self::MOVED) ? $this->toSignup($token, $record) : null;
    }

    /**
     * Hands the proof of a proved sign-up to one session (the one renewed for it): only that session may
     * go on from the proof again (holdsProof()). A copy of the session from before the renewal, brought
     * back by any request that read it first and saved it after, holds the sign-up but not its proof.
     */
    public function holdProof(string $token, string $session): void
    {
        $this->store()->put($this->usedKey($token), $this->sessionKey($session), now()->addMinutes(self::PENDING_MINUTES));
    }

    /** Whether $session is the one the proof of this sign-up was handed to (holdProof()). */
    public function holdsProof(string $token, string $session): bool
    {
        $holder = $this->store()->get($this->usedKey($token));

        return is_string($holder) && $holder !== '' && hash_equals($holder, $this->sessionKey($session));
    }

    /**
     * When $token has no code out, the sign-up of the same person, started from the same browser
     * session, that holds the person's newest code: the one to go on with. Null when $token has a
     * code, or there is no such sign-up (another session's sign-up is never handed over). Null too when
     * $token's code was proved: a proved sign-up is never swapped for a newer one, or a copy of the
     * session from before the proof could start one for the same email and drop the proved sign-up.
     */
    public function sibling(string $token, string $session): ?string
    {
        $record = $this->record($token);
        // the code is read before the proof: verify() claims the proof before it drops the code, so a
        // code a proof dropped is never seen gone while that proof is still unseen. A code that went
        // another way (expiry, a lock, the last wrong try) between a right check and its claim can
        // still be seen gone first; the sign-up then only has to start again, and nothing passes to
        // another session (the one handed over is this session's own)
        if ($record === null || $this->store()->has($this->codeKey($token)) || $this->used($token)) {
            return null;
        }

        $newest = $this->store()->get($this->newestKey($this->person(Cast::string($record['identity']))));
        try {
            $other = is_string($newest) ? Crypt::decryptString($newest) : null;
        } catch (DecryptException) {
            $other = null;
        }
        if ($other === null || $other === $token) {
            return null;
        }

        $sibling = $this->record($other);
        $owner = $sibling['session'] ?? null;

        return $sibling !== null
            && $sibling['identity'] === $record['identity']
            && is_string($owner) && hash_equals($owner, $this->sessionKey($session))
            && ! $this->used($other)
            && $this->store()->has($this->codeKey($other))
            ? $other : null;
    }

    /** Whether the network of $ip may still start a sign-up this hour (looked at, not counted). */
    public function ipMayStart(string $ip): bool
    {
        return ! $this->limiter()->tooManyAttempts('signup:ip:'.$this->network($ip), $this->perIpPerHour());
    }

    /** Whether the network of $ip may still have a code mailed this hour (looked at, not counted). */
    public function ipMayMail(string $ip): bool
    {
        return ! $this->limiter()->tooManyAttempts('signup:ip-mail:'.$this->network($ip), $this->mailsPerIpPerHour());
    }

    /**
     * Counts one sign-up form post from the network of $ip and says whether it is within
     * config(signup.posts_per_ip_per_minute) this minute.
     */
    public function mayPost(string $ip): bool
    {
        $key = 'signup:posts:'.$this->network($ip);
        $limit = max(1, Cast::int(config('signup.posts_per_ip_per_minute'), 20));
        $limiter = $this->limiter();

        // the look frees a full counter whose minute is over; the count then decides, so posts at the same moment cannot pass together
        return ! $limiter->tooManyAttempts($key, $limit) && $limiter->hit($key, 60) <= $limit;
    }

    public function forget(string $token): void
    {
        $this->store()->forget($this->key($token));
        $this->store()->forget($this->provedAtKey($token));
        $this->dropCode($token);
    }

    /**
     * How many more codes may be tried for this sign-up before it locks or its code is dropped: the
     * smaller of what the person and the code that is out have left (0 = none).
     */
    public function triesLeft(string $token): int
    {
        $record = $this->record($token);
        if ($record === null) {
            return 0;
        }
        $person = $this->person(Cast::string($record['identity']));

        return max(0, min(
            self::WRONG_CODES - Cast::int($this->limiter()->attempts('signup:attempts:'.$person)),
            self::WRONG_CODES - Cast::int($this->limiter()->attempts($this->triesKey($token))),
        ));
    }

    /** Seconds until a new code may be sent for this sign-up (0 = now). */
    public function resendIn(string $token): int
    {
        $record = $this->record($token);

        return $record === null ? 0 : $this->limiter()->availableIn('signup:resend:'.$this->person(Cast::string($record['identity'])));
    }

    /** Seconds the lock after five wrong codes still lasts for this sign-up (0 = not locked). */
    public function lockedFor(string $token): int
    {
        $record = $this->record($token);
        if ($record === null) {
            return 0;
        }
        $person = $this->person(Cast::string($record['identity']));

        return $this->locked($person) ? $this->limiter()->availableIn('signup:lock:'.$person) : 0;
    }

    /** Locks the person and drops the code that was out; the wrong-code count is left to lapse. */
    private function lock(string $token, string $person): void
    {
        $this->limiter()->hit('signup:lock:'.$person, self::LOCK_MINUTES * 60);
        $this->dropCode($token);
    }

    /** The code that is out stops working, and its own count of checks goes with it. */
    private function dropCode(string $token): void
    {
        $this->store()->forget($this->codeKey($token));
        $this->limiter()->clear($this->triesKey($token));
    }

    /**
     * Reads the shared store, which other workers change at any moment: asked twice, it may answer
     * differently.
     *
     * @phpstan-impure
     */
    private function locked(string $person): bool
    {
        return $this->limiter()->tooManyAttempts('signup:lock:'.$person, 1);
    }

    /** @param  array<string, mixed>  $record */
    private function toSignup(string $token, array $record): PendingSignup
    {
        return new PendingSignup(
            token: $token,
            name: Cast::string($record['name']),
            email: Cast::string($record['email']),
            emailIdentity: Cast::string($record['identity']),
            phone: is_string($record['phone'] ?? null) ? $record['phone'] : null,
            encryptedPassword: is_string($record['password'] ?? null) ? $record['password'] : null,
            plan: is_string($record['plan'] ?? null) ? $record['plan'] : null,
            cycle: is_string($record['cycle'] ?? null) ? $record['cycle'] : null,
            termsVersion: Cast::string($record['terms_version']),
            marketingOptIn: ($record['marketing_opt_in'] ?? false) === true,
            google: GoogleAccount::fromArray($record['google'] ?? null),
        );
    }

    /** @return array<string, mixed>|null */
    private function record(string $token): ?array
    {
        if (preg_match('/\A[0-9a-f]{40}\z/', $token) !== 1) {
            return null;
        }
        $record = $this->store()->get($this->key($token));

        /** @var array<string, mixed>|null */
        return is_array($record) && is_string($record['identity'] ?? null) ? $record : null;
    }

    /**
     * Written once, when its token is made (start(), changeEmail()): nothing else puts a sign-up, so a
     * forgotten one stays gone.
     *
     * @param  array<string, mixed>  $record
     */
    private function put(string $token, array $record): void
    {
        $this->store()->put($this->key($token), $record, now()->addMinutes(self::PENDING_MINUTES));
    }

    /** Whether the sign-up is over: its code was proved, or its email changed (it goes on as another one). */
    private function used(string $token): bool
    {
        return $this->store()->has($this->usedKey($token));
    }

    /** The token a change of email (or its undoing) left this sign-up for, or null. */
    private function movedTo(string $token): ?string
    {
        $claim = $this->store()->get($this->usedKey($token));
        if (! is_string($claim) || ! str_starts_with($claim, self::MOVED)) {
            return null;
        }
        try {
            return Crypt::decryptString(substr($claim, strlen(self::MOVED)));
        } catch (DecryptException) {
            return null;
        }
    }

    private function key(string $token): string
    {
        return 'signup:pending:'.hash('sha256', $token);
    }

    private function codeKey(string $token): string
    {
        return 'signup:code:'.hash('sha256', $token);
    }

    private function triesKey(string $token): string
    {
        return 'signup:code-tries:'.hash('sha256', $token);
    }

    private function usedKey(string $token): string
    {
        return 'signup:used:'.hash('sha256', $token);
    }

    /** Written by the one request whose claim of the proof passed. */
    private function markProved(string $token, int $at): void
    {
        $this->store()->put($this->provedAtKey($token), $at, now()->addMinutes(self::PENDING_MINUTES));
    }

    private function provedAtKey(string $token): string
    {
        return 'signup:proved-at:'.hash('sha256', $token);
    }

    private function newestKey(string $person): string
    {
        return 'signup:newest:'.$person;
    }

    /** A session id as a sign-up keeps it: hashed, so the cache never holds a usable session id. */
    private function sessionKey(string $session): string
    {
        return hash('sha256', 'signup-session|'.$session);
    }

    /**
     * The network a sign-up comes from, hashed: an IPv4 address by itself, an IPv6 address by its
     * first 64 bits (one line or one machine is handed a whole /64, so counting each address alone
     * would give it billions of tries). An IPv4 address written as IPv6 (::ffff:a.b.c.d) counts as
     * that IPv4 address.
     */
    public function network(string $ip): string
    {
        $binary = filter_var($ip, FILTER_VALIDATE_IP) === false ? false : inet_pton($ip);
        if ($binary === false) {
            return hash('sha256', 'raw|'.$ip);
        }
        if (strlen($binary) === 16 && str_starts_with($binary, str_repeat("\0", 10)."\xff\xff")) {
            $binary = substr($binary, 12);
        }

        return hash('sha256', strlen($binary) === 16 ? 'v6|'.substr($binary, 0, 8) : 'v4|'.$binary);
    }

    /** The limits' key for a person: keyed, so the cache never holds the email in the clear. */
    private function person(string $identity): string
    {
        return hash_hmac('sha256', $identity, $this->secret('signup-person'));
    }

    private function codeHmac(string $token, string $code): string
    {
        return hash_hmac('sha256', hash('sha256', $token).'|'.$code, $this->secret('signup-code'));
    }

    /** A key for one purpose, derived from the application key. */
    private function secret(string $purpose): string
    {
        return hash_hmac('sha256', $purpose, Crypt::getKey(), true);
    }

    private function perIpPerHour(): int
    {
        return max(1, Cast::int(config('signup.per_ip_per_hour'), 10));
    }

    private function mailsPerIpPerHour(): int
    {
        return max(1, Cast::int(config('signup.mails_per_ip_per_hour'), 20));
    }

    private function store(): Repository
    {
        $store = config('signup.store');

        return Cache::store(is_string($store) && $store !== '' ? $store : null);
    }

    private function limiter(): RateLimiter
    {
        return new RateLimiter($this->store());
    }
}
