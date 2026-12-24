<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Admin\Errors\SupportChannels;
use App\Modules\Billing\Support\CustomerBilling;
use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\Gate;

/**
 * The sentences every screen says when the AI words run short, and who is told to buy more: only a
 * member who handles the website's billing (CustomerBillingPolicy); anyone else is told whom to ask.
 *
 * Words are bought through the platform's support mailbox, where every plan lock leads: «mua thêm từ AI»
 * is a link while one is configured, plain words otherwise. A message that is text only (a toast, a
 * tooltip) takes `text`.
 *
 * @phpstan-type OutWords array{text: string, link: array{before: string, label: string, after: string, href: string}|null}
 */
final class AiWordsShort
{
    public static function mayBuy(): bool
    {
        return Gate::allows('view', CustomerBilling::class);
    }

    /**
     * No word left: the sentence, and the same one in three parts around its link for who may buy.
     *
     * @return OutWords
     */
    public static function out(): array
    {
        if (! self::mayBuy()) {
            return ['text' => Cast::string(__('entries.ai.err_out_ask')), 'link' => null];
        }
        [$before, $after] = explode(':buy', Cast::string(__('entries.ai.err_out')), 2) + [1 => ''];
        $label = Cast::string(__('entries.ai.buy_words'));
        $href = SupportChannels::all()['mailto'];

        return [
            'text' => $before.$label.$after,
            'link' => $href === '' ? null : ['before' => $before, 'label' => $label, 'after' => $after, 'href' => $href],
        ];
    }

    /**
     * Fewer words left than a job needs. Paid words are named only while some are left: without them what
     * is left is the month's alone.
     *
     * @param  array{used: int, limit: int, left: int, from_lots: int, lots_left: int}  $state
     */
    public static function tooFew(int $words, array $state): string
    {
        return Cast::string(__($state['lots_left'] > 0 ? 'entries.ai.err_quota' : 'entries.ai.err_quota_month', [
            'words' => AiSeoRun::number($words),
            'left' => AiSeoRun::number($state['left']),
        ]));
    }
}
