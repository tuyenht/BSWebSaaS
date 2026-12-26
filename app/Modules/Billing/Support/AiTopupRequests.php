<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Actions\RequestAiTopup;
use App\Modules\Billing\Models\AiTopupRequest;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\MembershipLock;
use App\Modules\Tenancy\Context\CurrentSite;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\PermissionRegistrar;

/**
 * The customer's side of the requests for more AI words or images: the CURRENT website's own, and no other
 * way in. The table has no row-level security, so the website is taken from the context here and never from
 * a caller; with no website in context every method throws. A request holds what the member wrote and what the
 * staff answered, so every reader here asks authorize() first. What the staff keep for themselves (who handles
 * it, what was left when it was sent) is not given, nor any bigint id. `own` says that the reader sent it;
 * `asker` is the name of the member who did, null once their account is gone.
 *
 * @phpstan-type OwnAiTopup array{ulid: string, code: string, kind: AiTopupKind, status: AiTopupStatus, message: string|null, result: string|null, sent_at: CarbonImmutable, closed_at: CarbonImmutable|null, own: bool, asker: string|null}
 */
final readonly class AiTopupRequests
{
    /** The most recent() gives. */
    public const int MOST = 20;

    /** The columns view() needs. */
    public const array COLUMNS = ['id', 'ulid', 'code', 'kind', 'status', 'message', 'result', 'requested_by', 'created_at', 'closed_at'];

    public function __construct(
        private CurrentSite $site,
        private PermissionRegistrar $registrar,
        private MembershipLock $lock,
    ) {}

    /**
     * May $member read and send this website's requests? The website's own people who may open «Gói & mức dùng»
     * there and handle its billing (CustomerBillingPolicy), for more words are paid for; not platform staff without
     * a role on the website, whom the gate may let through (a super admin passes every one).
     *
     * @throws AuthorizationException
     */
    public function authorize(User $member): void
    {
        // roles are read for the permission team, which must be this website
        if ($this->registrar->getPermissionsTeamId() !== $this->site->id()
            || $this->lock->outsideStaff($member, $this->site->id())) {
            throw new AuthorizationException;
        }
        $gate = Gate::forUser($member);
        $gate->authorize(RequestAiTopup::PERMISSION);
        $gate->authorize('view', CustomerBilling::class);
    }

    /**
     * This website's request of $kind that is not closed yet, or null when it may send one.
     *
     * @return OwnAiTopup|null
     *
     * @throws AuthorizationException
     */
    public function open(User $member, AiTopupKind $kind): ?array
    {
        $this->authorize($member);
        $request = $this->own()->where('kind', $kind->value)->whereRaw("status <> 'done'")->first();

        return $request === null ? null : self::view($request, $member);
    }

    /**
     * This website's latest requests, newest first.
     *
     * @return list<OwnAiTopup>
     *
     * @throws AuthorizationException
     */
    public function recent(User $member, int $limit = 5): array
    {
        $this->authorize($member);

        return array_values($this->own()->orderByDesc('id')->limit(max(1, min($limit, self::MOST)))->get()->map(static fn (AiTopupRequest $request): array => self::view($request, $member))->all());
    }

    /** @return Builder<AiTopupRequest> */
    private function own(): Builder
    {
        return AiTopupRequest::query()
            ->select(self::COLUMNS)->with('requester:id,name')
            ->where('site_id', $this->site->id());
    }

    /** @return OwnAiTopup a request already read (COLUMNS), as $reader of its website may see it */
    public static function view(AiTopupRequest $request, User $reader): array
    {
        return [
            'ulid' => $request->ulid, 'code' => $request->code, 'kind' => $request->kind, 'status' => $request->status,
            'message' => $request->message, 'result' => $request->result,
            'sent_at' => $request->created_at, 'closed_at' => $request->closed_at,
            'own' => $request->requested_by === $reader->getKey(), 'asker' => $request->requester?->name,
        ];
    }
}
