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
use Illuminate\Database\Eloquent\Builder;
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

    /** A price begins no later than this many years from today: a slip in the year could not be taken back. */
    private const int YEARS_AHEAD = 2;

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

    /** How many prices the channel has: none is ever changed or removed, so a new number is a new price. */
    public function count(AiModelChannel $channel): int
    {
        return AiModelPrice::query()->where('channel_id', $channel->id)->count();
    }

    /**
     * The channel's prices by date: the one in force after the newest it took the place of (`old`), then the nearest of
     * those to come. A price that was corrected before it began is on neither side: it counted for a second at most.
     *
     * @return list<Row>
     */
    public function history(AiModelChannel $channel): array
    {
        $now = now();
        $prices = fn (): Builder => AiModelPrice::query()->where('channel_id', $channel->id)
            ->select(['effective_from', ...array_values(self::COLUMNS)]);
        $rows = [];
        $inForce = AiModelPrice::query()->inForce($channel->id, $now)->first();
        if ($inForce !== null) {
            $rows[] = self::row($inForce, 'now');
            foreach ($prices()->where('effective_from', '<', $inForce->effective_from)->notCorrected()->orderByDesc('effective_from')->limit(self::LISTED - 1)->get() as $price) {
                array_unshift($rows, self::row($price, 'old'));
            }
        }
        foreach ($prices()->where('effective_from', '>', $now)->notCorrected()->orderBy('effective_from')->limit(self::LISTED)->get() as $price) {
            $rows[] = self::row($price, 'next');
        }

        return $rows;
    }

    /**
     * The kinds of price the dialog asks for: what the channel is priced by today, else in the price to come. While it
     * has none, what the model can do says it. One paid by its tokens is also asked for the images and searches it can
     * make: its vendor may begin to charge for them.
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
        $none = ! $tokens && ! $image && ! $search;
        if ($none || $tokens) {
            $can = $channel->model?->capabilities() ?? [];
            $image = $image || in_array('image_gen', $can, true);
            $search = $search || in_array('web_search', $can, true);
            $tokens = $tokens || array_intersect(['text', 'text_long'], $can) !== [] || (! $image && ! $search);
        }

        return array_values(array_filter(array_keys(self::COLUMNS), static fn (string $kind): bool => match ($kind) {
            'image' => $image,
            'search' => $search,
            default => $tokens,
        }));
    }

    /**
     * The amounts a new price for $day starts from: those that would count at the end of that day without it. Null while
     * there are none.
     *
     * @return array<string, int>|null column => micro-USD
     */
    public function before(AiModelChannel $channel, string $day): ?array
    {
        $price = AiModelPrice::query()->where('channel_id', $channel->id)
            ->where('effective_from', '<', $this->endOf($day))->orderByDesc('effective_from')->first();

        return $price === null ? null : self::amounts($price);
    }

    /**
     * Whether a kind of price may be left empty: the prompt cache's, which is then estimated, and an image's or a
     * search's of a model that is paid by its tokens, where the price that counts on $day has none, as not every vendor
     * charges for it.
     *
     * @param  list<string>  $kinds  what the dialog asks for
     * @param  list<Row>  $history
     * @param  string  $day  the day chosen; today while that is no day a price may begin on
     */
    public function mayBeEmpty(string $kind, array $kinds, array $history, string $day): bool
    {
        if (in_array($kind, self::CACHE, true)) {
            return true;
        }
        if (! in_array($kind, ['image', 'search'], true) || ! in_array('in', $kinds, true)) {
            return false;
        }
        $end = $this->endOf($this->mayBegin($day) ? $day : $this->time->now()->toDateString());
        $begun = array_filter($history, static fn (array $row): bool => CarbonImmutable::parse($row['from'])->lt($end));

        return (array_last($begun)['price'][self::COLUMNS[$kind]] ?? 0) === 0;
    }

    /**
     * An amount as it was typed, in whole micro-USD, or what is wrong with it: the end of a key `admin.aic.pr_wrong_…`.
     * One left empty where that may be is 0, the price nobody entered; a typed 0 is refused.
     *
     * @param  bool  $optional  mayBeEmpty()
     */
    public static function amount(string $kind, string $typed, bool $optional): int|string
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
            $optional && $micro === null => 0,
            is_int($micro) && $micro > 0 && $micro <= StoredModelPrices::MOST => $micro,
            preg_match('/\A[0-9]+[.,][0-9]{7,}\z/', $typed) === 1 => 'digits',
            // of a prompt cache price that is too high the same is said as of any other
            $cache && preg_match('/\A[0-9]{4}/', $typed) !== 1 => 'cache',
            $optional && ! $cache => 'optional',
            default => 'price',
        };
    }

    /** The last day a price may begin on. */
    public function lastDay(?CarbonImmutable $now = null): string
    {
        return ($now ?? $this->time->now())->addYearsNoOverflow(self::YEARS_AHEAD)->toDateString();
    }

    /** Whether a price may begin on $day: a date (YYYY-MM-DD) from today to lastDay(), where the console's dates are told. */
    public function mayBegin(string $day, ?CarbonImmutable $now = null): bool
    {
        $now ??= $this->time->now();

        return preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $day, $parts) === 1
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
            && $day >= $now->toDateString() && $day <= $this->lastDay($now);
    }

    /**
     * Adds the price and returns the moment it begins; null when $day is over or has no moment left. A kind that is
     * not in $amounts keeps the price in force at that moment, so nothing the dialog did not ask for is lost.
     *
     * The channel's row is locked first, and the database takes a lock on it for each new price too: two prices for
     * one day are added one after the other, the second sees the first, and neither meets the unique moment of the other.
     *
     * @param  array<string, int>  $amounts  key of COLUMNS => micro-USD, 0 for a prompt cache price nobody knows
     * @param  int  $known  count() as the person read the prices: theirs may rest on one that no longer counts
     *
     * @throws AiPricesChanged when there is another price since
     */
    public function add(User $actor, string $ulid, string $day, array $amounts, int $known): ?CarbonImmutable
    {
        $meta = null;
        $from = DB::transaction(function () use ($actor, $ulid, $day, $amounts, $known, &$meta): ?CarbonImmutable {
            $channel = $this->find($ulid, lock: true);
            if ($this->count($channel) !== $known) {
                throw new AiPricesChanged;
            }
            // asked again: midnight may have passed since. One clock for all that follows, for the same reason
            $now = $this->time->now();
            $from = $this->mayBegin($day, $now) ? $this->begins($channel, $day, $now) : null;
            if ($from === null) {
                return null;
            }
            $was = AiModelPrice::query()->inForce($channel->id, Carbon::instance($from))->first();
            $before = $was === null ? null : self::amounts($was);
            $price = [];
            foreach (self::COLUMNS as $kind => $column) {
                $price[$column] = $amounts[$kind] ?? $before[$column] ?? 0;
            }
            AiModelPrice::query()->create(['channel_id' => $channel->id, ...$price, 'effective_from' => $from, 'created_by' => $actor->id]);
            $meta = [
                // what the log names as the thing changed; the amounts are kept with the entry
                'name' => $channel->model?->display_name.' · '.$channel->provider?->name,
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

    /** The moment the nearest price to come after $from begins, or null: from then on it takes the place of this one. */
    public function nextAfter(string $ulid, CarbonImmutable $from): ?CarbonImmutable
    {
        return AiModelPrice::query()->where('channel_id', $this->find($ulid)->id)->where('effective_from', '>', $from)->notCorrected()
            ->orderBy('effective_from')->first(['effective_from'])?->effective_from->toImmutable();
    }

    /**
     * The moment, in UTC, a price for $day begins: today from now on, a later day as it starts. A price for a day that
     * has one is a correction: where that one would begin later or at the same moment, it begins a second after it, so
     * that it is the one that counts from then on. In whole seconds, as the console asks for the price in force. Null
     * when that would be the next day, which may have a price of its own.
     */
    private function begins(AiModelChannel $channel, string $day, CarbonImmutable $now): ?CarbonImmutable
    {
        $end = $this->endOf($day);
        $start = $this->time->toStorage($day);
        $from = $day === $now->toDateString() ? $now->startOfSecond()->utc() : $start;
        $last = AiModelPrice::query()->where('channel_id', $channel->id)
            ->where('effective_from', '>=', $from)->where('effective_from', '<', $end)->max('effective_from');
        if ($last !== null) {
            $from = CarbonImmutable::parse(Cast::string($last))->utc()->startOfSecond()->addSeconds(AiModelPrice::CORRECTS_AFTER_SECONDS);
        }

        return $from->lt($end) ? $from : null;
    }

    /** The moment $day is over, in UTC. */
    private function endOf(string $day): CarbonImmutable
    {
        return $this->time->toStorage($day.' 24:00:00');
    }

    /**
     * @param  'now'|'next'|'old'  $state
     * @return Row
     */
    private static function row(AiModelPrice $price, string $state): array
    {
        return ['from' => $price->effective_from->toIso8601String(), 'state' => $state, 'price' => self::amounts($price)];
    }

    /** @return array<string, int> column => micro-USD */
    private static function amounts(AiModelPrice $price): array
    {
        return array_map(static fn (string $column): int => Cast::int($price->getAttribute($column)), array_combine(self::COLUMNS, self::COLUMNS));
    }
}
