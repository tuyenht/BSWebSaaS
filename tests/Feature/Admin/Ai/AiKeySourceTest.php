<?php

declare(strict_types=1);

use App\Modules\Admin\Models\Ai\AiModel;
use App\Modules\Admin\Models\Ai\AiModelChannel;
use App\Modules\Admin\Models\Ai\AiProvider;
use App\Modules\Admin\Models\Ai\AiProviderKey;
use App\Modules\Admin\Support\Ai\AiKeyUnreadable;
use App\Modules\Admin\Support\Ai\AiKeyVault;
use App\Modules\Admin\Support\Ai\StoredAiKeys;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiKeyUnavailable;
use App\Modules\Shared\Ai\AiProviderCall;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Ai\AnthropicTextTranslator;
use App\Modules\Shared\Ai\TextTranslationAgent;
use App\Modules\Shared\Contracts\AiKeySource;
use App\Modules\Shared\Events\AiDailyCeilingReached;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Ai\AiManager;
use Laravel\Ai\Events\PromptingAgent;

/*
 * Where the key of an AI call comes from: the console's stored keys, or the server configuration while none
 * is stored. No provider is ever called: every request is faked.
 */

const AKS_SERVER = 'test-server-key-0000';

beforeEach(function (): void {
    aksWipe();
    config(['ai.providers.anthropic.key' => AKS_SERVER, 'bs-ai.translate.provider' => 'anthropic', 'bs-ai.translate.repair' => false]);
    aksAnswers();
});

afterEach(function (): void {
    aksWipe();
});

function aksWipe(): void
{
    DB::connection('pgsql_admin')->statement('truncate ai_providers, ai_models, ai_usage_daily, platform_settings restart identity cascade');
}

function aksAnswers(): void
{
    Http::fake(['*' => Http::response([
        'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-4-5', 'stop_reason' => 'end_turn',
        'content' => [['type' => 'text', 'text' => json_encode(['translations' => ['Contact us']])]],
        'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
    ])]);
}

/** @param  array<string, mixed>  $with */
function aksProvider(array $with = []): AiProvider
{
    return AiProvider::query()->create([
        'name' => 'Anthropic '.fake()->unique()->numerify('####'), 'vendor' => 'anthropic', 'driver' => 'anthropic',
        'org_ref' => fake()->unique()->numerify('org-######'), 'data_region' => 'us', 'status' => 'active', ...$with,
    ]);
}

/** @param  array<string, mixed>  $with  columns set after the key was stored */
function aksKey(AiProvider $provider, string $secret, string $purpose = 'any', array $with = []): AiProviderKey
{
    $key = app(AiKeyVault::class)->store($provider, 'Key '.substr($secret, -4), $secret, $purpose);
    if ($with !== []) {
        AiProviderKey::query()->whereKey($key->id)->update($with);
    }
    app(StoredAiKeys::class)->changed();

    return $key;
}

/** Translates one text the way every job calls; the keys the provider was sent. */
function aksCall(): ?string
{
    return (new AnthropicTextTranslator)->translate(['Liên hệ'], 'vi', 'en')[0];
}

/** @return list<string> */
function aksSent(): array
{
    return Http::recorded()->map(fn (array $pair): string => $pair[0]->header('x-api-key')[0] ?? '')->values()->all();
}

/** Everything the SDK's manager still holds, as text. */
function aksKeptBySdk(): string
{
    $manager = app(AiManager::class);
    $kept = [];
    foreach (['instances', 'onDemandProviders'] as $property) {
        $kept[] = print_r(new ReflectionProperty($manager, $property)->getValue($manager), true);
    }

    return implode("\n", $kept);
}

/** Records that $provider cost $micro on $day (UTC, today by default), on a channel of its own. */
function aksSpent(AiProvider $provider, int $micro, ?string $day = null, string $status = 'active'): void
{
    $model = AiModel::query()->create(['model_key' => fake()->unique()->numerify('model-######'), 'display_name' => 'A model', 'lab' => 'anthropic', 'capabilities' => '{text}']);
    $channel = AiModelChannel::query()->create(['model_id' => $model->id, 'provider_id' => $provider->id, 'model_ref' => $model->model_key, 'status' => $status]);
    aksSpentOn($channel->id, $micro, $day);
}

