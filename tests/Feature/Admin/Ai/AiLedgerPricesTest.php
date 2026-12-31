<?php

declare(strict_types=1);

use App\Modules\Admin\Models\Ai\AiModel;
use App\Modules\Admin\Models\Ai\AiModelChannel;
use App\Modules\Admin\Models\Ai\AiModelPrice;
use App\Modules\Admin\Models\Ai\AiProvider;
use App\Modules\Admin\Models\Ai\AiProviderKey;
use App\Modules\Admin\Support\Ai\AiKeyVault;
use App\Modules\Admin\Support\Ai\Console\AiConsoleData;
use App\Modules\Admin\Support\Ai\StoredAiKeys;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiProviderCall;
use App\Modules\Shared\Ai\AiReserve;
use App\Modules\Shared\Ai\AiSlot;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Ai\Editing\CheckRequest;
use App\Modules\Shared\Ai\Editing\EditInstruction;
use App\Modules\Shared\Ai\Editing\EditRequest;
use App\Modules\Shared\Ai\Editing\Passage;
use App\Modules\Shared\Ai\SeoSource;
use App\Modules\Shared\Ai\TextTranslationAgent;
use App\Modules\Shared\Ai\Writing\PostAudience;
use App\Modules\Shared\Ai\Writing\PostBrief;
use App\Modules\Shared\Ai\Writing\PostKind;
use App\Modules\Shared\Ai\Writing\PostLength;
use App\Modules\Shared\Ai\Writing\PostTone;
use App\Modules\Shared\Contracts\ModelPrices;
use App\Modules\Shared\Events\AiDailyCeilingReached;
use App\Modules\Tenancy\Context\Tenancy;
use Carbon\CarbonImmutable;
use Database\Seeders\AiCatalogSeeder;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\StructuredTextResponse;

/*
 * What the AI ledger writes a call down as costing: the price table's row in force when the call was made, for the
 * provider and model called; the server configuration (bs-ai.prices) wherever the table does not say for certain.
 * And whose it was: the catalog's channel and the stored key, each only when known for certain.
 * The provider is never called here: every request is faked.
 */

const ALP_MODEL = 'claude-haiku-4-5';

beforeEach(function (): void {
    alpWipe();
    Cache::flush();
    config(['bs-ai.translate.provider' => 'anthropic', 'bs-ai.translate.model' => ALP_MODEL, 'bs-ai.translate.platform' => 3]);
});

afterEach(function (): void {
    alpWipe();
});

function alpWipe(): void
{
    DB::connection('pgsql_admin')->statement('truncate ai_providers, ai_models restart identity cascade');
}

function alpProvider(string $driver = 'anthropic', string $status = 'active'): AiProvider
{
    return AiProvider::query()->create([
        'name' => 'Provider '.Str::random(10), 'vendor' => $driver === 'bedrock' ? 'aws' : 'anthropic', 'driver' => $driver,
        'org_ref' => 'org-'.Str::random(10), 'data_region' => 'us', 'status' => $status,
    ]);
}

function alpChannel(?AiProvider $provider = null, string $model = ALP_MODEL, string $status = 'active'): AiModelChannel
{
    $row = AiModel::query()->where('model_key', $model)->first()
        ?? AiModel::query()->create(['model_key' => $model, 'display_name' => 'A model', 'lab' => 'anthropic', 'capabilities' => '{text}']);

    return AiModelChannel::query()->create([
        'model_id' => $row->id, 'provider_id' => ($provider ?? alpProvider())->id, 'model_ref' => 'ref-'.Str::random(10), 'status' => $status,
    ]);
}

function alpPrice(AiModelChannel $channel, int $input, int $output, CarbonImmutable|string $from = '2026-01-01 00:00:00+00', int $write = 0, int $read = 0): void
{
    AiModelPrice::query()->create([
        'channel_id' => $channel->id, 'input_micro_usd_per_mtok' => $input, 'output_micro_usd_per_mtok' => $output,
        'cache_write_micro_usd_per_mtok' => $write, 'cache_read_micro_usd_per_mtok' => $read,
        'effective_from' => is_string($from) ? $from : $from->format('Y-m-d H:i:s.uP'),
    ]);
}

/** The cost of a million input tokens: the input price itself. */
function alpInput(?CarbonImmutable $at = null): int
{
    return AiGateway::costMicroUsd(AiTask::Translate, 1_000_000, 0, at: $at);
}

/** The cost by the configuration's prices alone, written out on its own. */
function alpConfigured(string $model, int $input, int $output, int $read, int $write): int
{
    $price = config('bs-ai.prices.'.$model);

    return (int) ceil((($input - $read - $write) * $price['input'] + $write * $price['cache_write'] + $read * $price['cache_read'] + $output * $price['output']) / 1_000_000);
}

/** Every read of the price table made in $do. */
function alpReads(Closure $do): int
{
    $reads = 0;
    DB::listen(static function ($query) use (&$reads): void {
        $reads += str_contains($query->sql, 'ai_model_prices') ? 1 : 0;
    });
    $do();

    return $reads;
}

/** Makes PostgreSQL itself refuse each read of the price table: its name is out of reach for that one savepoint. */
function alpBreakPriceReads(): void
{
    DB::connection()->beforeExecuting(static function (string $query, array $bindings, Connection $connection): void {
        if (str_contains($query, 'ai_model_prices')) {
            $connection->statement('set local search_path to pg_catalog');
        }
    });
}

/** A part of website 1 that has begun, its words held. */
function alpBegun(): AiSlot
{
    $slot = app(AiGateway::class)->acquire(AiTask::Translate, 1) ?? throw new RuntimeException('No slot is free.');
    app(Tenancy::class)->enter(1, fn () => expect(app(AiGateway::class)->reserve($slot, 10, 1_000))->toBe(AiReserve::Held));
    $slot->begin();

    return $slot;
}

/** Settles $slot after one provider call of 1,000 tokens in and 100 out: the words its customer has used. */
function alpSettle(AiSlot $slot): ?int
{
    $slot->usage->add(1_000, 100);
    $used = app(Tenancy::class)->enter(1, fn (): ?int => app(AiGateway::class)->settle($slot, 'ok', 10));
    $slot->release();

    return $used;
}

