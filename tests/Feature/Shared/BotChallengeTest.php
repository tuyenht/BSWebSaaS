<?php

declare(strict_types=1);

use App\Modules\Shared\Contracts\BotChallenge;
use App\Modules\Shared\Support\BotCheck\AltchaChallenge;
use App\Modules\Shared\Support\BotCheck\BotCheckOutcome;
use App\Modules\Shared\Support\BotCheck\BotCheckScope;
use App\Modules\Shared\Support\BotCheck\NoChallenge;
use App\Modules\Shared\Support\BotCheck\TurnstileChallenge;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Tests\Fixtures\BotCheckBrowser;

/*
 * The proof-of-work check behind Shared\Contracts\BotChallenge: a challenge answers once, for the use, the website and
 * the form it was made for, until its end; anything else is told apart by one outcome and nothing makes it throw.
 */

beforeEach(function (): void {
    BotCheckBrowser::light();
    Cache::flush();
    $this->check = app(BotChallenge::class);
});

/** The outcome of $answer on the contact form of website 1, or where the arguments say. */
function botOutcome(mixed $answer, BotCheckScope $scope = BotCheckScope::Contact, ?int $website = 1, string $form = 'contact'): ?BotCheckOutcome
{
    return app(BotChallenge::class)->verify($scope, $website, $form, $answer)?->outcome;
}

it('takes a solved challenge once', function (): void {
    $answer = BotCheckBrowser::answer($this->check->issue(BotCheckScope::Contact, 1, 'contact'), 1234.5);

    $result = $this->check->verify(BotCheckScope::Contact, 1, 'contact', $answer);
    expect($result->outcome)->toBe(BotCheckOutcome::Verified)->and($result->solveMs)->toBe(1234.5)
        ->and(botOutcome($answer))->toBe(BotCheckOutcome::Replayed)
        // the same challenge packed in another way is still the same challenge
        ->and(botOutcome(BotCheckBrowser::changed($answer, ['solution.time' => 7, 'extra' => 'x'])))->toBe(BotCheckOutcome::Replayed);
});

/*
 * tests/Fixtures/botcheck-solved.json: a challenge this server issued (key and clock below, the real cost), solved
 * by the npm package's own worker in node; tests/js/page-check.test.mjs solves the same one again. A change of the
 * format on either side breaks one of the two.
 */
it('takes the answer the browser solver gives to a challenge of this server', function (): void {
    config(['app.key' => 'base64:'.base64_encode(str_repeat('fixture-key-', 3))]);
    Carbon::setTestNow('2030-01-01 00:01:00 UTC');
    $answer = base64_encode((string) file_get_contents(base_path('tests/Fixtures/botcheck-solved.json')));

    expect(botOutcome($answer))->toBe(BotCheckOutcome::Verified);

    Carbon::setTestNow('2030-01-01 00:05:00 UTC');
    expect(botOutcome($answer))->toBe(BotCheckOutcome::Expired);
});

it('refuses a challenge used elsewhere than where it was made for', function (BotCheckScope $scope, ?int $website, string $form): void {
    $answer = BotCheckBrowser::answer($this->check->issue(BotCheckScope::Contact, 1, 'contact'));

    expect(botOutcome($answer, $scope, $website, $form))->toBe(BotCheckOutcome::WrongScope)
        ->and(botOutcome($answer))->toBe(BotCheckOutcome::Verified); // not spent by the wrong use
})->with([
    'the sign-in' => [BotCheckScope::Login, 1, ''],
    'another website' => [BotCheckScope::Contact, 2, 'contact'],
    'the platform' => [BotCheckScope::Contact, null, 'contact'],
    'another form' => [BotCheckScope::Contact, 1, 'quote'],
]);

