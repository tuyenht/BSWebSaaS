<?php

use App\Modules\Admin\Models\Ai\AiModelChannel;
use App\Modules\Admin\Models\Ai\AiModelPrice;
use App\Modules\Admin\Models\Ai\AiProvider;
use Database\Seeders\AiCatalogSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * The AI catalog's list prices (AiCatalogSeeder): dated, integer micro-USD rows the gateway reads to
 * record a real cost. Idempotent, white-label, no key, no route, and the console's own rows win.
 */

beforeEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate ai_providers, ai_models restart identity cascade');
});

afterEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate ai_providers, ai_models restart identity cascade');
});

/** The channel of $modelKey through the provider of $driver. */
function acsChannel(string $modelKey, string $driver): AiModelChannel
{
    return AiModelChannel::query()
        ->join('ai_models', 'ai_models.id', '=', 'ai_model_channels.model_id')
        ->join('ai_providers', 'ai_providers.id', '=', 'ai_model_channels.provider_id')
        ->where('ai_models.model_key', $modelKey)->where('ai_providers.driver', $driver)
        ->select('ai_model_channels.*')->sole();
}

/** @return array<string, list<array<string, mixed>>> every catalog row, ids and ulids dropped, for comparing two runs */
function acsSnapshot(): array
{
    $rows = fn (string $table, string $order): array => DB::table($table)->orderBy($order)->get()
        ->map(fn (object $row): array => collect((array) $row)->except(['ulid', 'created_at', 'updated_at'])->all())->all();

    return [
        'providers' => $rows('ai_providers', 'id'),
        'models' => $rows('ai_models', 'id'),
        'channels' => $rows('ai_model_channels', 'id'),
        'prices' => $rows('ai_model_prices', 'id'),
    ];
}

it('seeds the same rows however often it runs', function (): void {
    $this->seed(AiCatalogSeeder::class);
    $first = acsSnapshot();
    $this->seed(AiCatalogSeeder::class);

    expect(acsSnapshot())->toBe($first)
        ->and(DB::table('ai_providers')->count())->toBe(4)
        ->and(DB::table('ai_models')->count())->toBe(6)
        ->and(DB::table('ai_model_channels')->count())->toBe(8)
        ->and(DB::table('ai_model_prices')->count())->toBe(7);
});

it('stores every price as the integer micro-USD of the vendor list', function (string $model, string $driver, string $from, int $input, int $output, int $image): void {
    $this->seed(AiCatalogSeeder::class);

    $price = DB::table('ai_model_prices')->where('channel_id', acsChannel($model, $driver)->id)
        ->where('effective_from', $from)->sole();

    $money = ['input_micro_usd_per_mtok', 'output_micro_usd_per_mtok', 'image_micro_usd', 'cache_read_micro_usd_per_mtok', 'cache_write_micro_usd_per_mtok', 'search_micro_usd'];
    $types = DB::table('information_schema.columns')->where('table_schema', 'public')->where('table_name', 'ai_model_prices')
        ->whereIn('column_name', $money)->pluck('data_type')->unique()->values()->all();
    expect($types)->toBe(['bigint']);
    foreach ($money as $column) {
        expect(ctype_digit((string) $price->{$column}))->toBeTrue("{$column} is not a whole number");
    }
    expect((int) $price->input_micro_usd_per_mtok)->toBe($input)
        ->and((int) $price->output_micro_usd_per_mtok)->toBe($output)
        ->and((int) $price->image_micro_usd)->toBe($image)
        ->and((int) $price->cache_read_micro_usd_per_mtok + (int) $price->cache_write_micro_usd_per_mtok + (int) $price->search_micro_usd)->toBe(0);
})->with([
    'haiku 4.5' => ['claude-haiku-4-5', 'anthropic', AiCatalogSeeder::LISTED_FROM, 1_000_000, 5_000_000, 0],
    'haiku 5.5 (≤100k)' => ['claude-haiku-5-5', 'anthropic', AiCatalogSeeder::LISTED_FROM, 100_000, 500_000, 0],
    'sonnet 5.5' => ['claude-sonnet-5-5', 'anthropic', AiCatalogSeeder::LISTED_FROM, 2_000_000, 10_000_000, 0],
    'gemini flash intro' => ['gemini-3.6-flash', 'gemini', AiCatalogSeeder::LISTED_FROM, 750_000, 3_750_000, 0],
    'gemini flash standard' => ['gemini-3.6-flash', 'gemini', AiCatalogSeeder::GEMINI_FLASH_STANDARD_FROM, 1_500_000, 7_500_000, 0],
    'gemini flash image' => ['gemini-3.1-flash-image', 'gemini', AiCatalogSeeder::LISTED_FROM, 0, 0, 67_000],
    'gpt-image-2 medium' => ['gpt-image-2', 'openai', AiCatalogSeeder::LISTED_FROM, 0, 0, 53_000],
]);