/** @return list<int> what each recorded attempt cost, oldest first */
function alpCosts(): array
{
    return DB::connection('pgsql_admin')->table('ai_usage_events')->orderBy('id')->pluck('cost_micro_usd')->map(fn (mixed $cost): int => (int) $cost)->all();
}

/** Stores a key of $provider and puts it in use. */
function alpKey(AiProvider $provider): AiProviderKey
{
    $key = app(AiKeyVault::class)->store($provider, 'A key', 'test-key-'.Str::random(20));
    app(StoredAiKeys::class)->changed();

    return $key;
}

function alpKeyOff(AiProviderKey $key): void
{
    AiProviderKey::query()->whereKey($key->id)->update(['status' => 'off']);
    app(StoredAiKeys::class)->changed();
}

/** Rows no call uses, so that a channel, its provider and a key never have the same number by chance. */
function alpOthers(): void
{
    alpChannel(alpProvider('openai'), 'other-1');
    alpChannel(alpProvider('openai'), 'other-2');
}

/**
 * The provider answers each translation call with 1,000 tokens in and 100 out.
 *
 * @param  (Closure(int): string)|null  $text  the number of the call → the translation of its one text
 */
function alpAnswers(?Closure $text = null): void
{
    config(['ai.providers.anthropic.key' => 'test-placeholder-not-a-key']);
    $calls = 0;
    Http::fake(function () use (&$calls, $text): mixed {
        $calls++;

        return Http::response([
            'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => ALP_MODEL, 'stop_reason' => 'end_turn',
            'content' => [['type' => 'text', 'text' => json_encode(['translations' => [$text === null ? 'Contact us' : $text($calls)]])]],
            'usage' => ['input_tokens' => 1_000, 'output_tokens' => 100],
        ]);
    });
}

/** The provider refuses every call. */
function alpRefuses(): void
{
    config(['ai.providers.anthropic.key' => 'test-placeholder-not-a-key']);
    Http::fake(['*' => Http::response(['type' => 'error', 'error' => ['type' => 'api_error', 'message' => 'down']], 400)]);
}

/** Sends one text to the provider in the part of $slot. */
function alpAsk(AiSlot $slot, string $text = 'Liên hệ'): void
{
    app(AiGateway::class)->translate([$text], 'vi', 'en', null, $slot);
}

/** Settles $slot as it is: the words its customer has used. */
function alpEnd(AiSlot $slot, string $status = 'ok', int $units = 10): ?int
{
    $used = app(Tenancy::class)->enter(1, fn (): ?int => app(AiGateway::class)->settle($slot, $status, $units, $status === 'ok' ? null : 'no_answer'));
    $slot->release();

    return $used;
}

/** @return array{0: int, 1: int|null} the channel and the key of the one attempt recorded, the same in the log and in the day's sum */
function alpWhose(): array
{
    $admin = DB::connection('pgsql_admin');
    $event = (array) $admin->table('ai_usage_events')->sole(['channel_id', 'key_id']);
    expect((array) $admin->table('ai_usage_daily')->sole(['channel_id', 'key_id']))->toBe($event);

    return array_values($event);
}

/** @return array{status: string, units_charged: int, cost_micro_usd: int, input_tokens: int, output_tokens: int} what the one attempt recorded says beside whose it was */
function alpCharged(): array
{
    return (array) DB::connection('pgsql_admin')->table('ai_usage_events')->sole(['status', 'units_charged', 'cost_micro_usd', 'input_tokens', 'output_tokens']);
}

it('costs the same tokens the same as before for every model in both the seeded catalog and the configuration', function (int $input, int $output, int $read, int $write): void {
    $this->seed(AiCatalogSeeder::class);
    $both = 0;
    foreach (array_keys(config('bs-ai.prices')) as $model) {
        config(['bs-ai.translate.model' => $model]);
        $both += app(ModelPrices::class)->inForce('anthropic', $model, now()) === null ? 0 : 1;
        expect(AiGateway::costMicroUsd(AiTask::Translate, $input, $output, $read, $write))->toBe(alpConfigured($model, $input, $output, $read, $write), $model);
    }

    expect($both)->toBe(3);
})->with([
    'no cache' => [12_345, 678, 0, 0],
    'cache written' => [12_345, 678, 0, 7_001],
    'cache read' => [12_345, 678, 7_001, 0],
    'both' => [12_345, 678, 3_333, 4_444],
]);

it('uses the row in force at the call: tomorrow\'s price counts from tomorrow on, to the second', function (): void {
    $this->freezeSecond();
    $tomorrow = CarbonImmutable::now()->addDay();
    $channel = alpChannel();
    alpPrice($channel, 3_000_000, 9_000_000);
    alpPrice($channel, 7_000_000, 9_000_000, $tomorrow);

    expect(alpInput())->toBe(3_000_000)
        ->and(alpInput($tomorrow->subSecond()))->toBe(3_000_000)
        ->and(alpInput($tomorrow))->toBe(7_000_000)
        // the same moments on another clock
        ->and(alpInput($tomorrow->subSecond()->setTimezone('Asia/Ho_Chi_Minh')))->toBe(3_000_000)
        ->and(alpInput($tomorrow->setTimezone('Asia/Ho_Chi_Minh')))->toBe(7_000_000);

    $this->travelTo($tomorrow);
    expect(alpInput())->toBe(7_000_000);
});

it('uses the configuration for a call made before the first price', function (): void {
    alpPrice(alpChannel(), 3_000_000, 9_000_000, CarbonImmutable::now()->addDay());

    expect(alpInput())->toBe(1_000_000);
});

it('prices a call at the moment it began, and never touches what is recorded', function (): void {
    seedTenancy();
    resetAiLedger();
    $channel = alpChannel();
    alpPrice($channel, 2_000_000, 10_000_000);
    $running = alpBegun();
    alpPrice($channel, 4_000_000, 20_000_000, CarbonImmutable::now()->addSeconds(30));
    $this->travel(1)->minutes();
    app()->forgetScopedInstances(); // a new request

    // begun before the change and settled after it, then one begun after it
    alpSettle($running);
    expect(alpCosts())->toBe([3_000]);
    app()->forgetScopedInstances();
    alpSettle(alpBegun());
    expect(alpCosts())->toBe([3_000, 6_000]);
});