function aksSpentOn(int $channel, int $micro, ?string $day = null, ?int $key = null): void
{
    // two rows, as the ledger splits a day
    foreach ([intdiv($micro, 2), $micro - intdiv($micro, 2)] as $stripe => $part) {
        DB::connection('pgsql_admin')->table('ai_usage_daily')->insert([
            'day' => $day ?? now('UTC')->toDateString(), 'channel_id' => $channel, 'key_id' => $key, 'task' => 'translate', 'stripe' => $stripe, 'calls' => 1, 'cost_micro_usd' => $part,
        ]);
    }
}

/** Another request, or another queued job; the shared state of the last minute stays unless $cold. */
function aksNext(bool $cold = true): void
{
    app()->forgetScopedInstances();
    if ($cold) {
        Cache::forget('ai-provider-states:v1');
    }
}

it('calls with the server configuration while the provider is not entered', function (): void {
    expect(AiGateway::enabled(AiTask::Translate))->toBeTrue()->and(aksCall())->toBe('Contact us')
        ->and(aksSent())->toBe([AKS_SERVER]);

    config(['ai.providers.anthropic.key' => '']);
    expect(AiGateway::enabled(AiTask::Translate))->toBeFalse();
});

it('makes no call to a provider that is paused or retired, whatever the server configuration holds', function (string $status): void {
    $provider = aksProvider(['status' => $status]);
    aksKey($provider, 'test-key-stored-1234');

    expect(AiGateway::enabled(AiTask::Translate))->toBeFalse()->and(aksCall())->toBeNull();
    Http::assertNothingSent();
})->with(['paused', 'retired']);

it('calls with the server configuration while an active provider has no key put in use', function (): void {
    $provider = aksProvider();
    expect(AiGateway::enabled(AiTask::Translate))->toBeTrue()->and(aksCall())->toBe('Contact us');

    // a key that waits for its dialog to be saved changes nothing, and cannot be read
    $waiting = app(AiKeyVault::class)->storePending($provider, 'New', 'test-key-waiting-9999');
    app(StoredAiKeys::class)->changed();
    expect(AiGateway::enabled(AiTask::Translate))->toBeTrue()->and(aksCall())->toBe('Contact us')
        ->and(aksSent())->toBe([AKS_SERVER, AKS_SERVER])
        ->and(fn () => app(AiKeyVault::class)->secret($waiting))->toThrow(AiKeyUnreadable::class);

    app(AiKeyVault::class)->release($waiting);
    app(StoredAiKeys::class)->changed();
    aksCall();
    expect(aksSent()[2])->toBe('test-key-waiting-9999');
});

it('sends a stored key, the oldest made for people\'s requests or for anything, one for batches only when alone', function (): void {
    config(['ai.providers.anthropic.key' => '']);
    $provider = aksProvider();
    aksKey($provider, 'test-key-batch-1111', 'batch');
    expect(AiGateway::enabled(AiTask::Translate))->toBeTrue();
    aksCall();
    $first = aksKey($provider, 'test-key-people-2222', 'interactive');
    aksKey($provider, 'test-key-any-3333');
    aksCall();
    AiProviderKey::query()->whereKey($first->id)->update(['status' => 'off']);
    aksCall();

    expect(aksSent())->toBe(['test-key-batch-1111', 'test-key-people-2222', 'test-key-any-3333']);
});

it('makes no call when none of the stored keys can be used', function (array $why): void {
    aksKey(aksProvider(), 'test-key-stored-1234', 'any', $why);

    expect(AiGateway::enabled(AiTask::Translate))->toBeFalse()->and(aksCall())->toBeNull();
    Http::assertNothingSent();
})->with([
    'turned off' => [['status' => 'off']],
    'withdrawn' => [['revoked_at' => '2030-01-01 00:00:00+00']],
    'expired' => [['expires_at' => '2020-01-01 00:00:00+00']],
]);