it('refuses what was changed after signing', function (array $changes, BotCheckOutcome $outcome): void {
    $answer = BotCheckBrowser::answer($this->check->issue(BotCheckScope::Contact, 1, 'contact'));

    expect(botOutcome(BotCheckBrowser::changed($answer, $changes)))->toBe($outcome);
})->with([
    'a later end' => [fn (): array => ['challenge.parameters.expiresAt' => now()->getTimestamp() + 290], BotCheckOutcome::BadSignature],
    'no end' => [['challenge.parameters.expiresAt' => 0], BotCheckOutcome::BadSignature],
    'an end removed' => [['challenge.parameters.expiresAt' => null], BotCheckOutcome::BadSignature],
    'an end too far away' => [fn (): array => ['challenge.parameters.expiresAt' => now()->getTimestamp() + 301], BotCheckOutcome::BadSignature],
    'an endless end' => [['challenge.parameters.expiresAt' => 1e300], BotCheckOutcome::BadSignature],
    'an end already past' => [fn (): array => ['challenge.parameters.expiresAt' => now()->getTimestamp() - 5], BotCheckOutcome::BadSignature],
    'less work' => [['challenge.parameters.cost' => 1], BotCheckOutcome::BadSignature],
    'no key signature (the slow path)' => [['challenge.parameters.keySignature' => null], BotCheckOutcome::BadSignature],
    'another use named' => [fn (): array => ['challenge.parameters.data.s' => 'login', 'challenge.parameters.expiresAt' => now()->getTimestamp() + 60], BotCheckOutcome::BadSignature],
    'another use named, whose life is shorter' => [['challenge.parameters.data.s' => 'login'], BotCheckOutcome::BadSignature],
    'a use that does not exist' => [['challenge.parameters.data.s' => 'other'], BotCheckOutcome::BadSignature],
    'no signature' => [['challenge.signature' => null], BotCheckOutcome::BadSignature],
    'a wrong solution' => [['solution.derivedKey' => str_repeat('ab', 32)], BotCheckOutcome::BadSolution],
    'a solution that is no hex' => [['solution.derivedKey' => 'zz'], BotCheckOutcome::BadSolution],
]);

it('refuses a signed challenge whose end is past the longest life', function (int $life, BotCheckOutcome $outcome): void {
    config(['botcheck.life.contact' => $life]);
    $issued = $this->check->issue(BotCheckScope::Contact, 1, 'contact');
    config(['botcheck.life.contact' => 300]);

    expect(botOutcome(BotCheckBrowser::answer($issued)))->toBe($outcome);
})->with([[300, BotCheckOutcome::Verified], [3000, BotCheckOutcome::BadSignature]]);

it('says expired only of a challenge of ours that is over, whatever its solution', function (): void {
    $answer = BotCheckBrowser::answer($this->check->issue(BotCheckScope::Contact, 1, 'contact'));
    $this->travel(301)->seconds();

    expect(botOutcome($answer))->toBe(BotCheckOutcome::Expired)
        ->and(botOutcome(BotCheckBrowser::changed($answer, ['solution.derivedKey' => '00'])))->toBe(BotCheckOutcome::Expired)
        ->and(botOutcome(BotCheckBrowser::changed($answer, ['challenge.signature' => str_repeat('ab', 32)])))->toBe(BotCheckOutcome::BadSignature)
        ->and(botOutcome(BotCheckBrowser::changed($answer, ['challenge.parameters.cost' => 1])))->toBe(BotCheckOutcome::BadSignature);
});

it('tells a browser still solving from one that got no answer, and both from a sender that says nothing', function (?string $sent, bool $waiting, bool $failed): void {
    $result = $this->check->verify(BotCheckScope::Contact, 1, 'contact', $sent);

    expect($result->outcome)->toBe(BotCheckOutcome::Missing)->and($result->waiting)->toBe($waiting)->and($result->failed)->toBe($failed);
})->with([['wait', true, false], ['fail', false, true], ['', false, false], [null, false, false]]);

