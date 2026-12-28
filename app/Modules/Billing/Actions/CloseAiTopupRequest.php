<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Billing\Events\AiTopupClosed;
use App\Modules\Billing\Models\AiTopupRequest;
use App\Modules\Billing\Support\AiTopupAccess;
use App\Modules\Billing\Support\AiTopupKind;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Support\Cast;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/**
 * «Đóng yêu cầu»: a member of staff closes a request for more AI words or images, new or taken by anyone, with
 * one line of result that the asker is told once it is committed (AiTopupClosed). One UPDATE that finds the
 * request only while it is open: closed once, for good. Whoever closes it is its handler from then on; one
 * closed without being taken is handled from that moment.
 *
 * The log keeps who and which request, never the line itself.
 */
final readonly class CloseAiTopupRequest
{
    /** The audit code (AuditCatalog). */
    public const string AUDIT = 'billing.ai_topup.closed';

    public const int RESULT_MAX = 300;

    public function __construct(private AiTopupAccess $access, private SupportSession $support) {}

    /**
     * `done` says whether this call closed it; `say` is the sentence for the staff, in the language of the page.
     *
     * @return array{done: bool, say: string}
     *
     * @throws AuthorizationException without platform.ai.requests, or in a support session
     */
    public function handle(User $staff, string $ulid, string $result): array
    {
        $this->support->forbid();
        $this->access->authorize($staff);

        // one line: line ends, control characters and those that turn the reading direction round read as spaces
        $result = Str::squish((string) preg_replace('/[\p{Cc}\x{2028}\x{2029}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', ' ', mb_scrub($result)));
        if ($result === '') {
            return ['done' => false, 'say' => Cast::string(__('billing.ai_topup.result_required'))];
        }
        if (mb_strlen($result) > self::RESULT_MAX) {
            return ['done' => false, 'say' => Cast::string(__('billing.ai_topup.result_too_long', ['max' => self::RESULT_MAX]))];
        }

        $ulid = AiTopupRequest::key($ulid);
        if ($ulid === null) {
            return ['done' => false, 'say' => TakeAiTopupRequest::whyNot($staff, null)];
        }

        return DB::transaction(function () use ($staff, $ulid, $result): array {
            $row = DB::selectOne(<<<'SQL'
                update ai_topup_requests
                set status = 'done', result = ?, closed_at = now(), handled_by = ?, handled_at = coalesce(handled_at, now()), updated_at = now()
                where ulid = ? and status in ('new', 'in_progress')
                returning code, kind, site_id, requested_by
                SQL, [$result, Cast::int($staff->getKey()), $ulid]);
            if (! $row instanceof stdClass) {
                return ['done' => false, 'say' => TakeAiTopupRequest::whyNot($staff, $ulid)];
            }

            $code = Cast::string($row->code);
            $kind = AiTopupKind::from(Cast::string($row->kind));
            $siteId = Cast::int($row->site_id);
            $askerId = $row->requested_by === null ? null : Cast::int($row->requested_by);
            Audit::recordOrFail(self::AUDIT, [
                'site_id' => $siteId,
                'actor_id' => Cast::int($staff->getKey()),
                'actor_label' => $staff->email,
                'meta' => ['request' => $ulid, 'code' => $code, 'kind' => $kind->value],
            ]);
            DB::afterCommit(static fn () => event(new AiTopupClosed($ulid, $code, $kind, $siteId, $askerId, $result)));

            return ['done' => true, 'say' => Cast::string(__('billing.ai_topup.closed', ['code' => $code]))];
        });
    }
}