it('uses the configuration while the table does not price the model', function (Closure $catalog): void {
    Exceptions::fake();
    $catalog();

    expect(alpInput())->toBe(1_000_000);
    Exceptions::assertNothingReported();
})->with([
    'an empty table' => [fn () => null],
    'another model' => [fn () => alpPrice(alpChannel(model: 'claude-other'), 3_000_000, 9_000_000)],
    'no channel through the provider called' => [fn () => alpPrice(alpChannel(alpProvider('bedrock')), 3_000_000, 9_000_000)],
    'a channel with no price' => [fn () => alpChannel()],
    'a retired channel' => [fn () => alpPrice(alpChannel(status: 'retired'), 3_000_000, 9_000_000)],
    'a retired provider' => [fn () => alpPrice(alpChannel(alpProvider(status: 'retired')), 3_000_000, 9_000_000)],
    'a price from a later day only' => [fn () => alpPrice(alpChannel(), 3_000_000, 9_000_000, '2099-01-01 00:00:00+00')],
]);

it('reports once a request that a price entered in the table does not count, and uses the configuration', function (Closure $catalog): void {
    Exceptions::fake();
    $catalog();

    expect(alpInput())->toBe(1_000_000)->and(alpInput())->toBe(1_000_000);
    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (RuntimeException $e): bool => str_contains($e->getMessage(), ALP_MODEL.' through anthropic'));
})->with([
    'no output price' => [fn () => alpPrice(alpChannel(), 3_000_000, 0)],
    'no input price' => [fn () => alpPrice(alpChannel(), 0, 9_000_000)],
    'an input price nobody asks' => [fn () => alpPrice(alpChannel(), 10_000_000_000_000, 9_000_000)],
    'a prompt cache price nobody asks' => [fn () => alpPrice(alpChannel(), 3_000_000, 9_000_000, read: 1_000_000_001)],
    'two channels that differ' => [function (): void {
        alpPrice(alpChannel(), 3_000_000, 9_000_000);
        alpPrice(alpChannel(alpProvider()), 3_000_000, 9_000_001);
    }],
    'the second channel without a price' => [function (): void {
        alpPrice(alpChannel(), 3_000_000, 9_000_000);
        alpChannel(alpProvider());
    }],
    'the first channel without a price' => [function (): void {
        alpChannel();
        alpPrice(alpChannel(alpProvider()), 3_000_000, 9_000_000);
    }],
]);

it('takes the highest price it accepts for the largest call the ledger can hold', function (): void {
    alpPrice(alpChannel(), 1_000_000_000, 1_000_000_000);

    expect(AiGateway::costMicroUsd(AiTask::Translate, 2_147_483_647, 2_147_483_647, 0, 2_147_483_647))->toBe(4_831_838_205_750);
});

it('uses the configuration, and does not throw, for a row whose date cannot be read', function (): void {
    DB::table('ai_model_prices')->insert([
        'channel_id' => alpChannel()->id, 'input_micro_usd_per_mtok' => 3_000_000, 'output_micro_usd_per_mtok' => 9_000_000,
        'effective_from' => '-infinity',
    ]);
    Exceptions::fake();

    expect(alpInput())->toBe(1_000_000);
    Exceptions::assertReportedCount(1);
});

it('records 0 and reports it when neither the table nor the configuration prices the model', function (): void {
    Exceptions::fake();
    config(['bs-ai.translate.model' => 'claude-other']);

    expect(alpInput())->toBe(0);
    Exceptions::assertReportedCount(1);
});

it('prices a model only the table knows', function (): void {
    config(['bs-ai.translate.model' => 'claude-other']);
    alpPrice(alpChannel(model: 'claude-other'), 3_000_000, 9_000_000);

    // no configured price to take the prompt cache's from: a write at 1.25× the input, a read at the input
    expect(AiGateway::costMicroUsd(AiTask::Translate, 1_000_000, 1_000_000))->toBe(12_000_000)
        ->and(AiGateway::costMicroUsd(AiTask::Translate, 2_000_000, 0, 1_000_000, 1_000_000))->toBe(3_000_000 + 3_750_000);
});

it('uses several channels of one model and provider only when they all say the same price', function (): void {
    $first = alpChannel();
    alpPrice($first, 3_000_000, 9_000_000);
    $second = alpChannel(alpProvider());
    expect(alpInput())->toBe(1_000_000); // the second has no price

    alpPrice($second, 3_000_000, 9_000_000, '2026-02-01 00:00:00+00');
    app()->forgetScopedInstances();
    expect(alpInput())->toBe(3_000_000);

    alpPrice($second, 3_000_000, 9_000_001, '2026-03-01 00:00:00+00');
    app()->forgetScopedInstances();
    expect(alpInput())->toBe(1_000_000);
});

it('takes each prompt cache price from the table, else from the configuration of the same input price, else from the input', function (int $input, int $write, int $read, int $written, int $readBack): void {
    alpPrice(alpChannel(), $input, 9_000_000, write: $write, read: $read);

    expect(AiGateway::costMicroUsd(AiTask::Translate, 1_000_000, 0, 0, 1_000_000))->toBe($written)
        ->and(AiGateway::costMicroUsd(AiTask::Translate, 1_000_000, 0, 1_000_000, 0))->toBe($readBack);
})->with([
    // the configuration: input 1, write 1.25, read 0.10 USD
    'both in the table' => [1_000_000, 1_600_000, 300_000, 1_600_000, 300_000],
    'only the write in the table' => [1_000_000, 1_600_000, 0, 1_600_000, 100_000],
    'only the read in the table' => [1_000_000, 0, 300_000, 1_250_000, 300_000],
    'neither, the same input price' => [1_000_000, 0, 0, 1_250_000, 100_000],
    'neither, another input price' => [2_000_001, 0, 0, 2_500_002, 2_000_001],
    'only the read in the table, another input price' => [2_000_000, 0, 300_000, 2_500_000, 300_000],
]);