it('answers anything unreadable without throwing or reporting', function (mixed $sent, BotCheckOutcome $outcome): void {
    Exceptions::fake();

    expect(botOutcome($sent))->toBe($outcome);
    Exceptions::assertNothingReported();
})->with([
    'nothing' => [null, BotCheckOutcome::Missing],
    'empty' => ['', BotCheckOutcome::Missing],
    'still solving' => ['wait', BotCheckOutcome::Missing],
    'no answer got' => ['fail', BotCheckOutcome::Missing],
    'a list' => [['a' => ['b' => ['c']]], BotCheckOutcome::BadSignature],
    'a number' => [12, BotCheckOutcome::BadSignature],
    'no base64' => ['%%%', BotCheckOutcome::BadSignature],
    'no UTF-8' => ["\xff\xfe\x00", BotCheckOutcome::BadSignature],
    'no UTF-8 inside' => [base64_encode("{\"challenge\":\"\xff\"}"), BotCheckOutcome::BadSignature],
    'a JSON text' => [base64_encode('"x"'), BotCheckOutcome::BadSignature],
    'an end too large for a number' => [base64_encode('{"challenge":{"parameters":{"algorithm":"PBKDF2/SHA-256","nonce":"aa","salt":"aa","cost":1,"expiresAt":1e999,"data":{"s":"contact"}},"signature":"aa"},"solution":{"counter":1,"derivedKey":"aa"}}'), BotCheckOutcome::BadSignature],
    'an empty object' => [base64_encode('{}'), BotCheckOutcome::BadSignature],
    'lists where texts belong' => [base64_encode('{"challenge":{"parameters":{"nonce":[1],"data":[]},"signature":[]},"solution":{"counter":[],"derivedKey":{}}}'), BotCheckOutcome::BadSignature],
    'deeply nested' => [base64_encode(str_repeat('[', 700).str_repeat(']', 700)), BotCheckOutcome::BadSignature],
    'oversized' => [str_repeat('A', 5_000_000), BotCheckOutcome::BadSignature],
]);

it('says the store failed, once, when it cannot tell a first use from a second', function (): void {
    Exceptions::fake();
    $answer = BotCheckBrowser::answer($this->check->issue(BotCheckScope::Login, null));
    config(['cache.limiter' => 'no-such-store']);

    expect(botOutcome($answer, BotCheckScope::Login, null, ''))->toBe(BotCheckOutcome::StoreError);
    Exceptions::assertReportedCount(1);
});

it('carries no id and no form name, and never the same challenge twice', function (): void {
    $one = $this->check->issue(BotCheckScope::Contact, 987654, 'form-of-anna');
    $two = $this->check->issue(BotCheckScope::Contact, 987654, 'form-of-anna');

    expect(json_encode($one))->not->toContain('987654')->not->toContain('anna')
        ->and($one['parameters']['nonce'])->not->toBe($two['parameters']['nonce'])
        ->and($one['parameters']['expiresAt'])->toBeGreaterThan(now()->getTimestamp())
        ->and($one['ttl'])->toBe(300);
});

it('signs each scope with keys of its own, taken from the application key', function (): void {
    $keys = fn (BotCheckScope $scope): array => (fn (): array => $this->keys($scope))->call(new AltchaChallenge);
    $all = [...$keys(BotCheckScope::Contact), ...$keys(BotCheckScope::Login)];

    expect(array_unique($all))->toHaveCount(6);
    config(['app.key' => 'base64:'.base64_encode(str_repeat('x', 32))]);
    expect(array_intersect($all, $keys(BotCheckScope::Contact)))->toBe([]);
});

it('takes its driver from config; the other two set and check nothing', function (string $driver, string $class): void {
    config(['botcheck.driver' => $driver]);
    $check = app(BotChallenge::class);

    expect($check)->toBeInstanceOf($class)
        ->and($check->issue(BotCheckScope::Contact, 1, 'contact'))->toBeNull()
        ->and($check->verify(BotCheckScope::Contact, 1, 'contact', 'x'))->toBeNull();
})->with([['turnstile', TurnstileChallenge::class], ['off', NoChallenge::class]]);