it('reports a stored key it cannot read, without it, and never uses the server configuration instead', function (): void {
    aksKey(aksProvider(), 'test-key-stored-1234');
    config(['admin.encryption_key' => 'base64:'.base64_encode(random_bytes(32))]);
    Exceptions::fake();

    expect(fn () => app(AiKeySource::class)->keyFor('anthropic'))->toThrow(AiKeyUnavailable::class)
        ->and(aksCall())->toBeNull();
    Exceptions::assertReported(fn (AiKeyUnreadable $e): bool => ! str_contains($e->getMessage(), 'test-key'));
    Http::assertNothingSent();
});

it('does not count a call that had no key toward the pause of the website', function (): void {
    aksKey(aksProvider(), 'test-key-stored-1234');
    $gateway = app(AiGateway::class);
    $gateway->clearPause(AiTask::Translate, 77);
    $key = config('admin.encryption_key');
    config(['admin.encryption_key' => 'base64:'.base64_encode(random_bytes(32))]);
    Exceptions::fake();
    for ($try = 1; $try <= 5; $try++) {
        expect(aksCall())->toBeNull();
        $gateway->failed(AiTask::Translate, 77);
    }
    expect($gateway->pausedFor(AiTask::Translate, 77))->toBe(0);

    // the same five after calls that were made
    config(['admin.encryption_key' => $key]);
    Http::swap(new Factory);
    Http::fake(['*' => Http::response(['type' => 'error', 'error' => ['type' => 'api_error', 'message' => 'down']], 400)]);
    for ($try = 1; $try <= 5; $try++) {
        expect(aksCall())->toBeNull();
        $gateway->failed(AiTask::Translate, 77);
    }
    $paused = $gateway->pausedFor(AiTask::Translate, 77);
    $gateway->clearPause(AiTask::Translate, 77);
    expect($paused)->toBeGreaterThan(0);

    // a call was made and paid for, then the key went: that failure counts
    AiProviderKey::query()->update(['status' => 'off']);
    expect(aksCall())->toBeNull();
    $gateway->failed(AiTask::Translate, 77);
    $counted = RateLimiter::attempts('ai-translate-fail:77');
    $gateway->clearPause(AiTask::Translate, 77);
    expect($counted)->toBe(1);
});

it('takes the keys of several entered organisations of one provider together', function (): void {
    $paused = aksProvider(['status' => 'paused']);
    $second = aksProvider();
    app(StoredAiKeys::class)->changed();
    // one of them is paused: the server configuration no longer speaks for the provider
    expect(AiGateway::enabled(AiTask::Translate))->toBeFalse()->and(aksCall())->toBeNull();

    aksKey($paused, 'test-key-paused-1111');
    aksKey($second, 'test-key-second-2222');
    expect(AiGateway::enabled(AiTask::Translate))->toBeTrue()->and(aksCall())->toBe('Contact us')
        ->and(aksSent())->toBe(['test-key-second-2222']);
});

it('uses the key of one running organisation while another that runs has none', function (): void {
    aksProvider();
    aksKey(aksProvider(), 'test-key-second-2222');

    expect(AiGateway::enabled(AiTask::Translate))->toBeTrue()->and(aksCall())->toBe('Contact us')
        ->and(aksSent())->toBe(['test-key-second-2222']);
});

it('makes no call with a stored key to a provider it cannot send one to', function (): void {
    aksKey(aksProvider(['vendor' => 'mistral', 'driver' => 'mistral']), 'test-key-stored-1234');
    $keys = app(AiKeySource::class);

    expect($keys->mayCall('mistral'))->toBeFalse()
        ->and(fn () => $keys->keyFor('mistral'))->toThrow(AiKeyUnavailable::class);
});

it('answers from the tables while the cache is down', function (): void {
    aksKey(aksProvider(['status' => 'paused']), 'test-key-stored-1234');
    app()->forgetScopedInstances();
    Exceptions::fake();
    Cache::shouldReceive('get')->andThrow(new RuntimeException('cache down'));
    Cache::shouldReceive('put')->andThrow(new RuntimeException('cache down'));

    expect(app(AiKeySource::class)->mayCall('anthropic'))->toBeFalse();
    Exceptions::assertReported(RuntimeException::class);
});