it('prices each model as itself, through the provider it was called with', function (): void {
    alpPrice(alpChannel(), 3_000_000, 9_000_000);
    alpPrice(alpChannel(model: 'claude-sonnet-5-5'), 4_000_000, 9_000_000);
    alpPrice(alpChannel(alpProvider('bedrock')), 5_000_000, 9_000_000);

    expect(AiGateway::modelCostMicroUsd(ALP_MODEL, 1_000_000, 0, provider: 'anthropic'))->toBe(3_000_000)
        ->and(AiGateway::modelCostMicroUsd('claude-sonnet-5-5', 1_000_000, 0, provider: 'anthropic'))->toBe(4_000_000)
        ->and(AiGateway::modelCostMicroUsd(ALP_MODEL, 1_000_000, 0, provider: 'bedrock'))->toBe(5_000_000)
        // the provider is not known
        ->and(AiGateway::modelCostMicroUsd(ALP_MODEL, 1_000_000, 0))->toBe(1_000_000);
});

it('settles a call at the table\'s price inside the website\'s transaction', function (): void {
    seedTenancy();
    resetAiLedger();
    alpPrice(alpChannel(), 2_000_000, 10_000_000);

    expect(alpSettle(alpBegun()))->toBe(10)
        ->and(alpCosts())->toBe([3_000]);
});

it('settles a call at the configured price when the table cannot be read, its transaction unharmed', function (): void {
    seedTenancy();
    resetAiLedger();
    alpPrice(alpChannel(), 2_000_000, 10_000_000);
    Exceptions::fake();
    alpBreakPriceReads();

    // the words are charged and the event is committed: 1,000 in at 1 USD and 100 out at 5 USD per million
    expect(alpSettle(alpBegun()))->toBe(10)
        ->and(alpCosts())->toBe([1_500]);
    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (QueryException $e): bool => $e->getCode() === '42P01');
});

it('uses the configured price when the table cannot be read outside a transaction, and reports it once a request', function (): void {
    alpPrice(alpChannel(), 2_000_000, 10_000_000);
    Exceptions::fake();
    alpBreakPriceReads();

    expect(alpInput())->toBe(1_000_000)
        ->and(alpInput())->toBe(1_000_000)
        ->and(AiGateway::modelCostMicroUsd('claude-sonnet-5-5', 1_000_000, 0, provider: 'anthropic'))->toBe(2_000_000)
        ->and(DB::transactionLevel())->toBe(0);
    Exceptions::assertReportedCount(1);
});

it('leaves the caller\'s own time limit as it was after a read inside its transaction', function (): void {
    alpPrice(alpChannel(), 2_000_000, 10_000_000);

    DB::transaction(function (): void {
        DB::statement("set local statement_timeout = '12s'");
        expect(alpInput())->toBe(2_000_000)
            ->and(DB::scalar("select current_setting('statement_timeout')"))->toBe('12s');
    });
});

it('reads the prices of a model once a request, and none when no token was used', function (): void {
    alpPrice(alpChannel(), 2_000_000, 10_000_000);

    expect(alpReads(function (): void {
        expect(AiGateway::costMicroUsd(AiTask::Translate, 0, 0))->toBe(0);
    }))->toBe(0)
        ->and(alpReads(function (): void {
            alpInput();
            alpInput(CarbonImmutable::now()->addDay());
            alpInput();
        }))->toBe(1);
    // a model the table does not price is not asked for again either
    expect(alpReads(function (): void {
        AiGateway::modelCostMicroUsd('claude-sonnet-5-5', 1, 0, provider: 'anthropic');
        AiGateway::modelCostMicroUsd('claude-sonnet-5-5', 1, 0, provider: 'anthropic');
    }))->toBe(1);
});

it('keeps no price past the request that read it', function (): void {
    $channel = alpChannel();
    alpPrice($channel, 2_000_000, 10_000_000);
    expect(alpInput())->toBe(2_000_000);
    $prices = app(ModelPrices::class);
    alpPrice($channel, 3_000_000, 10_000_000, '2026-02-01 00:00:00+00');

    app()->forgetScopedInstances(); // what Octane and the queue do between two requests or jobs
    expect(app(ModelPrices::class))->not->toBe($prices)
        ->and(alpInput())->toBe(3_000_000);
});

it('prints in ai:eval the cost at the table\'s price', function (): void {
    config(['ai.providers.anthropic.key' => 'test-placeholder-not-a-key']);
    alpPrice(alpChannel(), 3_000_000, 9_000_000, write: 3_750_000, read: 300_000);
    TextTranslationAgent::fake(static function (string $prompt): StructuredTextResponse {
        $answer = ['translations' => json_decode($prompt, true)];

        return new StructuredTextResponse($answer, (string) json_encode($answer), new TextUsage(100_000, 0, 40_000, 50_000), new Meta('anthropic', ALP_MODEL));
    });

    // the sample's three languages, a call each: 10,000 plain, 40,000 read from the prompt cache, 50,000 written to it
    expect(Artisan::call('ai:eval', ['task' => 'translate', '--model' => [ALP_MODEL], '--no-repair' => true]))->toBe(0)
        ->and(Artisan::output())->toMatch('/'.ALP_MODEL.'\s*\|\s*all\s*\|\s*\|[^|]*\|\s*0\.6885\s*\|/');
});

it('uses the configuration where no price table is bound', function (): void {
    alpPrice(alpChannel(), 2_000_000, 10_000_000);
    app()->offsetUnset(ModelPrices::class);

    expect(app()->bound(ModelPrices::class))->toBeFalse()
        ->and(alpInput())->toBe(1_000_000);
});

