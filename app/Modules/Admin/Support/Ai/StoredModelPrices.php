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
use Throwable;

/**
 * The AI models' list prices from the platform console's dated table (`ai_model_prices`, a platform table: no
 * website, readable inside a website's transaction).
 *
 * The rows of a call are those of its model's channels through the provider called, matched by its laravel/ai
 * driver as StoredAiKeys matches it, retired ones left out. There may be several (two accounts at one vendor, two
 * names of one model), and a call does not say which was its own: their price counts only when all of them have
 * the same one in force. A column of 0 is a price nobody entered (the table's default): a row without its input
 * or its output price prices no text.
 *
 * One query for each provider and model asked, kept for one request or queued job (scoped): the whole dated list,
 * a row for each price change, so that calls made at different moments each find their own. The read runs in a
 * transaction or savepoint of its own under a time limit; when it fails that is undone, the failure is reported
 * once and the model has no price here until the next request.
 */
final class StoredModelPrices implements ModelPrices
{
    /** A cost waits no longer than this for its price; shorter than PostgreSQL's deadlock_timeout (1 s). */
    private const int READ_MILLISECONDS = 500;

    /** @var array<string, array<string, list<list<array{from: CarbonImmutable, price: ModelPrice|null}>>>> provider → model → each channel's prices, newest first */
    private array $channels = [];

    private bool $reported = false;

    public function __construct(private readonly BoundedRead $bounded) {}

    public function inForce(string $provider, string $model, CarbonInterface $at): ?ModelPrice
    {
        $agreed = null;
        foreach ($this->channels[$provider][$model] ??= $this->read($provider, $model) as $dated) {
            $price = self::newest($dated, $at);
            if ($price === null || ($agreed !== null && ! $agreed->equals($price))) {
                return null;
            }
            $agreed = $price;
        }

        return $agreed;
    }

    /** @param  list<array{from: CarbonImmutable, price: ModelPrice|null}>  $dated  newest first */
    private static function newest(array $dated, CarbonInterface $at): ?ModelPrice
    {
        foreach ($dated as ['from' => $from, 'price' => $price]) {
            if ($from <= $at) {
                return $price;
            }
        }

        return null;
    }

    /** @return list<list<array{from: CarbonImmutable, price: ModelPrice|null}>> */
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
            ->get(['c.id as channel', 'r.effective_from', 'r.input_micro_usd_per_mtok', 'r.output_micro_usd_per_mtok', 'r.cache_write_micro_usd_per_mtok', 'r.cache_read_micro_usd_per_mtok']);
        try {
            $read = DB::transactionLevel() > 0 ? $this->bounded->within($rows, self::READ_MILLISECONDS) : $this->bounded->run($rows, self::READ_MILLISECONDS);
        } catch (Throwable $e) {
            if (! $this->reported) {
                $this->reported = true;
                report($e);
            }

            return [];
        }

        $channels = [];
        foreach ($read as $row) {
            $channel = Cast::int($row->channel);
            $channels[$channel] ??= [];
            if ($row->effective_from !== null) {
                // the text carries its UTC offset
                $channels[$channel][] = ['from' => CarbonImmutable::parse(Cast::string($row->effective_from)), 'price' => self::price($row)];
            }
        }

        return array_values($channels);
    }

    private static function price(object $row): ?ModelPrice
    {
        $row = (array) $row;
        $of = static fn (string $kind): int => Cast::int($row[$kind.'_micro_usd_per_mtok'] ?? null);

        return $of('input') > 0 && $of('output') > 0
            ? new ModelPrice($of('input'), $of('output'), $of('cache_write') ?: null, $of('cache_read') ?: null)
            : null;
    }
}