it('logs no part of a key that an error answer repeats and the client cuts', function (int $before): void {
    aksKey(aksProvider(), 'test-key-cut-in-two-by-the-client-1234');
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged): void {
        $logged[] = $e->message.json_encode($e->context);
    });
    Http::swap(new Factory);
    Http::fake(['*' => Http::response(str_repeat('x', $before).'test-key-cut-in-two-by-the-client-1234', 401)]);
    expect(aksCall())->toBeNull()
        ->and(implode("\n", $logged))->toContain('AI translation failed')->toContain('code 401')->not->toContain('test-key');
})->with([100, 105, 110]);

it('sends a stored key to the provider\'s own address, not to the server configuration\'s', function (): void {
    config(['ai.providers.anthropic.url' => 'https://relay.example.test/v1']);
    aksKey(aksProvider(), 'test-key-stored-1234');
    aksCall();

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.anthropic.com/v1/messages');
});

it('uses a new key from the next call of the same process and keeps none after a call, a failed one included', function (): void {
    $provider = aksProvider();
    $old = aksKey($provider, 'test-key-old-1111');
    $held = [];
    Event::listen(PromptingAgent::class, function (PromptingAgent $event) use (&$held): void {
        $held[] = WeakReference::create($event->prompt->provider);
    });
    aksCall();
    app(AiKeyVault::class)->replace($old, 'test-key-new-2222');
    aksCall();
    expect(aksSent())->toBe(['test-key-old-1111', 'test-key-new-2222'])
        ->and(aksKeptBySdk())->not->toContain('test-key');

    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged): void {
        $logged[] = $e->message.json_encode($e->context);
    });
    Http::swap(new Factory);
    Http::fake(['*' => Http::response(['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'bad key test-key-new-2222']], 401)]);
    expect(aksCall())->toBeNull();
    gc_collect_cycles();

    expect(aksKeptBySdk())->not->toContain('test-key')
        ->and(implode("\n", $logged))->toContain('AI translation failed')->not->toContain('test-key')
        ->and(count($held))->toBeGreaterThan(2)
        ->and(array_filter($held, fn (WeakReference $at): bool => $at->get() !== null))->toBe([])
        ->and(config('ai.providers.anthropic.key'))->toBe(AKS_SERVER);
});

it('passes on no request that holds the key when the provider cannot be reached', function (): void {
    aksKey(aksProvider(), 'test-key-unreached-1234');
    Http::swap(new Factory);
    $sent = [];
    Http::fake(function (Request $request) use (&$sent): mixed {
        $sent[] = $request->header('x-api-key')[0] ?? '';

        return Http::failedConnection()($request);
    });
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged): void {
        $logged[] = $e->message.json_encode($e->context);
    });

    $thrown = null;
    try {
        AiProviderCall::send(new TextTranslationAgent('vi', 'en'), 'Liên hệ', 'translate', 'claude-haiku-4-5', 5);
    } catch (Throwable $e) {
        $thrown = $e;
    }

    $held = [];
    for ($at = $thrown; $at !== null; $at = $at->getPrevious()) {
        if ($at instanceof ConnectException) {
            $held[] = $at->getRequest()->getHeaderLine('x-api-key');
        }
    }
    expect($sent)->toContain('test-key-unreached-1234')
        ->and($held)->toBe([])
        ->and($thrown)->toBeInstanceOf(RuntimeException::class)
        ->and($thrown?->getPrevious())->toBeNull()
        ->and($thrown?->getMessage())->toContain('ProviderConnectionException')->not->toContain('test-key')
        ->and(implode("\n", $logged))->toContain('AI provider call failed')->toContain('ProviderConnectionException')->not->toContain('test-key');
});