it('records the channel and the key a call used, each only when known for certain, and charges it as ever', function (Closure $catalog): void {
    seedTenancy();
    resetAiLedger();
    alpOthers();
    $whose = $catalog();
    alpAnswers();
    $slot = alpBegun();
    alpAsk($slot);

    expect(alpEnd($slot))->toBe(10)
        ->and(alpWhose())->toBe($whose)
        ->and(alpCharged())->toBe(['status' => 'ok', 'units_charged' => 10, 'cost_micro_usd' => 1_500, 'input_tokens' => 1_000, 'output_tokens' => 100]);
})->with([
    'the server\'s key' => [fn (): array => [alpChannel()->id, null]],
    'the server\'s key, an organisation reached at an address of its own' => [function (): array {
        alpPrice(alpChannel($provider = alpProvider()), 3_000_000, 9_000_000);
        $provider->update(['base_url' => 'https://ai.example.test/v1']);

        return [0, null];
    }],
    'a stored key, an organisation reached at an address of its own' => [function (): array {
        $channel = alpChannel($provider = alpProvider());
        $provider->update(['base_url' => 'https://ai.example.test/v1']);

        return [$channel->id, alpKey($provider)->id];
    }],
    'the server\'s key, a retired channel and another provider\'s beside' => [function (): array {
        alpChannel($provider = alpProvider(), status: 'retired');
        alpChannel(alpProvider('bedrock'));

        return [alpChannel($provider)->id, null];
    }],
    'the server\'s key, a second organisation without a channel' => [function (): array {
        alpChannel();
        alpProvider();

        return [0, null];
    }],
    'the server\'s key, only a retired channel' => [function (): array {
        alpChannel(status: 'retired');

        return [0, null];
    }],
    'the server\'s key, a model not in the catalog' => [fn (): array => [0, null]],
    'the server\'s key, two channels' => [function (): array {
        alpChannel($provider = alpProvider());
        alpChannel($provider);

        return [0, null];
    }],
    'a stored key' => [function (): array {
        $channel = alpChannel($provider = alpProvider());

        return [$channel->id, alpKey($provider)->id];
    }],
    'a stored key, a retired provider\'s channel beside' => [function (): array {
        alpChannel(alpProvider(status: 'retired'));
        $channel = alpChannel($provider = alpProvider());

        return [$channel->id, alpKey($provider)->id];
    }],
    'a stored key, only a retired provider\'s channel' => [function (): array {
        alpChannel(alpProvider(status: 'retired'));

        return [0, alpKey(alpProvider())->id];
    }],
    'a stored key, a model not in the catalog' => [fn (): array => [0, alpKey(alpProvider())->id]],
    'a stored key, two channels' => [function (): array {
        alpChannel($provider = alpProvider());
        alpChannel($provider);

        return [0, alpKey($provider)->id];
    }],
    'a stored key, a channel of another organisation beside' => [function (): array {
        $channel = alpChannel($provider = alpProvider());
        alpChannel();

        return [$channel->id, alpKey($provider)->id];
    }],
    'a stored key of another organisation than the channel\'s' => [function (): array {
        alpPrice(alpChannel(), 3_000_000, 9_000_000);

        return [0, alpKey(alpProvider())->id];
    }],
]);

it('charges a call at the price of the channel it went through, whatever another organisation\'s says', function (bool $second, int $cost): void {
    seedTenancy();
    resetAiLedger();
    alpOthers();
    $providers = [alpProvider(), alpProvider()];
    alpPrice(alpChannel($providers[0]), 3_000_000, 9_000_000);
    alpPrice(alpChannel($providers[1]), 7_000_000, 20_000_000);
    alpKey($providers[(int) $second]);
    alpAnswers();
    $slot = alpBegun();
    alpAsk($slot);
    alpEnd($slot);

    expect(alpCharged()['cost_micro_usd'])->toBe($cost);
})->with([
    'the first' => [false, 1_000 * 3 + 100 * 9],
    'the second' => [true, 1_000 * 7 + 100 * 20],
]);

it('charges a call with the server\'s key at the price of the organisations it can have gone to, not of one with an address of its own', function (): void {
    seedTenancy();
    resetAiLedger();
    alpOthers();
    $away = alpProvider();
    $away->update(['base_url' => 'https://ai.example.test/v1']);
    alpPrice(alpChannel($away), 7_000_000, 20_000_000);
    alpPrice(alpChannel(), 3_000_000, 9_000_000);
    alpAnswers();
    $slot = alpBegun();
    alpAsk($slot);
    alpEnd($slot);

    expect(alpCharged()['cost_micro_usd'])->toBe(3_900)->and(alpWhose())->toBe([0, null]);
});

it('charges calls made with the keys of two organisations at their one price, and at the configured one when one of them has no channel', function (bool $first, bool $second, int $cost): void {
    seedTenancy();
    resetAiLedger();
    alpOthers();
    $key = alpKey($one = alpProvider());
    alpKey($two = alpProvider());
    foreach (array_keys([$first, $second], true, true) as $priced) {
        alpPrice(alpChannel([$one, $two][$priced]), 3_000_000, 9_000_000);
    }
    alpAnswers();
    $slot = alpBegun();
    alpAsk($slot);
    alpKeyOff($key);
    alpAsk($slot);
    alpEnd($slot);

    expect(alpCharged()['cost_micro_usd'])->toBe($cost)->and(alpWhose())->toBe([0, null]);
})->with([
    'both have the same price' => [true, true, 2 * 3_900],
    'the first has no channel' => [false, true, 2 * 1_500],
    'the second has no channel' => [true, false, 2 * 1_500],
]);

it('charges the configured price for a channel that has none yet, whatever another organisation\'s says', function (): void {
    seedTenancy();
    resetAiLedger();
    alpOthers();
    alpPrice(alpChannel(), 3_000_000, 9_000_000);
    alpChannel($own = alpProvider());
    alpKey($own);
    alpAnswers();
    $slot = alpBegun();
    alpAsk($slot);
    alpEnd($slot);

    expect(alpCharged()['cost_micro_usd'])->toBe(1_500);
});

it('names no channel for a call with the server\'s key while the driver had two organisations, one retired before the call was recorded', function (): void {
    seedTenancy();
    resetAiLedger();
    alpOthers();
    alpChannel();
    $second = alpProvider();
    alpAnswers();
    $slot = alpBegun();
    alpAsk($slot);
    $second->update(['status' => 'retired']);

    expect(alpEnd($slot))->toBe(10)
        ->and(alpWhose())->toBe([0, null])
        ->and(alpCharged()['input_tokens'])->toBe(1_000);
});

