<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Models\AiTopupRequest;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\RoleLabel;
use App\Modules\Shared\Support\Cast;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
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
 * `other` names the newest of them, with its website.
 *
 * `address` is the website's main name, else its first; null when it has none. `asker_role` and `by_role` are the
 * highest role the asker holds on the website and the handler on the platform, as shown; null when they hold none.
 *
 * `site_status` is sites.status (provisioning, active, suspended, paused, archived) and `customer_status` is
 * tenants.status (active, suspended), as stored; `site_trashed` and `customer_trashed` say that the website or
 * the customer is in the trash, whatever its status says.
 *
 * @phpstan-type AiTopupNamed array{ulid: string, name: string, status: string, trashed: bool, address: string|null}
 * @phpstan-type AiTopupOpen array{id: int, code: string, site_id: int, count: int}
 * @phpstan-type AiTopupRow array{ulid: string, code: string, customer: string, customer_ulid: string|null, customer_status: string, customer_trashed: bool, site: string, site_ulid: string|null, site_status: string, site_trashed: bool, address: string|null, asker: string|null, asker_role: string|null, kind: AiTopupKind, message: string|null, left_when_sent: int|null, sent_at: CarbonImmutable, status: AiTopupStatus, by: string|null, by_ulid: string|null, by_role: string|null, taken_at: CarbonImmutable|null, closed_at: CarbonImmutable|null, result: string|null, others_open: int, other: array{code: string, site: string}|null}
 */
