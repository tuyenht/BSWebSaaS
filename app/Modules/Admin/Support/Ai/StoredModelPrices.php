<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Shared\Ai\ModelPrice;
use App\Modules\Shared\Contracts\ModelPrices;
use App\Modules\Shared\Support\BoundedRead;
use App\Modules\Shared\Support\Cast;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * The AI models' channels and list prices from the platform console's catalog (`ai_model_channels` and the dated
 * `ai_model_prices`, platform tables: no website, readable inside a website's transaction).
 *
 * The rows of a call are those of its model's channels through the provider called, matched by its laravel/ai
 * driver as StoredAiKeys matches it, retired ones left out. There may be several (two accounts at one vendor, two
 * names of one model). A price counts only when all the channels a call can have gone through (candidates()), or every
 * channel of the model when that is not asked, have the same one in force; with no such channel the call has no price
 * here, whatever another provider's says, and nothing is reported. A column of 0
 * is a price nobody entered (the table's default): a row without its input or its output price prices no text. A price
 * that was entered and does not count is reported, once a request.
 * A stored key names its provider, so the call's channel is that provider's; the server configuration's key names
 * none, so it says whose the channel is only while the driver has one provider entered and that one has no address
 * of its own (channel()).
 *
 * One query for each provider and model asked, kept for one request or queued job (scoped): the whole dated list,
 * a row for each price change, so that calls made at different moments each find their own; a price and a channel
 * share it. The read runs in a transaction or savepoint of its own under a time limit; when it fails that is undone,
 * the failure is reported once and the model has no price and no channel here until the next request.
 */
final class StoredModelPrices implements ModelPrices
{
    /** A cost waits no longer than this for its price; shorter than PostgreSQL's deadlock_timeout (1 s). */
    private const int READ_MILLISECONDS = 500;

    /** 1,000 USD per million tokens: a price above it is a slip, and the cost of a large call would pass an integer. */
    private const int MOST = 1_000_000_000;

    /** @var array<string, array<string, list<array{id: int, owner: int, owners: int, address: bool, prices: list<array{from: CarbonImmutable, price: ModelPrice|null}>}>>> provider → model → each channel, its provider's row, how many providers the driver has (retired ones too: a call may have been made before), whether its provider has an address of its own, and its prices, newest first */
    private array $channels = [];

    /** @var array<string, true> */
    private array $told = [];

    public function __construct(private readonly BoundedRead $bounded) {}

    public function inForce(string $provider, string $model, CarbonInterface $at, ?array $among = null): ?ModelPrice
    {
        $rows = [];
        foreach ($this->channels($provider, $model) as $entered) {
            if ($among === null || in_array($entered['id'], $among, true)) {
                $rows[] = array_find($entered['prices'], static fn (array $row): bool => $row['from'] <= $at);
            }
        }
        $agreed = $rows[0]['price'] ?? null;
        foreach ($rows as $row) {
            $price = $row['price'] ?? null;
            if ($price === null || $agreed === null || ! $agreed->equals($price)) {
                if (array_filter($rows) !== []) {
                    $this->tell("{$provider} {$model}", new RuntimeException("AI model {$model} through {$provider}: the price entered in ai_model_prices is not used. Of the channels the call can have gone through (every one of the model when that is not asked) not all have the same one, an input or output price is missing, or a price is out of range."));
                }

                return null;
            }
        }

        return $agreed;
    }

    /**
     * The channels are those of now, without the retired ones. When one of a provider's two channels of a model is
     * retired between a call and its record, the record names the other, and has its price: the provider is right, the
     * cost only when both have the same price.
     */
    public function channel(string $provider, string $model, ?int $owner): ?int
    {
        $own = array_values(array_filter(
            $this->channels($provider, $model),
            static fn (array $channel): bool => $owner === null ? $channel['owners'] === 1 && ! $channel['address'] : $channel['owner'] === $owner,
        ));

        return count($own) === 1 ? $own[0]['id'] : null;
    }

    public function candidates(string $provider, string $model, ?int $owner): array
    {
        return array_column(array_filter(
            $this->channels($provider, $model),
            static fn (array $channel): bool => $owner === null ? ! $channel['address'] : $channel['owner'] === $owner,
        ), 'id');
    }

    /** @return list<array{id: int, owner: int, owners: int, address: bool, prices: list<array{from: CarbonImmutable, price: ModelPrice|null}>}> */
    private function channels(string $provider, string $model): array
    {
        return $this->channels[$provider][$model] ??= $this->read($provider, $model);
    }

    /** Reports what keeps a price from being used, each kind once a request. */
    private function tell(string $about, Throwable $e): void
    {
        if (! isset($this->told[$about])) {
            $this->told[$about] = true;
            report($e);
        }
    }

    /** @return list<array{id: int, owner: int, owners: int, address: bool, prices: list<array{from: CarbonImmutable, price: ModelPrice|null}>}> */
    private function read(string $provider, string $model): array
    {
        // a left join: a channel without a price is known to have none
        $rows = static fn (): Collection => DB::table('ai_model_channels as c')
            ->join('ai_models as m', 'm.id', '=', 'c.model_id')
            ->join('ai_providers as p', 'p.id', '=', 'c.provider_id')
            ->leftJoin('ai_model_prices as r', 'r.channel_id', '=', 'c.id')
            ->where('m.model_key', $model)->where('p.driver', $provider)
            ->where('c.status', '<>', 'retired')->where('p.status', '<>', 'retired')
            ->orderBy('c.id')->orderByDesc('r.effective_from')
            ->selectSub(DB::table('ai_providers as o')->whereColumn('o.driver', 'p.driver')->selectRaw('count(*)'), 'owners')
            ->addSelect(['c.id as channel', 'c.provider_id as owner', 'p.base_url as address', 'r.effective_from', 'r.input_micro_usd_per_mtok', 'r.output_micro_usd_per_mtok', 'r.cache_write_micro_usd_per_mtok', 'r.cache_read_micro_usd_per_mtok'])
            ->get();
        try {
            $read = DB::transactionLevel() > 0 ? $this->bounded->within($rows, self::READ_MILLISECONDS) : $this->bounded->run($rows, self::READ_MILLISECONDS);
            $channels = [];
            foreach ($read as $row) {
                $channel = Cast::int($row->channel);
                $channels[$channel] ??= ['id' => $channel, 'owner' => Cast::int($row->owner), 'owners' => Cast::int($row->owners), 'address' => $row->address !== null, 'prices' => []];
                if ($row->effective_from !== null) {
                    // the text carries its UTC offset
                    $channels[$channel]['prices'][] = ['from' => CarbonImmutable::parse(Cast::string($row->effective_from)), 'price' => self::price($row)];
                }
            }

            return array_values($channels);
        } catch (Throwable $e) {
            $this->tell('the read', $e);

            return [];
        }
    }

    private static function price(object $row): ?ModelPrice
    {
        $row = (array) $row;
        $of = static fn (string $kind): int => Cast::int($row[$kind.'_micro_usd_per_mtok'] ?? null);

        return min($of('input'), $of('output')) > 0 && max(array_map($of, ['input', 'output', 'cache_write', 'cache_read'])) <= self::MOST
            ? new ModelPrice($of('input'), $of('output'), $of('cache_write') ?: null, $of('cache_read') ?: null)
            : null;
    }
}