it('names the key of an attempt of several calls only when all used the same one, and the channel only within one organisation', function (Closure $catalog): void {
    seedTenancy();
    resetAiLedger();
    alpOthers();
    [$whose, $change] = $catalog();
    alpAnswers();
    $slot = alpBegun();
    alpAsk($slot);
    $change();
    alpAsk($slot);
    alpAsk($slot);

    expect(alpEnd($slot))->toBe(10)
        ->and(alpWhose())->toBe($whose)
        ->and(alpCharged())->toBe(['status' => 'ok', 'units_charged' => 10, 'cost_micro_usd' => 4_500, 'input_tokens' => 3_000, 'output_tokens' => 300]);
})->with([
    'the same key' => [function (): array {
        $channel = alpChannel($provider = alpProvider());

        return [[$channel->id, alpKey($provider)->id], fn () => null];
    }],
    'another key of the same organisation' => [function (): array {
        $channel = alpChannel($provider = alpProvider());
        $first = alpKey($provider);
        alpKey($provider);

        return [[$channel->id, null], fn () => alpKeyOff($first)];
    }],
    'the server\'s key, then a stored one' => [function (): array {
        $channel = alpChannel($provider = alpProvider());

        return [[$channel->id, null], fn () => alpKey($provider)];
    }],
    'the server\'s key, then a stored one, of two organisations entered since' => [function (): array {
        alpChannel($provider = alpProvider());

        return [[0, null], function () use ($provider): void {
            alpProvider();
            alpKey($provider);
        }];
    }],
    'the server\'s key, then a stored one of an organisation entered after the catalog was read' => [function (): array {
        alpChannel();

        return [[0, null], function (): void {
            alpInput();
            alpKey(alpProvider());
        }];
    }],
    'the server\'s key, then a stored one of another organisation' => [function (): array {
        alpChannel();
        $other = alpProvider();

        return [[0, null], fn () => alpKey($other)];
    }],
    'keys of two organisations, the first the channel\'s' => [function (): array {
        alpChannel($provider = alpProvider());
        $first = alpKey($provider);
        alpKey(alpProvider());

        return [[0, null], fn () => alpKeyOff($first)];
    }],
    'keys of two organisations, the second the channel\'s' => [function (): array {
        $first = alpKey(alpProvider());
        alpChannel($provider = alpProvider());
        alpKey($provider);

        return [[0, null], fn () => alpKeyOff($first)];
    }],
]);

it('counts the repair call of a translation among the calls of its attempt', function (): void {
    seedTenancy();
    resetAiLedger();
    config(['bs-ai.translate.repair' => true, 'bs-ai.translate.timeout' => 20, 'bs-ai.translate.budget' => 25]);
    $channel = alpChannel($provider = alpProvider());
    $first = alpKey($provider);
    alpKey($provider);
    alpAnswers(function (int $call) use ($first): string {
        alpKeyOff($first);

        return $call === 1 ? 'Price 99' : 'Price 100';
    });
    $slot = alpBegun();
    alpAsk($slot, 'Giá 100');
    alpEnd($slot);

    expect(alpCharged()['input_tokens'])->toBe(2_000)
        ->and(alpWhose())->toBe([$channel->id, null]);
});

it('records whose a call of every job was, also one the provider refused', function (AiTask $task, int $units, Closure $call): void {
    seedTenancy();
    resetAiLedger();
    alpOthers();
    $model = 'claude-of-'.$task->value;
    config(["bs-ai.{$task->value}.provider" => 'anthropic', "bs-ai.{$task->value}.model" => $model, "bs-ai.{$task->value}.enabled" => true]);
    $channel = alpChannel($provider = alpProvider(), $model);
    $key = alpKey($provider);
    alpRefuses();
    $ai = app(AiGateway::class);
    $slot = $ai->acquire($task, 1) ?? throw new RuntimeException('No slot is free.');
    app(Tenancy::class)->enter(1, fn () => expect($ai->reserve($slot, $units, 1_000))->toBe(AiReserve::Held));
    $slot->begin();
    try {
        $call($ai, $slot);
    } catch (Throwable) {
        // some jobs throw what others answer with nothing
    }
    $reads = alpReads(fn () => alpEnd($slot, 'failed', 0));

    Http::assertSent(fn (): bool => true);
    expect(alpWhose())->toBe([$channel->id, $key->id])
        ->and(alpCharged())->toBe(['status' => 'failed', 'units_charged' => 0, 'cost_micro_usd' => 0, 'input_tokens' => 0, 'output_tokens' => 0])
        ->and($reads)->toBe(1);
})->with([
    'a translation' => [AiTask::Translate, 10, fn (AiGateway $ai, AiSlot $slot) => $ai->translate(['Liên hệ'], 'vi', 'en', null, $slot)],
    'a Google title and description' => [AiTask::SeoPair, 10, fn (AiGateway $ai, AiSlot $slot) => $ai->suggestSeo(new SeoSource('page', 'Liên hệ'), 'vi', $slot)],
    'a post' => [AiTask::WritePost, 10, fn (AiGateway $ai, AiSlot $slot) => $ai->writeOutline(new PostBrief('Bánh mì', PostKind::Guide, PostAudience::Retail, PostTone::Plain, PostLength::Short, 'vi'), $slot)],
    'an edit' => [AiTask::Rewrite, 10, fn (AiGateway $ai, AiSlot $slot) => $ai->editText(new EditRequest(EditInstruction::Polish, [new Passage(1, 'Bánh mì giòn và thơm hơn mỗi sáng.')], 'vi'), $slot)],
    'a check' => [AiTask::Check, 0, fn (AiGateway $ai, AiSlot $slot) => $ai->checkText(new CheckRequest([new Passage(1, 'Bánh mì giòn và thơm hơn mỗi sáng.')], ['Giá bao nhiêu?'], 'vi'), $slot)],
    'a manner of writing' => [AiTask::LearnVoice, 0, fn (AiGateway $ai, AiSlot $slot) => $ai->learnVoice(['Bánh mì giòn và thơm hơn mỗi sáng.'], 'vi', $slot)],
]);

