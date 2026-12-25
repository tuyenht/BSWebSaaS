<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Models\AiTopupRequest;
use App\Modules\Tenancy\Context\CurrentSite;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * The customer's side of the requests for more AI words or images: the CURRENT website's own, and no other
 * way in. The table has no row-level security, so the website is taken from the context here and never from
 * a caller; with no website in context every method throws. The screen that shows this asks for the right to
 * open «Gói & mức dùng» first. What the staff keep for themselves (who handles it, what was left when it was
 * sent) is not given, nor any bigint id.
 *
 * @phpstan-type OwnAiTopup array{ulid: string, code: string, kind: AiTopupKind, status: AiTopupStatus, message: string|null, result: string|null, sent_at: CarbonImmutable, closed_at: CarbonImmutable|null}
 */
final readonly class AiTopupRequests
{
    /** The most recent() gives. */
    public const int MOST = 20;

    public function __construct(private CurrentSite $site) {}

    /**
     * This website's request of $kind that is not closed yet, or null when it may send one.
     *
     * @return OwnAiTopup|null
     */
    public function open(AiTopupKind $kind): ?array
    {
        $request = $this->own()->where('kind', $kind->value)->whereRaw("status <> 'done'")->first();

        return $request === null ? null : self::view($request);
    }

    /**
     * This website's latest requests, newest first.
     *
     * @return list<OwnAiTopup>
     */
    public function recent(int $limit = 5): array
    {
        return array_values($this->own()->orderByDesc('id')->limit(max(1, min($limit, self::MOST)))->get()->map(self::view(...))->all());
    }

    /** @return Builder<AiTopupRequest> */
    private function own(): Builder
    {
        return AiTopupRequest::query()
            ->select(['id', 'ulid', 'code', 'kind', 'status', 'message', 'result', 'created_at', 'closed_at'])
            ->where('site_id', $this->site->id());
    }

    /** @return OwnAiTopup */
    private static function view(AiTopupRequest $request): array
    {
        return [
            'ulid' => $request->ulid, 'code' => $request->code, 'kind' => $request->kind, 'status' => $request->status,
            'message' => $request->message, 'result' => $request->result,
            'sent_at' => $request->created_at, 'closed_at' => $request->closed_at,
        ];
    }
}
