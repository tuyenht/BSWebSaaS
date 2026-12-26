<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Support;

use App\Modules\Shared\Support\Cast;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * The live websites of one customer, whose look a further website of the same customer may start with: neither
 * in the trash nor stopped by staff, and past their setup. The one rule for the list the owner picks from, the
 * press and the job, so what is offered is what is taken. `sites` is platform-wide (no row security), so the
 * customer is a condition of every query here. Who may see the names is the caller's to ask.
 */
final class CustomerWebsites
{
    private const array LIVE = ['active', 'paused'];

    /**
     * The live websites of the customer website $of belongs to, by name: $limit at most, $of always among them
     * when it is live.
     *
     * @return list<array{ulid: string, name: string}>
     */
    public static function of(int $of, int $limit): array
    {
        $first = self::live()->where('tenant_id', static fn (Builder $query): Builder => $query->from('sites')->where('id', $of)->select('tenant_id'))
            ->orderByRaw('(id = ?) desc', [$of])->orderBy('name')->orderBy('id')->limit($limit)->select(['id', 'ulid', 'name']);

        return array_values(DB::query()->fromSub($first, 's')->orderBy('name')->orderBy('id')->get(['ulid', 'name'])
            ->map(static fn (stdClass $row): array => ['ulid' => Cast::string($row->ulid), 'name' => Cast::string($row->name)])->all());
    }

    /**
     * Website $ulid while it is a live one of customer $customerId; null for any other.
     *
     * @return array{id: int, name: string}|null
     */
    public static function find(int $customerId, string $ulid): ?array
    {
        $row = self::live()->where('ulid', $ulid)->where('tenant_id', $customerId)->first(['id', 'name']);

        return $row instanceof stdClass ? ['id' => Cast::int($row->id), 'name' => Cast::string($row->name)] : null;
    }

    private static function live(): Builder
    {
        return DB::table('sites')->whereNull('deleted_at')->whereIn('status', self::LIVE);
    }
}
