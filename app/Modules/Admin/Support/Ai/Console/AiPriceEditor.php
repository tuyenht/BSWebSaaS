<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai\Console;

use App\Modules\Admin\Models\Ai\AiModelChannel;
use App\Modules\Admin\Models\Ai\AiModelPrice;
use App\Modules\Admin\Support\Ai\StoredModelPrices;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Adds a price to a model's channel from the console (callers authorize). The price table is append-only: a change
 * is a new row with the moment it begins, so what a call has cost stays as it was recorded. Amounts are whole
 * micro-USD. Each new price is audited.
 *
 * StoredModelPrices keeps what it read for one request or job only, so the next call finds the new row by itself.
 *
 * @phpstan-type Row array{from: string, state: 'now'|'next'|'old', price: array<string, int>}
 */
final readonly class AiPriceEditor
{
    /** Each kind of price → its column, in the order of the dialog. */
    public const array COLUMNS = [
        'in' => 'input_micro_usd_per_mtok',
        'out' => 'output_micro_usd_per_mtok',
        'image' => 'image_micro_usd',
        'search' => 'search_micro_usd',
        'write' => 'cache_write_micro_usd_per_mtok',
        'read' => 'cache_read_micro_usd_per_mtok',
    ];

    /** The prices of the prompt cache, which may be left unknown (stored as 0). */
    public const array CACHE = ['write', 'read'];

    /** A second price for a day begins this long after the one it corrects. */
    public const int CORRECTS_AFTER_SECONDS = 1;

    /** Of the prices to come, and of those that have begun, no more than this are listed. */
    private const int LISTED = 6;

    public function __construct(private SiteTime $time) {}

    /** A channel the console may price; 404 for any other. */
    public function find(string $ulid, bool $lock = false): AiModelChannel
    {
        $channel = AiModelChannel::query()->where('ulid', strtoupper($ulid))->where('status', '<>', 'retired')
            ->whereRelation('provider', 'status', '<>', 'retired')->whereRelation('model', 'status', '<>', 'retired')
            ->with(['provider:id,name', 'model:id,display_name,capabilities'])
            ->when($lock, fn ($query) => $query->lockForUpdate())->first();

        return $channel ?? abort(404);
    }

    /**
     * The channel's prices by date, the newest of those to come and of those that have begun. `old`: another price
     * has taken its place, also one of a day to come that was corrected.
     *
     * @return list<Row>
     */
    public function history(AiModelChannel $channel): array
    {
        $now = now();
        $rows = [];
        foreach (['<=', '>'] as $side) {
            $prices = AiModelPrice::query()->where('channel_id', $channel->id)->where('effective_from', $side, $now)
                ->orderByDesc('effective_from')->limit(self::LISTED)->get(['effective_from', ...array_values(self::COLUMNS)]);
            $after = null;
            $listed = [];
            foreach ($prices as $price) {
                $corrected = $after !== null && $price->effective_from->copy()->addSeconds(self::CORRECTS_AFTER_SECONDS)->gte($after);
                $listed[] = [
                    'from' => $price->effective_from->toIso8601String(),
                    'state' => match (true) {
                        $side === '<=' => $after === null ? 'now' : 'old',
                        default => $corrected ? 'old' : 'next',
                    },
                    'price' => self::amounts($price),
                ];
                $after = $price->effective_from;
            }
            array_push($rows, ...array_reverse($listed));
        }

        return $rows;
    }

    /**
     * The kinds of price the dialog asks for: what the channel is priced by today, else in the price to come. While it
     * has none, what the model can do says it.
     *
     * @param  list<Row>  $history
     * @return list<string> keys of COLUMNS, in its order
     */
    public function kinds(AiModelChannel $channel, array $history): array
    {
        $price = array_find($history, static fn (array $row): bool => $row['state'] === 'now')['price'] ?? [];
        if (array_filter($price) === []) {
            $price = array_find($history, static fn (array $row): bool => $row['state'] === 'next')['price'] ?? [];
        }
        $held = static fn (string ...$kinds): bool => array_any($kinds, static fn (string $kind): bool => ($price[self::COLUMNS[$kind]] ?? 0) > 0);
        [$tokens, $image, $search] = [$held('in', 'out'), $held('image'), $held('search')];
        if (! $tokens && ! $image && ! $search) {
            $can = $channel->model?->capabilities() ?? [];
            [$image, $search] = [in_array('image_gen', $can, true), in_array('web_search', $can, true)];
            $tokens = array_intersect(['text', 'text_long'], $can) !== [] || (! $image && ! $search);
        }

        return array_values(array_filter(array_keys(self::COLUMNS), static fn (string $kind): bool => match ($kind) {
            'image' => $image,
            'search' => $search,
            default => $tokens,
        }));
    }

    /**
     * An amount as it was typed, in whole micro-USD, or what is wrong with it: the end of a key `admin.aic.pr_wrong_…`.
     * A price of the prompt cache left empty is 0, the price nobody entered; a typed 0 is refused.
     */
    public static function amount(string $kind, string $typed): int|string
    {
        $cache = in_array($kind, self::CACHE, true);
        $typed = mb_trim($typed);
        if (preg_match('/\A1[.,]000\z/', $typed) === 1) {
            return 'two_ways'; // 1 or 1000, both a possible price
        }
        // above 1 no thousands are a possible price (StoredModelPrices::MOST), so `3,125` can be read one way only
        if (preg_match('/\A[1-9][0-9]{0,2}[.,][0-9]{3}\z/', $typed) === 1) {
            $typed .= '0';
        }
        $micro = AiMoney::micro($typed);

        return match (true) {
            $cache && $micro === null => 0,
            is_int($micro) && $micro > 0 && $micro <= StoredModelPrices::MOST => $micro,
            preg_match('/\A[0-9]+[.,][0-9]{7,}\z/', $typed) === 1 => 'digits',
            // of a prompt cache price that is too high the same is said as of any other
            $cache && preg_match('/\A[0-9]{4}/', $typed) !== 1 => 'cache',
            default => 'price',
        };
    }

    /** Whether a price may begin on $day: a date (YYYY-MM-DD), today or later where the console's dates are told. */
    public function mayBegin(string $day): bool
    {
        return preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $day, $parts) === 1
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
            && $day >= $this->time->now()->toDateString();
    }

    /**
     * Adds the price and returns the moment it begins; null when $day is over. A kind that is not in $amounts keeps
     * the price in force at that moment, so nothing the dialog did not ask for is lost.
     *
     * The channel's row is locked first, and the database takes a lock on it for each new price too: two prices for
     * one day are added one after the other, the second sees the first, and neither meets the unique moment of the other.
     *
     * @param  array<string, int>  $amounts  key of COLUMNS => micro-USD, 0 for a prompt cache price nobody knows
     */
    public function add(User $actor, string $ulid, string $day, array $amounts): ?CarbonImmutable
    {
        $meta = null;
        $from = DB::transaction(function () use ($actor, $ulid, $day, $amounts, &$meta): ?CarbonImmutable {
            $channel = $this->find($ulid, lock: true);
            // asked again: midnight may have passed since
            if (! $this->mayBegin($day)) {
                return null;
            }
            $from = $this->begins($channel, $day);
            $was = AiModelPrice::query()->inForce($channel->id, Carbon::instance($from))->first();
            $before = $was === null ? null : self::amounts($was);
            $price = [];
            foreach (self::COLUMNS as $kind => $column) {
                $price[$column] = $amounts[$kind] ?? $before[$column] ?? 0;
            }
            AiModelPrice::query()->create(['channel_id' => $channel->id, ...$price, 'effective_from' => $from, 'created_by' => $actor->id]);
            $meta = [
                'provider' => $channel->provider?->name, 'model' => $channel->model?->display_name, 'model_ref' => $channel->model_ref,
                'effective_from' => $from->toIso8601String(), 'price' => $price, 'price_before' => $before,
            ];

            return $from;
        });
        if ($meta !== null) {
            Audit::record('platform.ai_price.added', ['site_id' => null, 'actor_id' => $actor->id, 'meta' => $meta]);
        }

        return $from;
    }

    /**
     * The moment, in UTC, a price for $day begins: today from now on, a later day as it starts. A price for a day that
     * has one is a correction: where that one would begin later or at the same moment, it begins a second after it, so
     * that it is the one that counts from then on. In whole seconds, as the console asks for the price in force.
     */
    private function begins(AiModelChannel $channel, string $day): CarbonImmutable
    {
        $start = $this->time->toStorage($day);
        $from = $day === $this->time->now()->toDateString() ? $this->time->now()->startOfSecond()->utc() : $start;
        $last = AiModelPrice::query()->where('channel_id', $channel->id)
            ->where('effective_from', '>=', $from)->where('effective_from', '<', $this->time->toStorage($day.' 24:00:00'))->max('effective_from');

        return $last === null ? $from : CarbonImmutable::parse(Cast::string($last))->utc()->startOfSecond()->addSeconds(self::CORRECTS_AFTER_SECONDS);
    }

    /** @return array<string, int> column => micro-USD */
    private static function amounts(AiModelPrice $price): array
    {
        return array_map(static fn (string $column): int => Cast::int($price->getAttribute($column)), array_combine(self::COLUMNS, self::COLUMNS));
    }
}