it('keeps the prompt cache on with a stored key', function (): void {
    aksKey(aksProvider(), 'test-key-stored-1234');
    $file = sys_get_temp_dir().'/aks-'.bin2hex(random_bytes(6)).'.md';
    file_put_contents($file, "Write short sentences.\nKeep names as they are.");
    $this->artisan('ai:writing-guide', ['file' => $file])->assertSuccessful();
    unlink($file);
    aksCall();

    Http::assertSent(fn (Request $request): bool => $request->header('x-api-key') === ['test-key-stored-1234']
        && ($request->data()['system'][0]['cache_control'] ?? null) === ['type' => 'ephemeral']);
});

it('answers whether AI is on from one cached state that holds no key, dropped only after the commit', function (): void {
    $provider = aksProvider();
    aksKey($provider, 'test-key-stored-1234');
    app()->forgetScopedInstances();
    $reads = 0;
    DB::listen(function ($query) use (&$reads): void {
        $reads += str_contains($query->sql, 'ai_provider') ? 1 : 0;
    });
    $on = fn (): bool => AiGateway::enabled(AiTask::Translate);
    expect($on())->toBeTrue()->and($on())->toBeTrue()->and($reads)->toBe(1);
    app()->forgetScopedInstances();
    expect($on())->toBeTrue()->and($reads)->toBe(1)
        ->and(json_encode(Cache::get('ai-provider-states:v1')))->toBe('{"anthropic":"stored"}');

    // a change that is rolled back leaves the shared answer as it was, also when it was asked in between
    DB::beginTransaction();
    AiProvider::query()->whereKey($provider->id)->update(['status' => 'paused']);
    app(StoredAiKeys::class)->changed();
    $inside = $on();
    DB::rollBack(); // before anything is expected: a failure must not leave the row locked for the clean-up
    expect($inside)->toBeFalse();
    app()->forgetScopedInstances();
    expect($on())->toBeTrue();

    DB::transaction(function () use ($provider): void {
        AiProvider::query()->whereKey($provider->id)->update(['status' => 'paused']);
        app(StoredAiKeys::class)->changed();
        // others go on reading what is committed
        expect(Cache::get('ai-provider-states:v1'))->toBe(['anthropic' => 'stored']);
    });
    app()->forgetScopedInstances();
    expect($on())->toBeFalse();
});

it('gives way to the same key added again, and refuses one already in use', function (): void {
    $provider = aksProvider();
    $vault = app(AiKeyVault::class);
    $left = $vault->storePending($provider, 'Left behind', 'test-key-twice-5555');
    $again = $vault->storePending($provider, 'Again', 'test-key-twice-5555');
    expect(AiProviderKey::query()->pluck('ulid')->all())->toBe([$again->ulid])->not->toContain($left->ulid);

    // the dialog whose key gave way learns that nothing was put in use
    expect($vault->release($left))->toBeFalse()->and($vault->release($again))->toBeTrue();
    expect(fn () => $vault->storePending($provider, 'Third', 'test-key-twice-5555'))->toThrow(AiKeyUnreadable::class)
        ->and(AiProviderKey::query()->sole()->status)->toBe('active');
});

it('never puts back a key that was withdrawn later in its life', function (): void {
    $key = aksKey(aksProvider(), 'test-key-stored-1234', 'any', ['status' => 'off', 'revoked_at' => '2030-01-01 00:00:00+00']);

    expect(app(AiKeyVault::class)->release($key))->toBeFalse()
        ->and($key->refresh()->only(['status']))->toBe(['status' => 'off'])
        ->and($key->revoked_at)->not->toBeNull()
        ->and(fn () => app(AiKeyVault::class)->secret($key))->toThrow(AiKeyUnreadable::class);
});

