<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Models\AiTopupRequest;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What the platform's staff read of customers' requests for more AI words or images, on the console, across
 * every website. Every method asks AiTopupAccess first. No bigint id leaves here.
 *
 * `by` is whoever has the request: taken by them, or closed by them once it is closed. An empty name means an
 * account without one; null, nobody yet or an account that is gone.
 *
 * @phpstan-type AiTopupRow array{ulid: string, code: string, customer: string, customer_ulid: string|null, site: string, site_ulid: string|null, asker: string|null, kind: AiTopupKind, message: string|null, left_when_sent: int|null, sent_at: CarbonImmutable, status: AiTopupStatus, by: string|null, taken_at: CarbonImmutable|null, closed_at: CarbonImmutable|null, result: string|null}
 */
final readonly class AiTopupDesk
{
    public const int PER_PAGE = 20;

    /** The closed requests are counted up to here: the list only grows. */
    public const int COUNTED = 1000;

    public function __construct(private AiTopupAccess $access) {}

    /**
     * One page, newest first. $after is the ulid of the last row already shown (`next` of the page before).
     * An unknown one gives an empty page.
     *
     * @return array{rows: list<AiTopupRow>, next: string|null}
     *
     * @throws AuthorizationException
     */
    public function page(User $staff, AiTopupFilter $filter = AiTopupFilter::Open, ?string $after = null): array
    {
        $this->access->authorize($staff);

        $found = AiTopupRequest::query()
            ->with(['site:id,ulid,name', 'tenant:id,ulid,name', 'requester:id,name', 'handler:id,name'])
            ->when($filter === AiTopupFilter::Open, static fn (Builder $q): Builder => $q->whereRaw("status <> 'done'"))
            ->when($filter === AiTopupFilter::Done, static fn (Builder $q): Builder => $q->whereRaw("status = 'done'"))
            ->when($after !== null, static fn (Builder $q): Builder => $q->where('id', '<', AiTopupRequest::query()->select('id')->where('ulid', $after)))
            ->orderByDesc('id')
            ->limit(self::PER_PAGE + 1)
            ->get();
        $rows = array_values($found->take(self::PER_PAGE)->map(self::row(...))->all());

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

    /** @return AiTopupRow */
    private static function row(AiTopupRequest $request): array
    {
        return [
            'ulid' => $request->ulid, 'code' => $request->code,
            'customer' => Cast::string($request->tenant?->name), 'customer_ulid' => $request->tenant?->ulid,
            'site' => Cast::string($request->site?->name), 'site_ulid' => $request->site?->ulid,
            'asker' => $request->requester?->name,
            'kind' => $request->kind, 'message' => $request->message, 'left_when_sent' => $request->left_when_sent,
            'sent_at' => $request->created_at, 'status' => $request->status,
            'by' => $request->handler?->name, 'taken_at' => $request->handled_at, 'closed_at' => $request->closed_at,
            'result' => $request->result,
        ];
    }
}
