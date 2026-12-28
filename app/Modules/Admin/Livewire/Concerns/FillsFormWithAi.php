<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Concerns;

use App\Modules\Admin\Support\Ai\AiFormTexts;
use App\Modules\Admin\Support\Ai\AiTranslationRun;
use App\Modules\Admin\Support\Ai\AiWordQuota;
use App\Modules\Admin\Support\UpgradeInvitation;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Models\Site;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Renderless;
use Throwable;

/**
 * «Dịch sang N ngôn ngữ» / «Dịch bản X» of an editor that keeps every language of an item in one form
 * until «Lưu» (board 12, the media library's file drawer; board 10, the category panel). The browser (resources/js/admin-ai-fill.js,
 * drawn by partials/ai-form-fill) asks one language after another with aiFill(), which answers the
 * translated texts; the browser puts each in its box when that box is still empty, and nothing is
 * stored before the person saves. One after another because a Livewire action that runs beside the
 * others answers with the form as it was when it was sent.
 *
 * The endpoint asks aiFormAuthorize() first, takes only an item the editor lets this person change (aiFormTexts())
 * and the website's enabled languages other than the default one, and refuses without the provider's
 * key or while the plan gives no AI words and no paid lot is live. The holds, the charge and the
 * refusals are Ai\AiTranslationRun::fill.
 *
 * @phpstan-import-type Filled from AiTranslationRun
 */
trait FillsFormWithAi
{
    /**
     * The empty boxes of $code translated from the source language of the form. $item is the item the
     * browser asks for, in the editor's own shape (aiFormTexts() checks it); $after are the languages it will ask next, so
     * a run whose words are not all there is refused before any is spent.
     *
     * @return Filled
     */
    #[Renderless]
    public function aiFill(mixed $item, mixed $code, mixed $after = []): array
    {
        $this->aiFormAuthorize();
        $languages = app(SiteLocale::class);
        $targets = array_diff($languages->enabled(), [$languages->default()]);
        $after = is_array($after) ? array_values(array_unique(array_filter($after, is_string(...)))) : [];
        if (! is_string($code) || ! in_array($code, $targets, true) || in_array($code, $after, true) || array_diff($after, $targets) !== []) {
            return AiTranslationRun::unfilled(__('entries.ai.err_language'));
        }
        $texts = $this->aiFormTexts($item);
        if (is_string($texts)) {
            return AiTranslationRun::unfilled($texts);
        }
        if (! AiGateway::enabled(AiTask::Translate)) {
            return AiTranslationRun::unfilled(__('entries.ai.off'));
        }
        if (AiWordQuota::none(app(AiWordQuota::class)->state())) {
            return AiTranslationRun::unfilled(__('catalog.ai.locked'));
        }
        try {
            $filled = app(AiTranslationRun::class)->fill($texts, $languages->default(), $code, $after);
        } catch (Throwable $e) {
            report($e);

            return AiTranslationRun::unfilled(__('entries.ai.err_failed'));
        }
        if ($filled['ok']) {
            $this->aiFormFilled($code, $filled['texts']);
        }

        return $filled;
    }

    /**
     * What the form draws, or null for nothing: `on` the provider's key is there; `locked` the plan gives
     * no AI words and no paid lot is live (nothing at all while the invitation to upgrade is off),
     * `offer` this member may take a higher plan (else the lock says whom to ask); the
     * month's words `left`, those of them bought on top (`lots`) and the plan's name for the chip. Read by the editor only for a member who may
     * change the item, on a website in several languages; no query while AI is off.
     *
     * @return array{on: bool, locked: bool, offer: bool, left: int, lots: int, plan: string}|null
     */
    private function aiFormBar(): ?array
    {
        if (! AiGateway::enabled(AiTask::Translate)) {
            return ['on' => false, 'locked' => false, 'offer' => false, 'left' => 0, 'lots' => 0, 'plan' => ''];
        }
        $state = app(AiWordQuota::class)->state();
        if (AiWordQuota::none($state)) {
            return app(UpgradeInvitation::class)->isOn() ? ['on' => true, 'locked' => true, 'offer' => UpgradeInvitation::mayTake(), 'left' => 0, 'lots' => 0, 'plan' => ''] : null;
        }
        $plan = Site::query()->whereKey(app(CurrentSite::class)->id())
            ->join('tenants', 'tenants.id', '=', 'sites.tenant_id')
            ->join('plans', fn (JoinClause $join): JoinClause => $join->on('plans.id', '=', DB::raw('coalesce(sites.plan_id, tenants.plan_id)')))
            ->value('plans.name');

        return ['on' => true, 'locked' => false, 'offer' => false, 'left' => $state['left'], 'lots' => $state['lots_left'], 'plan' => Cast::string($plan ?? '')];
    }

    /** The editor's gate of a change to the open item (403 / 404 otherwise). */
    abstract private function aiFormAuthorize(): void;

    /**
     * The form of the item the browser named ($item as sent, not checked yet), or why it takes no texts,
     * in plain words (`admin.ai_form.gone` when it is not open here or was deleted).
     */
    abstract private function aiFormTexts(mixed $item): AiFormTexts|string;

    /**
     * The texts just given for the boxes of $code; they are not saved.
     *
     * @param  array<string, string>  $texts
     */
    abstract private function aiFormFilled(string $code, array $texts): void;
}