it('stops calling a provider once its cost of the day has reached its ceiling', function (int $spent, int $ceiling, bool $calls): void {
    $provider = aksProvider(['daily_budget_micro_usd' => $ceiling]);
    aksKey($provider, 'test-key-stored-1234');
    aksSpent($provider, $spent);
    aksSpent($provider, 90_000_000, now('UTC')->subDay()->toDateString());
    aksNext();

    expect(AiGateway::enabled(AiTask::Translate))->toBe($calls)->and(aksCall())->toBe($calls ? 'Contact us' : null)
        ->and(aksSent())->toBe($calls ? ['test-key-stored-1234'] : [])
        ->and(app(AiKeySource::class)->refused('anthropic'))->toBe(! $calls);
})->with([
    'below' => [999_999, 1_000_000, true], 'at it' => [1_000_000, 1_000_000, false], 'above' => [1_000_001, 1_000_000, false],
    'a ceiling of nothing' => [0, 0, false], 'nothing spent' => [0, 1, true],
]);

it('says that the ceiling was reached and by which driver, without an amount or a key', function (): void {
    $provider = aksProvider(['daily_budget_micro_usd' => 7_654_321]);
    aksKey($provider, 'test-key-stored-1234');
    aksSpent($provider, 8_765_432);

    expect(fn () => app(AiKeySource::class)->keyFor('anthropic'))->toThrow(function (AiKeyUnavailable $e): void {
        expect($e->getMessage())->toContain('anthropic')->toContain('ceiling')->not->toMatch('/\d/')->not->toContain('test-key')->not->toContain('paused');
    });
});

it('stops the server configuration\'s key at the ceiling too', function (): void {
    $provider = aksProvider(['daily_budget_micro_usd' => 1_000]);
    expect(aksCall())->toBe('Contact us');
    aksSpent($provider, 1_000);
    aksNext();

    expect(AiGateway::enabled(AiTask::Translate))->toBeFalse()->and(aksCall())->toBeNull()->and(aksSent())->toBe([AKS_SERVER]);
});

it('reads no cost while no ceiling is entered, and asks as many queries as ever', function (): void {
    $provider = aksProvider();
    aksKey($provider, 'test-key-stored-1234');
    aksSpent($provider, 90_000_000);
    aksNext();
    $asked = [];
    DB::listen(function ($query) use (&$asked): void {
        $asked[] = $query->sql;
    });

    expect(AiGateway::enabled(AiTask::Translate))->toBeTrue()->and($asked)->toHaveCount(1);
    $asked = [];
    expect(app(AiKeySource::class)->keyFor('anthropic'))->not->toBeNull()
        ->and($asked)->toHaveCount(4)->and(implode("\n", $asked))->not->toContain('ai_usage_daily');
});

it('counts what a retired channel cost, not the shared connection\'s nor another provider\'s', function (): void {
    $provider = aksProvider(['daily_budget_micro_usd' => 1_000]);
    aksKey($provider, 'test-key-stored-1234');
    aksSpentOn(0, 50_000);
    aksSpent(aksProvider(['vendor' => 'openai', 'driver' => 'openai']), 50_000);
    aksSpent($provider, 600);
    aksNext();
    expect(AiGateway::enabled(AiTask::Translate))->toBeTrue()->and(aksCall())->toBe('Contact us');

    aksSpent($provider, 400, status: 'retired');
    aksNext();
    expect(AiGateway::enabled(AiTask::Translate))->toBeFalse()->and(aksCall())->toBeNull();
});

it('counts what a stored key paid on the shared connection, once, and for its own provider only', function (): void {
    $provider = aksProvider(['daily_budget_micro_usd' => 1_000]);
    $key = aksKey($provider, 'test-key-stored-1234');
    $other = aksKey(aksProvider(['vendor' => 'openai', 'driver' => 'openai']), 'test-key-openai-1234');
    aksSpentOn(0, 50_000, key: $other->id);
    aksSpentOn(0, 999, key: $key->id);
    aksNext();
    expect(AiGateway::enabled(AiTask::Translate))->toBeTrue();

    // a channel says whose the cost is, whatever the key
    $model = AiModel::query()->create(['model_key' => 'model-of-another', 'display_name' => 'A model', 'lab' => 'openai', 'capabilities' => '{text}']);
    aksSpentOn(AiModelChannel::query()->create(['model_id' => $model->id, 'provider_id' => $other->provider_id, 'model_ref' => 'x', 'status' => 'active'])->id, 700, key: $key->id);
    aksNext();
    expect(AiGateway::enabled(AiTask::Translate))->toBeTrue();

    aksSpent($provider, 1);
    aksNext();
    expect(AiGateway::enabled(AiTask::Translate))->toBeFalse()->and(aksCall())->toBeNull();
});