final readonly class AiTopupDesk
{
    public const int PER_PAGE = 20;

    /** The closed requests are counted up to here: the list only grows. */
    public const int COUNTED = 1000;

    private const array PEOPLE = ['requester:id,name', 'handler:id,ulid,name'];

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
            ->with(self::PEOPLE)
            ->when($filter === AiTopupFilter::Open, static fn (Builder $q): Builder => $q->whereRaw("status <> 'done'"))
            ->when($filter === AiTopupFilter::Done, static fn (Builder $q): Builder => $q->whereRaw("status = 'done'"))
            ->when($after !== null, static fn (Builder $q): Builder => $q->where('id', '<', AiTopupRequest::query()->select('id')->where('ulid', $after)))
            ->orderByDesc('id')
            ->limit(self::PER_PAGE + 1)
            ->get();
        $page = $found->take(self::PER_PAGE);
        $rows = self::rows($page);

        return ['rows' => $rows, 'next' => $found->count() > self::PER_PAGE ? $rows[self::PER_PAGE - 1]['ulid'] : null];
    }

    /**
     * The requests $ulids names, as they are now, newest first: the ones a screen shows already. Those that are
     * gone, and text that is no ulid, are left out.
     *
     * @param  list<string>  $ulids
     * @return list<AiTopupRow>
     *
     * @throws AuthorizationException
     */
    public function named(User $staff, array $ulids): array
    {
        $this->access->authorize($staff);
        $keys = array_values(array_filter(array_map(AiTopupRequest::key(...), $ulids), is_string(...)));

        return $keys === [] ? [] : self::rows(AiTopupRequest::query()->with(self::PEOPLE)->whereIn('ulid', $keys)->orderByDesc('id')->get());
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
     * The requests of $page as the staff read them, in a fixed number of statements whatever it holds.
     *
     * @param  Collection<int, AiTopupRequest>  $page
     * @return list<AiTopupRow>
     */
    private static function rows(Collection $page): array
    {
        if ($page->isEmpty()) {
            return [];
        }
        $open = self::openOf($page);
        $sites = self::records('sites', [...array_values($page->map(static fn (AiTopupRequest $request): int => $request->site_id)->all()), ...array_column(array_merge(...array_values($open)), 'site_id')]);
        $customers = self::records('tenants', array_values($page->map(static fn (AiTopupRequest $request): int => $request->tenant_id)->all()));
        $roles = self::rolesOf($page);

        return array_values($page->map(static fn (AiTopupRequest $request): array => self::row($request, $sites, $customers[$request->tenant_id] ?? null, $open, $roles))->all());
    }

    /**
     * The open requests of the customers of $page, by openKey(): the two newest of each kind (one of them is
     * another than the row's own) and how many there are. One statement whatever the page holds; it reads the
     * open requests on their partial index: they are few, so the customer needs no index of its own.
     *
     * @param  Collection<int, AiTopupRequest>  $page
     * @return array<string, list<AiTopupOpen>>
     */
    private static function openOf(Collection $page): array
    {
        $ranked = AiTopupRequest::query()->toBase()
            ->selectRaw('id, tenant_id, kind, code, site_id, count(*) over (partition by tenant_id, kind) as open, row_number() over (partition by tenant_id, kind order by id desc) as nth')
            ->whereRaw("status <> 'done'")
            ->whereIn('tenant_id', $page->pluck('tenant_id')->unique()->values()->all());
        $open = [];
        foreach (DB::query()->fromSub($ranked, 'ranked')->where('nth', '<=', 2)->orderBy('nth')->get() as $row) {
            $row = Cast::arr((array) $row);
            $open[self::openKey(Cast::int($row['tenant_id'] ?? 0), Cast::string($row['kind'] ?? ''))][] = [
                'id' => Cast::int($row['id'] ?? 0), 'code' => Cast::string($row['code'] ?? ''),
                'site_id' => Cast::int($row['site_id'] ?? 0), 'count' => Cast::int($row['open'] ?? 0),
            ];
        }

        return $open;
    }

    /**
     * The highest role each asker holds on the website they asked for, and each handler on the platform, by
     * roleKey(), as shown. One statement whatever the page holds.
     *
     * @param  Collection<int, AiTopupRequest>  $page
     * @return array<string, string>
     */
    private static function rolesOf(Collection $page): array
    {
        $held = DB::table('model_has_roles as held')
            ->join('roles', 'roles.id', '=', 'held.role_id')
            ->whereNull('roles.deleted_at')
            ->where('held.model_type', User::class)
            ->where(static fn (QueryBuilder $q): QueryBuilder => $q
                ->where(static fn (QueryBuilder $asker): QueryBuilder => $asker
                    ->whereIn('held.model_id', $page->pluck('requested_by')->filter()->unique()->values()->all())
                    ->whereIn('held.site_id', $page->pluck('site_id')->unique()->values()->all()))
                ->orWhere(static fn (QueryBuilder $handler): QueryBuilder => $handler
                    ->whereIn('held.model_id', $page->pluck('handled_by')->filter()->unique()->values()->all())
                    ->where('held.site_id', PermissionRegistry::PLATFORM_TEAM_ID)))
            ->orderByDesc('roles.level')
            ->get(['held.model_id', 'held.site_id', 'roles.name', 'roles.is_system']);
        $roles = [];
        foreach ($held as $row) {
            $row = Cast::arr((array) $row);
            $roles[self::roleKey(Cast::int($row['model_id'] ?? 0), Cast::int($row['site_id'] ?? 0))] ??= RoleLabel::forName(Cast::string($row['name'] ?? ''), (bool) ($row['is_system'] ?? false));
        }

        return $roles;
    }

    private static function roleKey(?int $userId, int $siteId): string
    {
        return $userId.' '.$siteId;
    }

    private static function openKey(int $tenantId, string $kind): string
    {
        return $tenantId.' '.$kind;
    }

    /**
     * The websites (`sites`) or the customers (`tenants`) with these ids, those in the trash too: they keep their
     * name on the staff's list. One statement whatever the page holds.
     *
     * @param  'sites'|'tenants'  $table
     * @param  list<int>  $ids
     * @return array<int, AiTopupNamed> by id
     */
    private static function records(string $table, array $ids): array
    {
        $found = DB::table($table)
            ->whereIn('id', array_values(array_unique($ids)))
            ->select(['id', 'ulid', 'name', 'status', 'deleted_at'])
            ->when($table === 'sites', static fn (QueryBuilder $q): QueryBuilder => $q->addSelect(['address' => DB::table('domains')
                ->select('hostname')->whereColumn('domains.site_id', 'sites.id')->orderByDesc('is_primary')->orderBy('id')->limit(1)]))
            ->get();
        $named = [];
        foreach ($found as $row) {
            $row = Cast::arr((array) $row);
            $named[Cast::int($row['id'] ?? 0)] = [
                'ulid' => Cast::string($row['ulid'] ?? ''), 'name' => Cast::string($row['name'] ?? ''),
                'status' => Cast::string($row['status'] ?? ''), 'trashed' => ($row['deleted_at'] ?? null) !== null,
                'address' => is_string($row['address'] ?? null) ? $row['address'] : null,
            ];
        }

        return $named;
    }

    /**
     * @param  array<int, AiTopupNamed>  $sites
     * @param  AiTopupNamed|null  $customer
     * @param  array<string, list<AiTopupOpen>>  $open  openOf() the page
     * @param  array<string, string>  $roles  rolesOf() the page
     * @return AiTopupRow
     */
    private static function row(AiTopupRequest $request, array $sites, ?array $customer, array $open, array $roles): array
    {
        $site = $sites[$request->site_id] ?? null;
        $sameOpen = $open[self::openKey($request->tenant_id, $request->kind->value)] ?? [];
        $other = array_values(array_filter($sameOpen, static fn (array $of): bool => $of['id'] !== $request->id))[0] ?? null;
        $otherSite = $other === null ? null : $sites[$other['site_id']] ?? null;

        return [
            'ulid' => $request->ulid, 'code' => $request->code,
            'customer' => $customer['name'] ?? '', 'customer_ulid' => $customer['ulid'] ?? null,
            'customer_status' => $customer['status'] ?? '', 'customer_trashed' => $customer['trashed'] ?? false,
            'site' => $site['name'] ?? '', 'site_ulid' => $site['ulid'] ?? null,
            'site_status' => $site['status'] ?? '', 'site_trashed' => $site['trashed'] ?? false,
            'address' => $site['address'] ?? null,
            'asker' => $request->requester?->name, 'asker_role' => $roles[self::roleKey($request->requested_by, $request->site_id)] ?? null,
            'kind' => $request->kind, 'message' => $request->message, 'left_when_sent' => $request->left_when_sent,
            'sent_at' => $request->created_at, 'status' => $request->status,
            'by' => $request->handler?->name, 'by_ulid' => $request->handler?->ulid,
            'by_role' => $roles[self::roleKey($request->handled_by, PermissionRegistry::PLATFORM_TEAM_ID)] ?? null,
            'taken_at' => $request->handled_at, 'closed_at' => $request->closed_at,
            'result' => $request->result,
            // this one is among them while it is open; never below none if it was closed between the two reads
            'others_open' => max(0, ($sameOpen[0]['count'] ?? 0) - ($request->status === AiTopupStatus::Done ? 0 : 1)),
            'other' => $other === null ? null : ['code' => $other['code'], 'site' => $otherSite['address'] ?? $otherSite['name'] ?? ''],
        ];
    }
}