it('switches gemini-3.6-flash from the intro to the standard price on 2027-01-01 UTC', function (): void {
    $this->seed(AiCatalogSeeder::class);
    $channel = acsChannel('gemini-3.6-flash', 'gemini')->id;
    $at = fn (string $when): ?AiModelPrice => AiModelPrice::query()->inForce($channel, Carbon::parse($when))->first();

    expect($at('2026-12-31 23:59:59+00')?->input_micro_usd_per_mtok)->toBe(750_000)
        ->and($at('2026-12-31 23:59:59+00')?->output_micro_usd_per_mtok)->toBe(3_750_000)
        ->and($at('2027-01-01 00:00:00+00')?->input_micro_usd_per_mtok)->toBe(1_500_000)
        ->and($at('2027-01-01 00:00:00+00')?->output_micro_usd_per_mtok)->toBe(7_500_000)
        ->and($at('2026-12-06 23:59:59+00'))->toBeNull();
});

it('keeps Bedrock as a paused option with no price, and the Claude models direct', function (): void {
    $this->seed(AiCatalogSeeder::class);

    foreach (['claude-haiku-4-5', 'claude-sonnet-5-5'] as $model) {
        $bedrock = acsChannel($model, 'bedrock');
        expect($bedrock->status)->toBe('paused')
            ->and(DB::table('ai_model_prices')->where('channel_id', $bedrock->id)->count())->toBe(0);
    }
    foreach (['claude-haiku-4-5', 'claude-haiku-5-5', 'claude-sonnet-5-5'] as $model) {
        expect(acsChannel($model, 'anthropic')->status)->toBe('active');
    }
    expect(acsChannel('claude-haiku-4-5', 'anthropic')->model_ref)->toBe('claude-haiku-4-5-20251001')
        ->and(AiProvider::query()->where('driver', 'bedrock')->sole()->status)->toBe('paused');
});

it('seeds no key, no route, no budget and no brand', function (): void {
    $this->seed(AiCatalogSeeder::class);

    expect(DB::table('ai_provider_keys')->count())->toBe(0)
        ->and(DB::table('ai_task_routes')->count())->toBe(0)
        ->and(DB::table('ai_providers')->whereNotNull('daily_budget_micro_usd')->count())->toBe(0)
        ->and(DB::table('ai_providers')->where('options', '!=', '{}')->count())->toBe(0);

    $seeded = json_encode(acsSnapshot(), JSON_THROW_ON_ERROR).(string) file_get_contents(database_path('seeders/AiCatalogSeeder.php'));
    foreach (['sk-', 'AKIA', 'AIza', 'api_key', 'secret', 'baoson', 'Bảo Sơn', 'An Vinh'] as $needle) {
        expect(str_contains(mb_strtolower($seeded), mb_strtolower($needle)))->toBeFalse("found «{$needle}»");
    }
});

it('reuses the console\'s provider and leaves a channel it priced alone', function (): void {
    $org = 'org-'.Str::random(10);
    $provider = AiProvider::query()->create([
        'name' => 'Console '.Str::random(6), 'vendor' => 'anthropic', 'driver' => 'anthropic',
        'org_ref' => $org, 'data_region' => 'us', 'status' => 'active',
    ]);
    $this->seed(AiCatalogSeeder::class);
    $channel = acsChannel('claude-sonnet-5-5', 'anthropic');

    // a console price on a channel the seeder has not priced yet
    $haiku = acsChannel('claude-haiku-5-5', 'anthropic');
    DB::connection('pgsql_admin')->table('ai_model_prices')->where('channel_id', $haiku->id)->delete();
    AiModelPrice::query()->create([
        'channel_id' => $haiku->id, 'input_micro_usd_per_mtok' => 123, 'output_micro_usd_per_mtok' => 456,
        'effective_from' => '2026-11-01 00:00:00+00',
    ]);
    $this->seed(AiCatalogSeeder::class);

    expect(AiProvider::query()->where('vendor', 'anthropic')->count())->toBe(1)
        ->and(AiProvider::query()->where('vendor', 'anthropic')->sole()->org_ref)->toBe($org)
        ->and($channel->provider_id)->toBe($provider->id)
        ->and(AiModelPrice::query()->where('channel_id', $haiku->id)->pluck('input_micro_usd_per_mtok')->map(fn (mixed $v): int => (int) $v)->all())->toBe([123]);
});

it('gives every Claude model it prices the same list price in config bs-ai.prices, so the gateway and ai:eval cost it', function (): void {
    $checked = 0;
    foreach (AiCatalogSeeder::CHANNELS as $channel) {
        if ($channel['provider'] !== 'anthropic') {
            continue;
        }
        foreach ($channel['prices'] as $price) {
            // the prompt cache's prices beside them: a write at 1.25× and a read at 0.1× the input price
            $listed = ['input' => $price['input'], 'output' => $price['output'], 'cache_write' => intdiv($price['input'] * 5, 4), 'cache_read' => intdiv($price['input'], 10)];
            expect(config('bs-ai.prices.'.$channel['model']))->toBe($listed, $channel['model'])
                ->and(config('bs-ai.eval.prices.'.$channel['model']))->toBe($listed, $channel['model']);
            $checked++;
        }
    }

    expect($checked)->toBe(3);
});