it('tells the operator once that a provider is stopped, also when no cost brought it there', function (bool $page): void {
    Event::fake([AiDailyCeilingReached::class]);
    $provider = aksProvider(['daily_budget_micro_usd' => null]);
    aksKey($provider, 'test-key-stored-1234');
    aksSpent($provider, 12_000);
    aksNext();
    $find = static function () use ($page): void {
        aksNext();
        $page ? AiGateway::enabled(AiTask::Translate) : aksCall();
    };
    $find();
    Event::assertNotDispatched(AiDailyCeilingReached::class);

    AiProvider::query()->whereKey($provider->id)->update(['daily_budget_micro_usd' => 10_000]);
    DB::beginTransaction();
    $find();
    DB::rollBack();
    Event::assertNotDispatched(AiDailyCeilingReached::class);
    $find();
    $find();
    Event::assertDispatchedTimes(AiDailyCeilingReached::class, 1);
    Event::assertDispatched(fn (AiDailyCeilingReached $e): bool => [$e->threshold, $e->provider, $e->spentMicroUsd, $e->ceilingMicroUsd] === ['reached', $provider->name, 12_000, 10_000]);

    // turned off by a person: nothing to tell them
    AiProvider::query()->whereKey($provider->id)->update(['daily_budget_micro_usd' => 0]);
    $find();
    Event::assertDispatchedTimes(AiDailyCeilingReached::class, 1);
})->with(['found by a page' => true, 'found by a call' => false]);

it('tells a stop under the day it was found, also when the commit comes after midnight UTC', function (): void {
    Event::fake([AiDailyCeilingReached::class]);
    $this->travelTo('2027-03-10 23:59:59');
    $provider = aksProvider(['daily_budget_micro_usd' => 1_000]);
    aksKey($provider, 'test-key-stored-1234');
    aksSpent($provider, 1_000);
    aksNext();
    DB::transaction(function (): void {
        expect(aksCall())->toBeNull();
        $this->travelTo('2027-03-11 00:00:01');
    });
    // the next day's own notice still goes out
    aksSpent($provider, 2_000);
    aksNext();
    expect(aksCall())->toBeNull();

    expect(Event::dispatched(AiDailyCeilingReached::class)->map(fn (array $args): array => [$args[0]->day, $args[0]->spentMicroUsd])->all())
        ->toBe([['2027-03-10', 1_000], ['2027-03-11', 2_000]]);
});

it('tells a stop under the day whose cost was read, also when midnight UTC passes during the read', function (): void {
    Event::fake([AiDailyCeilingReached::class]);
    $this->travelTo('2027-03-10 23:59:59');
    $provider = aksProvider(['daily_budget_micro_usd' => 1_000]);
    aksKey($provider, 'test-key-stored-1234');
    aksSpent($provider, 1_000);
    aksNext();
    DB::listen(function (QueryExecuted $query): void {
        if (str_contains($query->sql, 'ai_usage_daily') && now('UTC')->toDateString() === '2027-03-10') {
            $this->travelTo('2027-03-11 00:00:01');
        }
    });
    expect(AiGateway::enabled(AiTask::Translate))->toBeFalse()->and(now('UTC')->toDateString())->toBe('2027-03-11');

    expect(Event::dispatched(AiDailyCeilingReached::class)->map(fn (array $args): string => $args[0]->day)->all())->toBe(['2027-03-10']);
});

it('tells a stop at the next call when the notice could not be handed over, and then no more', function (): void {
    Exceptions::fake();
    $handed = 0;
    Event::listen(AiDailyCeilingReached::class, function () use (&$handed): void {
        if (++$handed === 1) {
            throw new RuntimeException('queue down');
        }
    });
    $provider = aksProvider(['daily_budget_micro_usd' => 1_000]);
    aksKey($provider, 'test-key-stored-1234');
    aksSpent($provider, 1_000);
    foreach ([1, 2, 2] as $sent) {
        aksNext();
        expect(AiGateway::enabled(AiTask::Translate))->toBeFalse()->and($handed)->toBe($sent);
    }
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'queue down');
});

