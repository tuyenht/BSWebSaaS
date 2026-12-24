<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Promotions;

use App\Modules\Billing\Support\PromotionBoard;
use App\Modules\Billing\Support\PromotionDesk;
use App\Modules\Billing\Support\PromotionNeed;
use App\Modules\Shared\Support\Cast;
use Carbon\CarbonImmutable;
use Illuminate\Support\Number;

/**
 * The words of the promotion screens (board «Chương trình và mã khuyến mại»): amounts, periods in Vietnam
 * time, the label and the sentence of each state, and why a promotion waits for a decision. An end is stored
 * as the first instant the promotion no longer runs, so the day shown is the last one it runs.
 *
 * @phpstan-import-type PromotionRow from PromotionBoard
 * @phpstan-import-type PromotionRecord from PromotionBoard
 * @phpstan-import-type PromotionItem from PromotionDesk
 */
final class PromotionText
{
    public const string TIMEZONE = 'Asia/Ho_Chi_Minh';

    /** State → the colour of its chip. */
    private const array TONES = ['pending' => 'warning', 'scheduled' => 'info', 'running' => 'success', 'rejected' => 'danger'];

    public static function money(int $vnd): string
    {
        return self::number($vnd).' ₫';
    }

    public static function number(int $n): string
    {
        return (string) Number::format($n, locale: app()->getLocale());
    }

    public static function percent(int $bp): string
    {
        return PercentInput::show($bp, app()->getLocale()).'%';
    }

    public static function tone(string $state): string
    {
        return self::TONES[$state] ?? 'secondary';
    }

    public static function state(string $state): string
    {
        return self::say('state_'.$state);
    }

    public static function day(CarbonImmutable $at): string
    {
        return $at->setTimezone(self::TIMEZONE)->format('d/m/Y');
    }

    /** «17/12 10:20», the year added when it is not this one. */
    public static function at(CarbonImmutable $at): string
    {
        $at = $at->setTimezone(self::TIMEZONE);

        return $at->format($at->isSameYear(CarbonImmutable::now(self::TIMEZONE)) ? 'd/m H:i' : 'd/m/Y H:i');
    }

    /** The last day the promotion runs, from the instant it ends. */
    public static function lastDay(CarbonImmutable $endsAt): CarbonImmutable
    {
        return $endsAt->subMicrosecond();
    }

    /** @param PromotionRow|PromotionRecord $row */
    public static function period(array $row): string
    {
        if ($row['ends_at'] === null) {
            return self::say('until_stopped');
        }
        $end = self::lastDay($row['ends_at']);
        if ($row['starts_at'] === null) {
            return self::day($end);
        }
        $sameYear = $row['starts_at']->setTimezone(self::TIMEZONE)->isSameYear($end->setTimezone(self::TIMEZONE));

        return $row['starts_at']->setTimezone(self::TIMEZONE)->format($sameYear ? 'd/m' : 'd/m/Y').' – '.self::day($end);
    }

    /**
     * period(), with the day it starts also when it has no end: who decides on it must see when it starts.
     *
     * @param  PromotionRow|PromotionRecord  $row
     */
    public static function fullPeriod(array $row): string
    {
        return $row['ends_at'] === null && $row['starts_at'] !== null
            ? self::say('from_until_stopped', ['date' => self::day($row['starts_at'])])
            : self::period($row);
    }

    /** @param PromotionItem|null $item null: every plan */
    public static function item(?array $item): string
    {
        return $item === null ? self::say('every_plan') : self::say('item_'.$item['kind'], ['name' => self::name($item)]);
    }

    /** @param PromotionItem $item */
    public static function name(array $item): string
    {
        return $item['names'][app()->getLocale()] ?? $item['names']['vi'] ?? $item['code'];
    }

    /**
     * «Giảm 60% kỳ đầu · gói Doanh nghiệp», one line for each benefit.
     *
     * @param  list<array{item: string|null, percent_bp: int|null, amount_vnd: int|null}>  $benefits
     * @param  array<string, PromotionItem>  $items
     * @return list<string>
     */
    public static function benefits(array $benefits, array $items): array
    {
        return array_map(static fn (array $b): string => self::say('benefit_line', [
            'off' => $b['percent_bp'] === null ? self::money($b['amount_vnd'] ?? 0) : self::percent($b['percent_bp']),
            'item' => match (true) {
                $b['item'] === null => self::say('line_every_plan'),
                isset($items[$b['item']]) => self::say('line_'.$items[$b['item']]['kind'], ['name' => self::name($items[$b['item']])]),
                default => $b['item'],
            },
        ]), $benefits);
    }

    /** @param PromotionRow|PromotionRecord $row */
    public static function uses(array $row): string
    {
        return $row['max_uses'] === null
            ? self::say('uses_unlimited', ['n' => self::number($row['used_count'])])
            : self::say('uses_of', ['n' => self::number($row['used_count']), 'max' => self::number($row['max_uses'])]);
    }

    /** @param PromotionRow|PromotionRecord $row */
    public static function budget(array $row): string
    {
        return $row['budget_vnd'] === null
            ? self::say('budget_none', ['used' => self::money($row['used_vnd'])])
            : self::number($row['used_vnd']).' / '.self::money($row['budget_vnd']);
    }

    /** How much of a limit is used, in whole percents from 0 to 100; 0 without a limit. */
    public static function share(int $used, ?int $limit): int
    {
        return $limit === null || $limit < 1 ? 0 : max(0, min(100, intdiv($used * 100, $limit)));
    }

    /**
     * What the state means for this promotion (board 5a).
     *
     * @param  PromotionRecord  $row
     */
    public static function note(array $row): string
    {
        return match ($row['state']) {
            'scheduled' => self::say('note_scheduled', ['date' => $row['starts_at'] === null ? '' : self::day($row['starts_at'])]),
            'used_up' => self::say('note_used_up', ['name' => $row['name'], 'n' => self::number($row['max_uses'] ?? 0)]),
            'stopped' => self::say('note_stopped', ['by' => $row['stopped_by'] ?? '—', 'at' => $row['stopped_at'] === null ? '' : self::at($row['stopped_at'])]),
            'rejected' => self::say('note_rejected', [
                'reason' => $row['decision_note'] ?? '', 'by' => $row['decided_by'] ?? '—', 'at' => $row['decided_at'] === null ? '' : self::at($row['decided_at']),
            ]),
            default => self::say('note_'.$row['state']),
        };
    }

    /** Why the promotion waits, for the form: «Mức giảm 60% lớn hơn 50%»; '' when there is nothing to name. */
    public static function reasons(PromotionNeed $need): string
    {
        return implode('; ', array_filter([
            $need->overPercentBp === null ? null : self::say('why_percent', ['off' => self::percent($need->overPercentBp), 'limit' => self::percent(PromotionNeed::approvalOverBp())]),
            $need->overBudget ? self::say('why_budget', ['limit' => self::money(PromotionNeed::approvalOverBudgetVnd())]) : null,
            $need->noBudget ? self::say('why_no_budget') : null,
        ], is_string(...)));
    }

    /** @param array<string, string> $with */
    public static function say(string $key, array $with = []): string
    {
        return Cast::string(__('admin.promo_'.$key, $with));
    }
}
