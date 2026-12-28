<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Sites;

use App\Modules\Admin\Support\Billing\OrderText;
use App\Modules\Admin\Support\PricePageContent;
use App\Modules\Billing\Support\Catalog;
use App\Modules\Billing\Support\PublicPriceList;
use App\Modules\Billing\Support\QuoteCatalog;
use App\Modules\Shared\Sites\PaidWebsiteRefused;
use App\Modules\Shared\Support\Cast;
use App\Modules\Theme\Chrome\TrialNotices;

/**
 * The ready plans a customer picks from for a further website, as the public price list tells them (the prices a
 * quote uses): those on sale and those announced, in the catalog's order, with their limits in words. The free
 * plan and one quoted by hand are left out: neither is ordered here. No id and no cost figure is in a card.
 *
 * @phpstan-import-type PlanRow from PublicPriceList
 *
 * @phpstan-type PlanCard array{code: string, name: string, fit: string, soon: bool, free: bool, off: string, suits: bool, monthly: int, months: int|null, price: string|null, priceYear: string|null, note: string, spec: string, gives: list<string>}
 */
final readonly class NewWebsitePlans
{
    /** Each field of business and the plan it is led to. The field only suggests: it is stored nowhere. */
    public const array INDUSTRIES = ['fdi' => 'plan.ind', 'mfg' => 'plan.ind', 'svc' => 'plan.biz', 'org' => 'plan.biz', 'shop' => 'plan.shop', 'lp' => 'plan.lpk'];

    /** How many of a plan's features a card names before «và n việc nữa». */
    private const int NAMED = 4;

    /** The price list the cards and the services are told from, as it stands now. */
    public static function priceList(string $locale): PublicPriceList
    {
        return PublicPriceList::at(Catalog::now(), $locale);
    }

    /**
     * The cards, the one suited to $industry marked, from $list or from the price list read now: the free plan
     * first, when it is open. $trialOff: why this customer cannot have it (a reason of PaidWebsiteRefused's), or ''.
     *
     * @return list<PlanCard>
     */
    public static function read(string $industry, string $locale, ?PublicPriceList $list = null, string $trialOff = ''): array
    {
        $list ??= self::priceList($locale);
        $cards = $list->trial === null ? [] : [self::trialCard($list->trial, $trialOff)];
        foreach ($list->plans as $plan) {
            if ($plan['state'] === 'soon' || ($plan['state'] === 'sale' && $plan['monthly'] !== null)) {
                $cards[] = self::card($plan, self::INDUSTRIES[$industry] ?? null);
            }
        }

        return $cards;
    }

    /**
     * The plan $code when it is on sale (or is the free one and may be had), else the one suited to the field of
     * business when that one is, else the first on sale: the free one is never taken unasked. Null when no plan is
     * on sale, whatever becomes of the free one.
     *
     * @param  list<PlanCard>  $cards
     * @return PlanCard|null
     */
    public static function chosen(array $cards, string $code): ?array
    {
        $open = array_filter($cards, static fn (array $card): bool => ! $card['soon'] && ! $card['free']);
        if ($open === []) {
            return null;
        }

        return array_find($cards, static fn (array $card): bool => $card['code'] === $code && ! $card['soon'] && $card['off'] === '')
            ?? array_find($open, static fn (array $card): bool => $card['suits'])
            ?? array_first($open);
    }

    /**
     * The words that tell when a website on the free plan carries the platform's ad: 'days' with the days it has
     * none, 'at_once', or 'none' when it never does or the platform shows none.
     *
     * @return array{0: 'days'|'at_once'|'none', 1: int}
     */
    public static function ads(?int $afterDays): array
    {
        return match (true) {
            $afterDays === null || ! TrialNotices::showsAds() => ['none', 0],
            $afterDays < 1 => ['at_once', 0],
            default => ['days', $afterDays],
        };
    }

    /**
     * What the free plan is, in sentences true for it as it is set now: on the confirming step, or ($done) once its
     * website is there.
     *
     * @param  array{name: string, ads_after_days: int|null, footer_notice: bool, ...}  $trial
     */
    public static function trialText(array $trial, bool $done = false): string
    {
        [$ads, $days] = self::ads($trial['ads_after_days']);
        $has = $ads === 'none' ? '' : '_ads';

        return implode(' ', $done
            ? [self::t('free_done_'.$ads, ['plan' => $trial['name'], 'days' => $days]), self::t('free_done_leave'.$has)]
            : [self::t('free_text', ['plan' => $trial['name']]),
                ...($ads === 'none' ? [] : [self::t('free_ads_'.$ads, ['days' => $days, 'next' => $days + 1])]),
                ...($trial['footer_notice'] ? [self::t('free_footer', ['notice' => __('storefront.trial.notice')])] : []),
                self::t('free_leave'.$has)]);
    }

    /**
     * @param  array{code: string, name: string, fit: string|null, limits: array{pages: int|null, posts: int|null, products: int|null, storage_mb: int|null, users: int|null, ...}|null, ads_after_days: int|null, adds: list<string>, ...}  $trial
     * @return PlanCard
     */
    private static function trialCard(array $trial, string $off): array
    {
        [$ads, $days] = self::ads($trial['ads_after_days']);

        return [
            'code' => $trial['code'],
            'name' => $trial['name'],
            'fit' => $trial['fit'] ?? '',
            'soon' => false,
            'free' => true,
            'off' => $off,
            'suits' => false,
            'monthly' => 0,
            'months' => null,
            'price' => OrderText::vnd(0),
            'priceYear' => null,
            'note' => match (true) {
                $off === PaidWebsiteRefused::TRIAL_USED => self::t('free_used'),
                $off !== '' => self::t('free_off'),
                default => self::t($ads === 'days' ? 'free_now_days' : 'free_now', ['days' => $days]),
            },
            'spec' => $trial['limits'] === null ? '' : self::spec($trial['limits']),
            'gives' => self::gives($trial['adds']),
        ];
    }

    /**
     * @param  PlanRow  $plan
     * @return PlanCard
     */
    private static function card(array $plan, ?string $suited): array
    {
        $soon = $plan['state'] === 'soon';
        $monthly = $soon ? 0 : Cast::int($plan['monthly']);
        $months = $soon ? null : $plan['yearly_months'];
        $retail = $plan['separately'];
        $gives = self::gives($plan['adds']);
        if ($plan['builds_on'] !== null) {
            array_unshift($gives, self::t('builds_on', ['plan' => $plan['builds_on']]));
        }

        return [
            'code' => $plan['code'],
            'name' => $plan['name'],
            'fit' => $plan['fit'] ?? '',
            'soon' => $soon,
            'free' => false,
            'off' => '',
            'suits' => ! $soon && $plan['code'] === $suited,
            'monthly' => $monthly,
            'months' => $months,
            'price' => $soon ? null : OrderText::vnd($monthly),
            // a year by the month, rounded as the public price page rounds it; the exact total is on the confirming step
            'priceYear' => $months === null ? null : OrderText::vnd(PricePageContent::monthOfYear($monthly * $months)),
            'note' => match (true) {
                $soon => $plan['waits_for'] === [] ? '' : self::t('soon_when', ['what' => implode(', ', array_map(QuoteCatalog::short(...), $plan['waits_for']))]),
                $retail !== null && $retail > $monthly => self::t('saves', ['price' => OrderText::inline($retail), 'n' => intdiv(($retail - $monthly) * 100, $retail)]),
                default => '',
            },
            'spec' => $plan['limits'] === null ? '' : self::spec($plan['limits']),
            'gives' => $gives,
        ];
    }

    /**
     * @param  list<string>  $features
     * @return list<string>
     */
    private static function gives(array $features): array
    {
        $gives = array_map(QuoteCatalog::short(...), $features);

        return count($gives) > self::NAMED ? [...array_slice($gives, 0, self::NAMED - 1), self::t('more', ['n' => count($gives) - self::NAMED + 1])] : $gives;
    }

    /**
     * «30 trang riêng · bài viết không giới hạn · 5 GB · 3 tài khoản quản trị».
     *
     * @param  array{pages: int|null, posts: int|null, products: int|null, storage_mb: int|null, users: int|null, ...}  $limits
     */
    private static function spec(array $limits): string
    {
        $words = [];
        foreach (['pages', 'posts', 'products'] as $of) {
            $n = $limits[$of];
            $words[] = match (true) {
                $n === null => self::t("spec.{$of}_all"),
                $n === 0 => null,
                default => self::t("spec.{$of}", ['n' => self::number($n)]),
            };
        }
        $mb = $limits['storage_mb'];
        $words[] = match (true) {
            $mb === null => null,
            // told in GB rounded down: never more than the plan gives
            $mb >= 1000 => self::number(intdiv($mb, 1000)).($mb % 1000 >= 100 ? ','.intdiv($mb % 1000, 100) : '').' GB',
            default => self::number($mb).' MB',
        };
        $words[] = $limits['users'] === null ? self::t('spec.users_all') : self::t('spec.users', ['n' => self::number($limits['users'])]);

        return implode(' · ', array_filter($words, is_string(...)));
    }

    private static function number(int $n): string
    {
        return number_format($n, 0, ',', '.');
    }

    /** @param  array<string, string|int>  $with */
    private static function t(string $key, array $with = []): string
    {
        return Cast::string(__('admin.nw.'.$key, $with));
    }
}