it('records no channel and no key, and asks for none, when no call was sent', function (): void {
    seedTenancy();
    resetAiLedger();
    alpChannel($provider = alpProvider());
    $key = alpKey($provider);
    alpAnswers();
    expect(AiGateway::enabled(AiTask::Translate))->toBeTrue();
    $slot = alpBegun();
    $ai = app(AiGateway::class);
    // turned off between the page and the call: the call finds no key it may use
    AiProviderKey::query()->whereKey($key->id)->update(['status' => 'off']);
    $ai->translate(['Liên hệ'], 'vi', 'en', null, $slot);
    $reads = alpReads(fn () => alpEnd($slot, 'failed', 0));

    Http::assertNothingSent();
    expect(AiProviderCall::refused('translate'))->toBeTrue()
        ->and(alpWhose())->toBe([0, null])
        ->and($reads)->toBe(0);
});

it('records an attempt and its charge without a channel when the catalog cannot be read, and reports it once', function (bool $answered): void {
    seedTenancy();
    resetAiLedger();
    alpChannel($provider = alpProvider());
    $key = alpKey($provider);
    $answered ? alpAnswers() : alpRefuses();
    $slot = alpBegun();
    alpAsk($slot);
    Exceptions::fake();
    alpBreakPriceReads();

    expect(alpEnd($slot, $answered ? 'ok' : 'failed', $answered ? 10 : 0))->toBe($answered ? 10 : 0)
        ->and(alpWhose())->toBe([0, $key->id])
        ->and(alpCosts())->toBe([$answered ? 1_500 : 0]);
    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (QueryException $e): bool => $e->getCode() === '42P01');
})->with(['a call that answered' => true, 'a call that failed' => false]);

it('records the same channel and key when the attempt is settled again after its result was rolled back', function (): void {
    seedTenancy();
    resetAiLedger();
    $channel = alpChannel($provider = alpProvider());
    $key = alpKey($provider);
    alpAnswers();
    $slot = alpBegun();
    alpAsk($slot);
    app(Tenancy::class)->enter(1, function () use ($slot): void {
        try {
            DB::transaction(function () use ($slot): void {
                expect(app(AiGateway::class)->settle($slot, 'ok', 10))->toBe(10);
                throw new RuntimeException('the result was not written');
            });
        } catch (RuntimeException) {
            $slot->unsettled();
        }
    });

    expect(alpEnd($slot, 'failed', 0))->toBe(0)
        ->and(alpWhose())->toBe([$channel->id, $key->id])
        ->and(alpCharged())->toBe(['status' => 'failed', 'units_charged' => 0, 'cost_micro_usd' => 1_500, 'input_tokens' => 1_000, 'output_tokens' => 100]);
});

it('changes nothing of an attempt already recorded, whichever key was used since', function (): void {
    seedTenancy();
    resetAiLedger();
    $channel = alpChannel($provider = alpProvider());
    $key = alpKey($provider);
    alpKey($provider);
    alpAnswers();
    $slot = alpBegun();
    alpAsk($slot);
    expect(alpEnd($slot))->toBe(10);
    alpKeyOff($key);
    alpAsk($slot);

    expect(alpEnd($slot))->toBe(10)
        ->and(alpWhose())->toBe([$channel->id, $key->id])
        ->and(alpCosts())->toBe([1_500])
        ->and(DB::connection('pgsql_admin')->table('ai_usage_daily')->sole()->calls)->toBe(1);
});

it('settles a call with tokens in as many queries whether or not it is known whose it was', function (): void {
    seedTenancy();
    resetAiLedger();
    alpPrice(alpChannel($provider = alpProvider()), 2_000_000, 10_000_000);
    alpKey($provider);
    alpAnswers();
    $count = 0;
    DB::listen(static function () use (&$count): void {
        $count++;
    });
    $queries = static function (Closure $use) use (&$count): int {
        app()->forgetScopedInstances();
        $slot = alpBegun();
        $use($slot);
        $before = $count;
        alpEnd($slot);

        return $count - $before;
    };
    $tokensOnly = static fn (AiSlot $slot) => $slot->usage->add(1_000, 100);
    $queries($tokensOnly);

    expect($queries(alpAsk(...)))->toBe($queries($tokensOnly))
        ->and(alpCosts())->toBe([3_000, 3_000, 3_000]);
});

it('records the key and no channel where no catalog is bound', function (): void {
    seedTenancy();
    resetAiLedger();
    alpChannel($provider = alpProvider());
    $key = alpKey($provider);
    alpAnswers();
    app()->offsetUnset(ModelPrices::class);
    $slot = alpBegun();
    alpAsk($slot);
    alpEnd($slot);

    expect(alpWhose())->toBe([0, $key->id]);
});

it('counts a call under its provider\'s name in the console\'s month, not under the shared connection', function (): void {
    seedTenancy();
    resetAiLedger();
    alpChannel($provider = alpProvider());
    alpAnswers();
    $slot = alpBegun();
    alpAsk($slot);
    alpEnd($slot);
    // noon of the day it was counted on: that day is in the console's month whatever the hour the test runs at
    $day = DB::connection('pgsql_admin')->table('ai_usage_daily')->sole()->day;
    $this->travelTo(CarbonImmutable::parse($day.' 05:00:00', 'UTC'));

    expect(app(AiConsoleData::class)->monthSplit(AiConsoleData::BY_PROVIDER, 1_500))
        ->toBe([['kind' => AiConsoleData::NAMED, 'key' => $provider->name, 'micro' => 1_500]]);
});

/** A provider with the daily ceiling $ceiling and one channel, in a website ready to call; each call costs 1,500. */
function alpCapped(?int $ceiling): AiProvider
{
    seedTenancy();
    resetAiLedger();
    $provider = alpProvider();
    $provider->forceFill(['daily_budget_micro_usd' => $ceiling])->save();
    alpChannel($provider);
    alpAnswers();

    return $provider;
}

/** One part in a request of its own, called and settled: the words its customer has used. */
function alpPart(): ?int
{
    app()->forgetScopedInstances();
    $slot = alpBegun();
    alpAsk($slot);

    return alpEnd($slot);
}

/** @return list<array{string, string, int, int}> what was told, oldest first: threshold, provider, spent, ceiling */
function alpTold(): array
{
    return Event::dispatched(AiDailyCeilingReached::class)
        ->map(fn (array $args): array => [$args[0]->threshold, $args[0]->provider, $args[0]->spentMicroUsd, $args[0]->ceilingMicroUsd])->values()->all();
}

