<?php

declare(strict_types=1);

namespace App\Modules\Shared\Support\BotCheck;

use AltchaOrg\Altcha\Algorithm\Pbkdf2;
use AltchaOrg\Altcha\Altcha;
use AltchaOrg\Altcha\CreateChallengeOptions;
use AltchaOrg\Altcha\Payload;
use AltchaOrg\Altcha\VerifySolutionOptions;
use App\Modules\Shared\Contracts\BotChallenge;
use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

/**
 * Proof of work in the ALTCHA format. The browser repeats a slow hash until it meets the prefix the server set;
 * the server picked the winning try itself, so it checks an answer with a few HMACs and never repeats the work.
 *
 * Nothing is stored for an open challenge: it carries its own end, its use, and a keyed hash of the website and
 * form it was made for (never their ids), all signed. Only a challenge that was used is remembered, until it has
 * ended, in the limiter's store. Its keys come from the application key by HKDF, one set per scope.
 */
final readonly class AltchaChallenge implements BotChallenge
{
    /** What the page's script leaves in the field while the browser is still solving (resources/js/page-check.js). */
    public const string WAITING = 'wait';

    /** The same, once it could not get or solve a challenge: this address refused or was slow, or the browser cannot. */
    public const string FAILED = 'fail';

    /** A real answer is about 800 characters; a longer one is refused before anything reads it. */
    public const int MAX_LENGTH = 2048;

    /** Levels of nesting a real answer has: itself, the challenge, its parameters, their data. */
    private const int MAX_DEPTH = 5;

    /** Seconds a used challenge is remembered after its end. */
    private const int REMEMBER_AFTER = 30;

    #[\Override]
    public function issue(BotCheckScope $scope, ?int $website, string $form = ''): array
    {
        [$signing, $solving, $binding] = $this->keys($scope);
        $life = $scope->life();

        $challenge = (new Altcha($signing, $solving))->createChallenge(new CreateChallengeOptions(
            algorithm: new Pbkdf2,
            cost: Cast::int(config('botcheck.cost')),
            counter: random_int(Cast::int(config('botcheck.tries.min')), Cast::int(config('botcheck.tries.max'))),
            expiresAt: now()->getTimestamp() + $life,
            data: ['s' => $scope->value, 'b' => $this->boundTo($binding, $website, $form)],
        ));

        // `ttl` sits beside the challenge, unsigned: the page's own clock may be wrong, so it counts from here
        return [...$challenge->toArray(), 'ttl' => $life];
    }

    #[\Override]
    public function verify(BotCheckScope $scope, ?int $website, string $form, mixed $payload): BotCheckResult
    {
        if (in_array($payload, [null, '', self::WAITING, self::FAILED], true)) {
            return new BotCheckResult(BotCheckOutcome::Missing, waiting: $payload === self::WAITING, failed: $payload === self::FAILED);
        }

        try {
            $answer = $this->read($payload);

            return $answer === null
                ? new BotCheckResult(BotCheckOutcome::BadSignature)
                : $this->check($scope, $website, $form, $answer);
        } catch (Throwable $e) {
            report($e); // nothing a sender writes leads here: a fault of ours

            return new BotCheckResult(BotCheckOutcome::StoreError);
        }
    }

    private function check(BotCheckScope $scope, ?int $website, string $form, Payload $answer): BotCheckResult
    {
        $challenge = $answer->challenge;
        $given = $challenge->parameters;

        // The keys of the use it names, so that an honest challenge of another use is told from a forged one;
        // that use is compared with this one below, once the signature has shown it was not changed.
        $named = $given->data['s'] ?? null;
        $named = is_string($named) ? BotCheckScope::tryFrom($named) : null;
        if ($named === null) {
            return new BotCheckResult(BotCheckOutcome::BadSignature);
        }

        // The signature before the end (the library looks at the end first), so that only a challenge of ours that
        // is over counts as expired, never one whose end was written by its sender.
        [$signing, $solving, $binding] = $this->keys($named);
        if (! hash_equals(hash_hmac('sha256', $given->toCanonicalJson(), $signing), (string) $challenge->signature)) {
            return new BotCheckResult(BotCheckOutcome::BadSignature);
        }
        $now = now()->getTimestamp();
        if ($given->expiresAt === null || $given->expiresAt > $now + $named->life()) {
            return new BotCheckResult(BotCheckOutcome::BadSignature); // no challenge this server sets
        }
        if ($given->expiresAt <= $now) {
            return new BotCheckResult(BotCheckOutcome::Expired);
        }

        $found = (new Altcha($signing, $solving))->verifySolution(new VerifySolutionOptions(payload: $answer, algorithm: new Pbkdf2));
        if ($found->expired) {
            return new BotCheckResult(BotCheckOutcome::Expired); // it ended since the lines above
        }

        $boundTo = $given->data['b'] ?? null;
        if ($named !== $scope || ! is_string($boundTo) || ! hash_equals($this->boundTo($binding, $website, $form), $boundTo)) {
            return new BotCheckResult(BotCheckOutcome::WrongScope);
        }
        if (! $found->verified) {
            return new BotCheckResult(BotCheckOutcome::BadSolution);
        }

        // One atomic step, so two sends of one answer side by side cannot both be first. The signature is the
        // same however the answer around it was written.
        $store = config('cache.limiter');
        $first = Cache::store(is_string($store) && $store !== '' ? $store : null)
            ->add('botcheck:used:'.$challenge->signature, 1, (int) $given->expiresAt - $now + self::REMEMBER_AFTER);

        return $first
            ? new BotCheckResult(BotCheckOutcome::Verified, solveMs: $answer->solution->time)
            : new BotCheckResult(BotCheckOutcome::Replayed);
    }

    /** The answer as sent, or null when it cannot be one. Bounded before it is decoded. */
    private function read(mixed $payload): ?Payload
    {
        if (! is_string($payload) || strlen($payload) > self::MAX_LENGTH) {
            return null;
        }
        $json = base64_decode($payload, true);
        $data = $json === false ? null : json_decode($json, true, self::MAX_DEPTH);
        if (! is_array($data)) {
            return null;
        }
        try {
            /** @var array<string, mixed> $data */
            return Payload::fromArray($data);
        } catch (Throwable) {
            return null;
        }
    }

    /** The website and form as the challenge carries them: a keyed hash, so neither can be read out of it. */
    private function boundTo(string $key, ?int $website, string $form): string
    {
        return substr(hash_hmac('sha256', ($website === null ? 'platform' : 'site:'.$website).'|'.$form, $key), 0, 32);
    }

    /**
     * Three keys of a scope, derived from the application key: for the signature, for the solution, for the
     * website and form.
     *
     * @return array{string, string, string}
     */
    private function keys(BotCheckScope $scope): array
    {
        $key = Cast::string(config('app.key'));
        if (str_starts_with($key, 'base64:')) {
            $key = (string) base64_decode(substr($key, 7), true);
        }
        if (strlen($key) < 16) {
            throw new RuntimeException('The bot check needs the application key.');
        }
        $bytes = hash_hkdf('sha256', $key, 96, 'bot-check:v1:'.$scope->value);

        return [substr($bytes, 0, 32), substr($bytes, 32, 32), substr($bytes, 64, 32)];
    }
}
