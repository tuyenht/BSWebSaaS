<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Models\AiTopupRequest;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What the platform's staff read of customers' requests for more AI words or images, on the console, across
 * every website. Every method asks AiTopupAccess first. No bigint id leaves here.
 *
 * `by` is whoever has the request: taken by them, or closed by them once it is closed. An empty name means an
 * account without one; null, nobody yet or an account that is gone.
 *
 * `others_open` is how many OTHER requests of the same customer for the same thing (words with words, images with
 * images) are open now, on this website or the customer's others: what was left when it was sent is the
 * customer's, shared by all its websites, so staff who add more for one request have it for the others too.
 *
 * `site_status` is sites.status (provisioning, active, suspended, paused, archived) and `customer_status` is
 * tenants.status (active, suspended), as stored; `site_trashed` and `customer_trashed` say that the website or
 * the customer is in the trash, whatever its status says.
 *
 * @phpstan-type AiTopupNamed array{ulid: string, name: string, status: string, trashed: bool}
 * @phpstan-type AiTopupRow array{ulid: string, code: string, customer: string, customer_ulid: string|null, customer_status: string, customer_trashed: bool, site: string, site_ulid: string|null, site_status: string, site_trashed: bool, asker: string|null, kind: AiTopupKind, message: string|null, left_when_sent: int|null, sent_at: CarbonImmutable, status: AiTopupStatus, by: string|null, taken_at: CarbonImmutable|null, closed_at: CarbonImmutable|null, result: string|null, others_open: int}
 */
