<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Admin\Support\UpgradeInvitation;
use App\Modules\Shared\Support\Cast;

/**
 * The sentences every screen says when the AI words run short, and who is told to buy more: only a
 * member who handles the website's billing (CustomerBillingPolicy); anyone else is told whom to ask.
 */
final class AiWordsShort
{
    public static function mayBuy(): bool
    {
        return UpgradeInvitation::mayTake();
    }

    /** No word left. $mayBuy: the answer of mayBuy() when the caller already holds it, so it is read once. */
    public static function out(?bool $mayBuy = null): string
    {
        return Cast::string(__($mayBuy ?? self::mayBuy() ? 'entries.ai.err_out' : 'entries.ai.err_out_ask'));
    }

    /** Bought words about to run out, so not held for this job: the key of the sentence. */
    public static function expiringKey(): string
    {
        return self::mayBuy() ? 'entries.ai.err_expiring' : 'entries.ai.err_expiring_ask';
    }

    /** The same, for a suggestion of the Google title and description: the key of the sentence. */
    public static function seoExpiringKey(): string
    {
        return self::mayBuy() ? 'entries.seo_ai.err_expiring' : 'entries.seo_ai.err_expiring_ask';
    }

    /**
     * Fewer words left than a job needs. Paid words are named only while some are left: without them what
     * is left is the month's alone. $askKey: the sentence of an editor that also says whom to ask for more
     * (AiTranslatable::words, `short`), said to who may not buy while the platform invites to a higher plan.
     *
     * @param  array{used: int, limit: int, left: int, from_lots: int, lots_left: int}  $state
     */
    public static function tooFew(int $words, array $state, string $askKey = ''): string
    {
        $short = Cast::string(__($state['lots_left'] > 0 ? 'entries.ai.err_quota' : 'entries.ai.err_quota_month', [
            'words' => AiSeoRun::number($words),
            'left' => AiSeoRun::number($state['left']),
        ]));

        return $askKey === '' || self::mayBuy() || ! app(UpgradeInvitation::class)->isOn()
            ? $short
            : Cast::string(__($askKey, ['short' => $short]));
    }
}
