<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Billing\Models\AiTopupRequest;
use App\Modules\Billing\Support\AiTopupAccess;
use App\Modules\Billing\Support\AiTopupStatus;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Support\Cast;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * «Nhận xử lý»: a member of staff takes a new request for more AI words or images. One UPDATE that finds the
 * request only while it is new: of two people at once, one takes it and the other hears who did.
 */
final readonly class TakeAiTopupRequest
{
    /** The audit code (AuditCatalog). */
    public const string AUDIT = 'billing.ai_topup.taken';

    public function __construct(private AiTopupAccess $access, private SupportSession $support) {}

    /**
     * `done` says whether $staff has the request now by this call; `say` is the sentence for them, in the
     * language of the page.
     *
     * @return array{done: bool, say: string}
     *
     * @throws AuthorizationException without platform.ai.requests, or in a support session
     */
    public function handle(User $staff, string $ulid): array
    {
        $this->support->forbid();
        $this->access->authorize($staff);
        $ulid = AiTopupRequest::key($ulid);
        if ($ulid === null) {
            return ['done' => false, 'say' => self::whyNot($staff, null)];
        }

        return DB::transaction(function () use ($staff, $ulid): array {
            $row = DB::selectOne(<<<'SQL'
                update ai_topup_requests set status = 'in_progress', handled_by = ?, handled_at = now(), updated_at = now()
                where ulid = ? and status = 'new'
                returning code, kind, site_id
                SQL, [Cast::int($staff->getKey()), $ulid]);
            if (! $row instanceof stdClass) {
                return ['done' => false, 'say' => self::whyNot($staff, $ulid)];
            }

            Audit::recordOrFail(self::AUDIT, [
                'site_id' => Cast::int($row->site_id),
                'actor_id' => Cast::int($staff->getKey()),
                'actor_label' => $staff->email,
                'meta' => ['request' => $ulid, 'code' => Cast::string($row->code), 'kind' => Cast::string($row->kind)],
            ]);

            return ['done' => true, 'say' => Cast::string(__('billing.ai_topup.taken', ['code' => Cast::string($row->code)]))];
        });
    }

    /**
     * Why request $ulid (as AiTopupRequest::key() gives it) cannot be taken or closed by $staff: gone, closed, or
     * somebody's already. The caller has asked for the right.
     */
    public static function whyNot(User $staff, ?string $ulid): string
    {
        $request = $ulid === null ? null : AiTopupRequest::query()->with('handler:id,name')->where('ulid', $ulid)->first(['id', 'code', 'status', 'handled_by']);
        if ($request === null) {
            return Cast::string(__('billing.ai_topup.not_found'));
        }
        $name = trim(Cast::string($request->handler?->name));
        $facts = ['code' => $request->code, 'name' => $name === '' ? Cast::string(__('billing.ai_topup.someone')) : $name];

        return Cast::string(__(match (true) {
            $request->status === AiTopupStatus::Done => 'billing.ai_topup.already_closed',
            $request->handled_by === $staff->getKey() => 'billing.ai_topup.already_yours',
            default => 'billing.ai_topup.already_taken',
        }, $facts));
    }
}