it('uses the key of another organisation of the provider when one is at its ceiling, never the server\'s', function (): void {
    $full = aksProvider(['daily_budget_micro_usd' => 1_000]);
    $other = aksProvider(['daily_budget_micro_usd' => 9_000]);
    aksSpent($full, 1_000);
    aksNext();
    // neither has a key: the server configuration's speaks for all of them or for none
    expect(AiGateway::enabled(AiTask::Translate))->toBeFalse()->and(aksCall())->toBeNull();

    aksKey($full, 'test-key-full-1111');
    aksNext();
    expect(AiGateway::enabled(AiTask::Translate))->toBeFalse()->and(aksCall())->toBeNull();

    $key = aksKey($other, 'test-key-other-2222');
    aksNext();
    // the second call of a part does not go to the one that was left out for the first
    expect(AiGateway::enabled(AiTask::Translate))->toBeTrue()->and(aksCall())->toBe('Contact us')->and(aksCall())->toBe('Contact us')
        ->and(aksSent())->toBe(['test-key-other-2222', 'test-key-other-2222']);

    AiProviderKey::query()->whereKey($key->id)->update(['status' => 'off']);
    aksNext();
    expect(AiGateway::enabled(AiTask::Translate))->toBeFalse()->and(aksCall())->toBeNull();
});

it('calls again from the next UTC day, at most the life of the shared state later', function (): void {
    $this->travelTo('2027-03-10 23:59:30');
    $provider = aksProvider(['daily_budget_micro_usd' => 1_000]);
    aksKey($provider, 'test-key-stored-1234');
    aksSpent($provider, 1_000);
    aksNext();
    expect(AiGateway::enabled(AiTask::Translate))->toBeFalse();

    $this->travelTo('2027-03-10 23:59:59');
    aksNext(cold: false);
    expect(aksCall())->toBeNull();

    $this->travelTo('2027-03-11 00:00:00');
    aksNext(cold: false);
    expect(aksCall())->toBe('Contact us');

    $this->travelTo('2027-03-11 00:00:31');
    aksNext(cold: false);
    expect(AiGateway::enabled(AiTask::Translate))->toBeTrue();
});

it('lets a part that has begun go on past the ceiling, but not past a pause, and no new one', function (): void {
    $provider = aksProvider(['daily_budget_micro_usd' => 1_000]);
    aksKey($provider, 'test-key-stored-1234');
    aksNext();
    expect(aksCall())->toBe('Contact us');
    aksSpent($provider, 5_000);
    expect(aksCall())->toBe('Contact us');

    AiProvider::query()->whereKey($provider->id)->update(['status' => 'paused']);
    expect(aksCall())->toBeNull();
    AiProvider::query()->whereKey($provider->id)->update(['status' => 'active']);

    aksNext();
    expect(aksCall())->toBeNull()->and(aksSent())->toHaveCount(2);
});

it('lets the call through when the cost cannot be read, reports it once, and leaves an open transaction usable', function (bool $open): void {
    $provider = aksProvider(['daily_budget_micro_usd' => 1_000]);
    aksKey($provider, 'test-key-stored-1234');
    aksSpent($provider, 5_000);
    aksNext();
    DB::connection()->beforeExecuting(static function (string $query, array $bindings, Connection $connection): void {
        if (str_contains($query, 'ai_usage_daily')) {
            $connection->statement('set local search_path to pg_catalog');
        }
    });
    Exceptions::fake();
    $do = fn (): array => [AiGateway::enabled(AiTask::Translate), aksCall(), aksCall(), (int) DB::scalar('select 7')];

    expect($open ? DB::transaction($do) : $do())->toBe([true, 'Contact us', 'Contact us', 7]);
    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (QueryException $e): bool => ! str_contains($e->getMessage(), 'test-key'));
})->with(['in a transaction' => true, 'in none' => false]);