final readonly class AiTopupDesk
{
    public const int PER_PAGE = 20;

    /** The closed requests are counted up to here: the list only grows. */
    public const int COUNTED = 1000;

    public function __construct(private AiTopupAccess $access) {}

    /**
     * One page, newest first. $after is the ulid of the last row already shown (`next` of the page before).
     * An unknown one, or text that is no ulid, gives an empty page.
     *
     * @return array{rows: list<AiTopupRow>, next: string|null}
     *
     * @throws AuthorizationException
     */
    public function page(User $staff, AiTopupFilter $filter = AiTopupFilter::Open, ?string $after = null): array
    {
        $this->access->authorize($staff);
        if ($after !== null) {
            $after = AiTopupRequest::key($after);
            if ($after === null) {
                return ['rows' => [], 'next' => null];
            }
        }

        $found = AiTopupRequest::query()
            ->with(['requester:id,name', 'handler:id,name'])
            ->when($filter === AiTopupFilter::Open, static fn (Builder $q): Builder => $q->whereRaw("status <> 'done'"))
            ->when($filter === AiTopupFilter::Done, static fn (Builder $q): Builder => $q->whereRaw("status = 'done'"))
            ->when($after !== null, static fn (Builder $q): Builder => $q->where('id', '<', AiTopupRequest::query()->select('id')->where('ulid', $after)))
            ->orderByDesc('id')
            ->limit(self::PER_PAGE + 1)
            ->get();
        $page = $found->take(self::PER_PAGE);
        $open = self::openOf($page);
        $sites = self::named('sites', $page, 'site_id');
        $customers = self::named('tenants', $page, 'tenant_id');
        $rows = array_values($page->map(static fn (AiTopupRequest $request): array => self::row($request, $sites[$request->site_id] ?? null, $customers[$request->tenant_id] ?? null, $open))->all());

        return ['rows' => $rows, 'next' => $found->count() > self::PER_PAGE ? $rows[self::PER_PAGE - 1]['ulid'] : null];
    }

    /**
     * How many requests wait for somebody (`new`), are open in all (`open`: `new` included) and are closed
     * (`done`, counted up to COUNTED).
     *
     * @return array{new: int, open: int, done: int}
     *
     * @throws AuthorizationException
     */
    public function counts(User $staff): array
    {
        $this->access->authorize($staff);

        $row = Cast::arr((array) DB::selectOne(<<<'SQL'
            select count(*) filter (where status = 'new') as fresh, count(*) as open,
                (select count(*) from (select 1 from ai_topup_requests where status = 'done' limit ?) d) as done
            from ai_topup_requests where status <> 'done'
            SQL, [self::COUNTED]));

        return ['new' => Cast::int($row['fresh'] ?? 0), 'open' => Cast::int($row['open'] ?? 0), 'done' => Cast::int($row['done'] ?? 0)];
    }

    /**
     * How many requests of each kind the customers of $page have open. One statement whatever the page holds; it
     * reads the open requests on their partial index: they are few, so the customer needs no index of its own.
     *
     * @param  Collection<int, AiTopupRequest>  $page
     * @return array<string, int> by openKey()
     */
    private static function openOf(Collection $page): array
    {
        $open = [];
        if ($page->isEmpty()) {
            return $open;
        }
        $counted = AiTopupRequest::query()->toBase()
            ->selectRaw('tenant_id, kind, count(*) as open')
            ->whereRaw("status <> 'done'")
            ->whereIn('tenant_id', $page->pluck('tenant_id')->unique()->values()->all())
            ->groupBy('tenant_id', 'kind')
            ->get();
        foreach ($counted as $row) {
            $row = Cast::arr((array) $row);
            $open[self::openKey(Cast::int($row['tenant_id'] ?? 0), Cast::string($row['kind'] ?? ''))] = Cast::int($row['open'] ?? 0);
        }

        return $open;
    }

    private static function openKey(int $tenantId, string $kind): string
    {
        return $tenantId.' '.$kind;
    }

    /**
     * The websites (`sites`) or the customers (`tenants`) the requests of $page name, those in the trash too: they
     * keep their name on the staff's list. One statement whatever the page holds.
     *
     * @param  'sites'|'tenants'  $table
     * @param  Collection<int, AiTopupRequest>  $page
     * @param  'site_id'|'tenant_id'  $key
     * @return array<int, AiTopupNamed> by id
     */
    private static function named(string $table, Collection $page, string $key): array
    {
        $named = [];
        if ($page->isEmpty()) {
            return $named;
        }
        $found = DB::table($table)
            ->whereIn('id', $page->pluck($key)->unique()->values()->all())
            ->get(['id', 'ulid', 'name', 'status', 'deleted_at']);
        foreach ($found as $row) {
            $row = Cast::arr((array) $row);
            $named[Cast::int($row['id'] ?? 0)] = [
                'ulid' => Cast::string($row['ulid'] ?? ''), 'name' => Cast::string($row['name'] ?? ''),
                'status' => Cast::string($row['status'] ?? ''), 'trashed' => ($row['deleted_at'] ?? null) !== null,
            ];
        }

        return $named;
    }

    /**
     * @param  AiTopupNamed|null  $site
     * @param  AiTopupNamed|null  $customer
     * @param  array<string, int>  $open  openOf() the page
     * @return AiTopupRow
     */
    private static function row(AiTopupRequest $request, ?array $site, ?array $customer, array $open): array
    {
        $sameOpen = $open[self::openKey($request->tenant_id, $request->kind->value)] ?? 0;

        return [
            'ulid' => $request->ulid, 'code' => $request->code,
            'customer' => $customer['name'] ?? '', 'customer_ulid' => $customer['ulid'] ?? null,
            'customer_status' => $customer['status'] ?? '', 'customer_trashed' => $customer['trashed'] ?? false,
            'site' => $site['name'] ?? '', 'site_ulid' => $site['ulid'] ?? null,
            'site_status' => $site['status'] ?? '', 'site_trashed' => $site['trashed'] ?? false,
            'asker' => $request->requester?->name,
            'kind' => $request->kind, 'message' => $request->message, 'left_when_sent' => $request->left_when_sent,
            'sent_at' => $request->created_at, 'status' => $request->status,
            'by' => $request->handler?->name, 'taken_at' => $request->handled_at, 'closed_at' => $request->closed_at,
            'result' => $request->result,
            // this one is among them while it is open; never below none if it was closed between the two reads
            'others_open' => max(0, $sameOpen - ($request->status === AiTopupStatus::Done ? 0 : 1)),
        ];
    }
}