it('tells once a UTC day that a provider is near its ceiling and once that it reached it, and again for a raised ceiling and the next day', function (): void {
    $provider = alpCapped(5_500);
    Event::fake([AiDailyCeilingReached::class]);
    alpPart();
    alpPart();
    expect(alpTold())->toBe([]);
    alpPart();
    expect(alpTold())->toBe([['near', $provider->name, 4_500, 5_500]]);
    alpPart();
    expect(alpTold())->toBe([['near', $provider->name, 4_500, 5_500], ['reached', $provider->name, 6_000, 5_500]]);

    // raised on the same day: the AI stops again at the new ceiling, so that one is told too
    AiProvider::query()->whereKey($provider->id)->update(['daily_budget_micro_usd' => 7_500]);
    alpPart();
    expect(array_slice(alpTold(), 2))->toBe([['reached', $provider->name, 7_500, 7_500]]);

    // the next day one step takes it past both: only the second is told, and once
    foreach ([1, 2] as $part) {
        app()->forgetScopedInstances();
        $slot = alpBegun();
        AiProvider::query()->whereKey($provider->id)->update(['daily_budget_micro_usd' => 90_000]);
        alpAsk($slot);
        $this->travelTo(now('UTC')->addDay()->startOfDay());
        DB::connection('pgsql_admin')->table('ai_usage_daily')->insert([
            'day' => now('UTC')->toDateString(), 'channel_id' => AiModelChannel::query()->sole()->id, 'task' => 'translate', 'stripe' => $part, 'cost_micro_usd' => 95_000,
        ]);
        alpEnd($slot);
        $this->travelBack();
    }
    expect(array_slice(alpTold(), 3))->toBe([['reached', $provider->name, 95_000, 90_000]]);
});

it('counts and tells a stored key\'s cost for its provider also when the channel is not known, and names it in the month', function (): void {
    alpOthers();
    $provider = alpCapped(5_500);
    // two channels of the model: which one a call goes through is not known
    alpChannel($provider);
    alpKey($provider);
    Event::fake([AiDailyCeilingReached::class]);
    foreach ([1, 2, 3] as $part) {
        alpPart();
    }
    // another job's model has one channel there: both kinds of cost are one line of the provider
    DB::connection('pgsql_admin')->table('ai_usage_daily')->insert([
        'day' => $day = DB::connection('pgsql_admin')->table('ai_usage_daily')->max('day'), 'channel_id' => alpChannel($provider, 'claude-other')->id,
        'task' => 'seo_pair', 'stripe' => 1, 'cost_micro_usd' => 700,
    ]);

    expect(DB::connection('pgsql_admin')->table('ai_usage_daily')->where('task', 'translate')->pluck('channel_id')->unique()->all())->toBe([0])
        ->and(alpTold())->toBe([['near', $provider->name, 4_500, 5_500]]);

    // the hour both the console's month and the ledger's UTC day agree on
    $this->travelTo(CarbonImmutable::parse($day.' 05:00:00', 'UTC'));
    expect(app(AiConsoleData::class)->monthSplit(AiConsoleData::BY_PROVIDER, 5_200))
        ->toBe([['kind' => AiConsoleData::NAMED, 'key' => $provider->name, 'micro' => 5_200]]);
});

it('tells nothing, and settles without another query, while no ceiling is entered', function (): void {
    alpCapped(null);
    Event::fake([AiDailyCeilingReached::class]);
    $slot = alpBegun();
    alpAsk($slot);
    $asked = [];
    DB::listen(static function ($query) use (&$asked): void {
        $asked[] = $query->sql;
    });

    expect(alpEnd($slot))->toBe(10)->and($asked)->not->toBe([])
        ->and(implode("\n", $asked))->not->toContain('daily_budget')->not->toContain('ai_usage_daily')->and(alpTold())->toBe([]);
});

it('tells nothing of a settle that was rolled back', function (): void {
    alpCapped(1_000);
    Event::fake([AiDailyCeilingReached::class]);
    $slot = alpBegun();
    alpAsk($slot);
    DB::beginTransaction();
    app(Tenancy::class)->enter(1, fn (): ?int => app(AiGateway::class)->settle($slot, 'ok', 10));
    DB::rollBack();
    expect(alpTold())->toBe([]);

    $slot->unsettled();
    expect(alpEnd($slot))->toBe(10)->and(alpTold())->toHaveCount(1);
});

it('settles as ever when nobody can be told', function (string $broken): void {
    alpCapped(1_000);
    Exceptions::fake();
    match ($broken) {
        'mail' => Event::listen(AiDailyCeilingReached::class, fn () => throw new RuntimeException('no mail')),
        'cost' => DB::connection()->beforeExecuting(static function (string $query, array $bindings, Connection $connection): void {
            if (str_contains($query, 'from "ai_usage_daily"') || str_contains($query, 'join "ai_usage_daily"')) {
                $connection->statement('set local search_path to pg_catalog');
            }
        }),
    };

    expect(alpPart())->toBe(10)->and(alpCosts())->toBe([1_500])->and((int) DB::scalar('select 7'))->toBe(7);
    Exceptions::assertReported($broken === 'mail' ? RuntimeException::class : QueryException::class);
})->with(['mail', 'cost']);

it('makes no call at the ceiling, charges no words, leaves no hold and does not count toward the website\'s pause', function (): void {
    alpCapped(1_500);
    expect(alpPart())->toBe(10);
    $gateway = app(AiGateway::class);
    $gateway->clearPause(AiTask::Translate, 1);

    for ($part = 1; $part <= 5; $part++) {
        app()->forgetScopedInstances();
        $slot = alpBegun();
        expect($gateway->translate(['Liên hệ'], 'vi', 'en', null, $slot))->toBe([null]);
        $gateway->failed(AiTask::Translate, 1);
        expect(alpEnd($slot, 'failed', 0))->toBe(10);
    }

    Http::assertSentCount(1);
    expect($gateway->pausedFor(AiTask::Translate, 1))->toBe(0)->and(alpCosts())->toBe([1_500, 0, 0, 0, 0, 0])
        ->and(DB::connection('pgsql_admin')->table('ai_usage_holds')->count())->toBe(0);
});
