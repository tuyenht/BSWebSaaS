<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Modules\Admin\Models\Ai\AiModel;
use App\Modules\Admin\Models\Ai\AiModelChannel;
use App\Modules\Admin\Models\Ai\AiModelPrice;
use App\Modules\Admin\Models\Ai\AiProvider;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The AI catalog's vendor list prices (docs/notes/ai-platform.md §2.2), so the gateway records a real
 * cost instead of 0. Provider and model data only: no brand, no key, no task route, no budget. Not
 * called by DatabaseSeeder (each install chooses its catalog); run it on purpose:
 * `php artisan db:seed --class=AiCatalogSeeder`.
 *
 * Idempotent and never overwrites what the console entered:
 *  - a provider is matched by vendor + driver (the first one wins, whatever its org_ref), a model by
 *    model_key, a channel by model + provider; an existing row is reused untouched;
 *  - prices are append-only (app_user holds no UPDATE): a missing dated row is inserted, an existing
 *    one is left alone, and a channel that already holds a price the seeder did not write (any other
 *    effective_from) is skipped entirely — the console's price wins.
 *
 * Money is integer micro-USD (D5): per million tokens for text, per image for image models. Prices
 * as listed by each vendor and checked on LISTED_FROM; cache read/write prices are not seeded (0: the
 * ledger takes them from config bs-ai.prices while the input price there is the same).
 *
 * Schema limits (no column for them, so the cheapest/most common rate is stored and the rest is
 * written in the model's notes):
 *  - claude-haiku-5-5 has a long-context tier (prompts > 100k tokens cost 0.50 / 2.50 USD per 1M):
 *    the ≤ 100k rate is stored. The AI ledger prices every call by these rows, so a job whose prompt may
 *    pass 100k tokens must not run on this model before the tier can be stored; the limits of what each job
 *    sends (config bs-ai: max_words, limits) keep today's far below it.
 *  - gpt-image-2 prices by quality (1024²: low ≈ 0.006, medium ≈ 0.053, high ≈ 0.211 USD): medium is
 *    stored.
 */
final class AiCatalogSeeder extends Seeder
{
    /** The day the list prices below were checked: their effective_from. */
    public const string LISTED_FROM = '2026-12-07 00:00:00+00';

    /** gemini-3.6-flash leaves its introductory price on this day (UTC). */
    public const string GEMINI_FLASH_STANDARD_FROM = '2027-01-01 00:00:00+00';

    /**
     * key => [name, vendor, driver, status, data_region]. No key is seeded: a provider whose calls
     * need one stays paused until the console adds it. The Anthropic provider is active because the
     * running install already calls it with the key in .env.
     *
     * @var array<string, array{name: string, vendor: string, driver: string, status: string, data_region: string}>
     */
    public const array PROVIDERS = [
        'anthropic' => ['name' => 'Anthropic', 'vendor' => 'anthropic', 'driver' => 'anthropic', 'status' => 'active', 'data_region' => 'us'],
        'bedrock' => ['name' => 'AWS Bedrock', 'vendor' => 'aws', 'driver' => 'bedrock', 'status' => 'paused', 'data_region' => 'us'],
        'google' => ['name' => 'Google Gemini', 'vendor' => 'google', 'driver' => 'gemini', 'status' => 'paused', 'data_region' => 'us'],
        'openai' => ['name' => 'OpenAI', 'vendor' => 'openai', 'driver' => 'openai', 'status' => 'paused', 'data_region' => 'us'],
    ];

    /**
     * model_key => model row. claude-haiku-4-5 keeps the alias config/bs-ai.php sends (the model the
     * translate job runs today); its Anthropic channel pins the dated snapshot.
     *
     * @var array<string, array{display_name: string, lab: string, capabilities: list<string>, notes: string|null}>
     */
    public const array MODELS = [
        'claude-haiku-4-5' => ['display_name' => 'Claude Haiku 4.5', 'lab' => 'anthropic', 'capabilities' => ['text', 'text_long'], 'notes' => null],
        'claude-haiku-5-5' => [
            'display_name' => 'Claude Haiku 5.5', 'lab' => 'anthropic', 'capabilities' => ['text', 'text_long'],
            'notes' => 'Stored price is for prompts up to 100k tokens; above that the list price is 0.50 / 2.50 USD per 1M tokens (in / out). Its tokenizer yields about 30% more tokens than Claude Haiku 4.5 for the same text.',
        ],
        'claude-sonnet-5-5' => ['display_name' => 'Claude Sonnet 5.5', 'lab' => 'anthropic', 'capabilities' => ['text', 'text_long'], 'notes' => null],
        'gemini-3.6-flash' => [
            'display_name' => 'Gemini 3.6 Flash', 'lab' => 'google', 'capabilities' => ['text', 'text_long'],
            'notes' => 'Introductory price until 2026-12-31; standard price from 2027-01-01 (UTC).',
        ],
        'gemini-3.1-flash-image' => [
            'display_name' => 'Gemini 3.1 Flash Image', 'lab' => 'google', 'capabilities' => ['image_gen'],
            'notes' => 'Per image at 1K: image output is 60 USD per 1M tokens, about 1,120 tokens an image.',
        ],
        'gpt-image-2' => [
            'display_name' => 'GPT Image 2', 'lab' => 'openai', 'capabilities' => ['image_gen'],
            'notes' => 'Stored price is medium quality at 1024x1024; list prices: low about 0.006, high about 0.211 USD an image.',
        ],
    ];

    /**
     * One channel per row: model × provider, its status and its dated prices. Bedrock is an option
     * only (owner 06/12/2026 #6): paused, no prices (the console enters them when the account exists),
     * reached through the global inference profiles.
     *
     * @var list<array{model: string, provider: string, model_ref: string, status: string, prices: list<array{from: string, input: int, output: int, image: int}>}>
     */
    public const array CHANNELS = [
        ['model' => 'claude-haiku-4-5', 'provider' => 'anthropic', 'model_ref' => 'claude-haiku-4-5-20251001', 'status' => 'active', 'prices' => [
            ['from' => self::LISTED_FROM, 'input' => 1_000_000, 'output' => 5_000_000, 'image' => 0],
        ]],
        ['model' => 'claude-haiku-5-5', 'provider' => 'anthropic', 'model_ref' => 'claude-haiku-5-5', 'status' => 'active', 'prices' => [
            ['from' => self::LISTED_FROM, 'input' => 100_000, 'output' => 500_000, 'image' => 0],
        ]],
        ['model' => 'claude-sonnet-5-5', 'provider' => 'anthropic', 'model_ref' => 'claude-sonnet-5-5', 'status' => 'active', 'prices' => [
            ['from' => self::LISTED_FROM, 'input' => 2_000_000, 'output' => 10_000_000, 'image' => 0],
        ]],
        ['model' => 'claude-haiku-4-5', 'provider' => 'bedrock', 'model_ref' => 'global.anthropic.claude-haiku-4-5-20251001-v1:0', 'status' => 'paused', 'prices' => []],
        ['model' => 'claude-sonnet-5-5', 'provider' => 'bedrock', 'model_ref' => 'global.anthropic.claude-sonnet-5-5', 'status' => 'paused', 'prices' => []],
        ['model' => 'gemini-3.6-flash', 'provider' => 'google', 'model_ref' => 'gemini-3.6-flash', 'status' => 'active', 'prices' => [
            ['from' => self::LISTED_FROM, 'input' => 750_000, 'output' => 3_750_000, 'image' => 0],
            ['from' => self::GEMINI_FLASH_STANDARD_FROM, 'input' => 1_500_000, 'output' => 7_500_000, 'image' => 0],
        ]],
        ['model' => 'gemini-3.1-flash-image', 'provider' => 'google', 'model_ref' => 'gemini-3.1-flash-image', 'status' => 'active', 'prices' => [
            ['from' => self::LISTED_FROM, 'input' => 0, 'output' => 0, 'image' => 67_000],
        ]],
        ['model' => 'gpt-image-2', 'provider' => 'openai', 'model_ref' => 'gpt-image-2', 'status' => 'active', 'prices' => [
            ['from' => self::LISTED_FROM, 'input' => 0, 'output' => 0, 'image' => 53_000],
        ]],
    ];

    public function run(): void
    {
        DB::transaction(function (): void {
            $providers = [];
            foreach (self::PROVIDERS as $key => $provider) {
                $providers[$key] = $this->provider($provider);
            }

            $models = [];
            foreach (self::MODELS as $modelKey => $model) {
                $models[$modelKey] = $this->model($modelKey, $model);
            }

            foreach (self::CHANNELS as $channel) {
                $row = $this->channel($models[$channel['model']], $providers[$channel['provider']], $channel['model_ref'], $channel['status']);
                $this->prices($row, $channel['prices']);
            }
        });
    }

    /** @param  array{name: string, vendor: string, driver: string, status: string, data_region: string}  $provider */
    private function provider(array $provider): AiProvider
    {
        $existing = AiProvider::query()->where('vendor', $provider['vendor'])->where('driver', $provider['driver'])
            ->orderBy('id')->first();

        // org_ref is read from the first key the console adds; until then a neutral placeholder.
        return $existing ?? AiProvider::query()->create([...$provider, 'org_ref' => 'default']);
    }

    /** @param  array{display_name: string, lab: string, capabilities: list<string>, notes: string|null}  $model */
    private function model(string $modelKey, array $model): AiModel
    {
        return AiModel::query()->where('model_key', $modelKey)->first()
            ?? AiModel::query()->create([
                'model_key' => $modelKey,
                'display_name' => $model['display_name'],
                'lab' => $model['lab'],
                'capabilities' => AiModel::capabilitiesLiteral($model['capabilities']),
                'notes' => $model['notes'],
            ]);
    }

    private function channel(AiModel $model, AiProvider $provider, string $modelRef, string $status): AiModelChannel
    {
        return AiModelChannel::query()->where('model_id', $model->id)->where('provider_id', $provider->id)->orderBy('id')->first()
            ?? AiModelChannel::query()->create([
                'model_id' => $model->id, 'provider_id' => $provider->id, 'model_ref' => $modelRef, 'status' => $status,
            ]);
    }

    /** @param  list<array{from: string, input: int, output: int, image: int}>  $prices */
    private function prices(AiModelChannel $channel, array $prices): void
    {
        $ours = array_map(fn (array $price): int => Carbon::parse($price['from'])->getTimestamp(), $prices);
        $held = AiModelPrice::query()->where('channel_id', $channel->id)->get(['effective_from'])
            ->map(fn (AiModelPrice $price): int => $price->effective_from->getTimestamp())->all();

        if (array_diff($held, $ours) !== []) {
            return; // the console priced this channel: its rows win
        }

        foreach ($prices as $price) {
            if (in_array(Carbon::parse($price['from'])->getTimestamp(), $held, true)) {
                continue;
            }

            AiModelPrice::query()->create([
                'channel_id' => $channel->id,
                'input_micro_usd_per_mtok' => $price['input'],
                'output_micro_usd_per_mtok' => $price['output'],
                'image_micro_usd' => $price['image'],
                'effective_from' => $price['from'],
            ]);
        }
    }
}
