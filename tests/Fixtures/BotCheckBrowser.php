<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use AltchaOrg\Altcha\Algorithm\Pbkdf2;
use AltchaOrg\Altcha\Altcha;
use AltchaOrg\Altcha\Challenge;
use AltchaOrg\Altcha\Payload;
use AltchaOrg\Altcha\SolveChallengeOptions;

/** What the page's script does with a challenge of the background bot check, in PHP: solves it and packs the answer. */
final class BotCheckBrowser
{
    /** Little work per challenge, so a test takes no time. Call before a challenge is issued. */
    public static function light(): void
    {
        config(['botcheck.driver' => 'altcha', 'botcheck.cost' => 5, 'botcheck.tries' => ['min' => 1, 'max' => 4]]);
    }

    /** @param  array<string, mixed>|null  $issued */
    public static function answer(?array $issued, ?float $timeMs = null): string
    {
        $challenge = Challenge::fromArray((array) $issued);
        $solution = (new Altcha)->solveChallenge(new SolveChallengeOptions(challenge: $challenge, algorithm: new Pbkdf2));
        $data = (new Payload($challenge, $solution))->toArray();
        $data['solution']['time'] = $timeMs ?? 420.5;

        return base64_encode((string) json_encode($data));
    }

    /**
     * An answer with some of its parts changed after the challenge was signed.
     *
     * @param  array<string, mixed>  $changes  dotted path → value
     */
    public static function changed(string $answer, array $changes): string
    {
        $data = json_decode((string) base64_decode($answer, true), true);
        foreach ($changes as $path => $value) {
            data_set($data, $path, $value);
        }

        return base64_encode((string) json_encode($data));
    }
}
