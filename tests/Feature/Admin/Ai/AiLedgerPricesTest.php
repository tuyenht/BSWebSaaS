<?php

declare(strict_types=1);

use App\Modules\Admin\Models\Ai\AiModel;
use App\Modules\Admin\Models\Ai\AiModelChannel;
use App\Modules\Admin\Models\Ai\AiModelPrice;
use App\Modules\Admin\Models\Ai\AiProvider;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiReserve;
use App\Modules\Shared\Ai\AiSlot;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Ai\TextTranslationAgent;
use App\Modules\Shared\Contracts\ModelPrices;
use App\Modules\Tenancy\Context\Tenancy;
use Carbon\CarbonImmutable;
use Database\Seeders\AiCatalogSeeder;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\StructuredTextResponse;

/*
 * What the AI ledger writes a call down as costing: the price table's row in force when the call was made, for the
 * provider and model called; the server configuration (bs-ai.prices) wherever the table does not say for certain.
 * The provider is never called here.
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
