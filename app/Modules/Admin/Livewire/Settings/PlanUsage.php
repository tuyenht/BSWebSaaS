<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Settings;

use App\Modules\Admin\Errors\SupportChannels;
use App\Modules\Admin\Support\Ai\AiBookMeter;
use App\Modules\Admin\Support\Ai\AiQuotaBook;
use App\Modules\Admin\Support\Ai\AiSeoRun;
use App\Modules\Admin\Support\Ai\AiUsageLog;
use App\Modules\Admin\Support\Ai\AiWordQuota;
use App\Modules\Admin\Support\Plans\PlanFeatureText;
use App\Modules\Admin\Support\Plans\WebsitePlanUsage;
use App\Modules\Billing\Support\CustomerBilling;
use App\Modules\Billing\Support\PlansOnSale;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Contracts\PaidWebsiteStarter;
use App\Modules\Shared\Sites\PaidWebsiteRefused;
use App\Modules\Shared\Support\Cast;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Throwable;

/**
 * «Gói & mức dùng»: the website's plan, how much of each limit it uses, the switches the plan gives, the AI
 * words left, what this website spent them on and the plans on sale. Read-only, and no public property: no
 * figure and no id ever travels in the page's state.
 *
 * settings.manage on every request. How many trial websites the customer has is shown only to who may read
 * its billing (CustomerBillingPolicy); only they are led to another plan or to more words, anyone else is told
 * whom to ask. Only who may order a further website now is led to do so: the starter's answer (PaidWebsiteStarter),
 * not asked while customers may not order one themselves. The prices are the public list prices of the plans on sale; what the customer pays or paid is
 * not read. The AI words are the customer's, shared by its websites: the screen gives that total, and «30 ngày
 * qua» is the current website's alone, never another's.
 *
 * What the words were spent on is read after the first paint (load()), so the meters never wait for it. Each
 * block is read on its own: one that cannot be read says so with «Tải lại» and the others stand.
 *
 * @phpstan-import-type PlanOnSale from PlansOnSale
 */
#[Layout('admin::layouts.app')]
final class PlanUsage extends Component
{
    private const int LATEST = 5;

    /** The heading of each block that can say «Tải lại», by the key its notice carries. */
    private const array HEADINGS = ['plan' => 'pu-plan-h', 'words' => 'pu-words-h', 'uses' => 'pu-uses-h', 'latest' => 'pu-latest-h', 'plans' => 'pu-plans-h'];

    /** Set by load() for the one draw that follows it. */
    protected bool $loaded = false;

    public function boot(): void
    {
        // The livewire/update endpoint bypasses route middleware: the route's own check again.
        abort_unless(Gate::allows('settings.manage'), 403);
    }

    /**
     * The blocks read after the first paint (wire:init), and «Tải lại» of the block $retry: once that block is
     * there its button is gone, so the focus goes to its heading.
     */
    #[Authorize('settings.manage')]
    public function load(string $retry = ''): void
    {
        $this->loaded = true;
        if (isset(self::HEADINGS[$retry])) {
            $this->dispatch('pu-focus', id: self::HEADINGS[$retry]);
        }
    }

    public function render(): View
    {
        $support = SupportChannels::all();
        $aiOn = AiGateway::enabled(AiTask::Translate) || AiGateway::enabled(AiTask::SeoPair);
        $billing = Gate::allows('view', CustomerBilling::class);

        $plan = self::block(static fn (): array => app(WebsitePlanUsage::class)->read($billing));
        $meter = $aiOn ? self::block(static fn (): array => app(AiBookMeter::class)->meter('words')) : null;
        $current = is_array($plan) ? $plan['current'] : null;
        $user = auth()->user();
        $place = is_array($plan) ? $plan['orders'] : null;
        // null alone is a yes: a reason and a failed read both leave the button out
        $refusal = $place !== null && $user !== null ? self::block(static fn (): ?string => app(PaidWebsiteStarter::class)->orderRefusal($user)) : false;
        $sold = self::block(static fn (): array => PlansOnSale::read(app()->getLocale(), $current));
        $spent = $aiOn && $this->loaded ? self::block(static fn (): array => app(AiUsageLog::class)->spent()) : null;
        $latest = $aiOn && $this->loaded ? self::block(static fn (): array => AiUsageLog::lines(app(AiUsageLog::class)->latest(self::LATEST))) : null;

        $words = is_array($meter) ? self::words($meter, is_array($spent) ? $spent : null) : $meter;
        // the plan table's own name for it, so the page never calls one plan by two names
        $name = is_array($plan) && $plan['plan'] !== null ? (is_array($sold) ? $sold['own'] : null) ?? $plan['plan'] : null;

        $view = view('admin::livewire.settings.plan-usage', [
            'aiOn' => $aiOn,
            'plan' => is_array($plan) ? ['name' => $name, 'limits' => $plan['limits'], 'switches' => $plan['switches']] : false,
            // a website with no plan and no words has no meter to show: the notice says why
            'words' => is_array($words) && is_array($plan) && $name === null && $words['state'] === 'none' ? null : $words,
            'notice' => is_array($plan) ? self::notice($name, $words) : null,
            'loaded' => $this->loaded,
            'spent' => is_array($spent) ? self::spent($spent) : $spent,
            'latest' => $latest,
            'sold' => is_array($sold) ? self::sold($sold['plans'], $current) : false,
            // «the plan still fits» is said only when it does: words enough now, and the 30 days take at most
            // four fifths of what this website's plan gives in a month: not the customer's other websites'
            // share, nor the bought words. Words shared with other websites are not weighed by this one's use
            'fits' => $name !== null && $plan['words'] !== null && is_array($meter) && $words['state'] === 'ok'
                && is_array($spent) && $spent['units'] > 0 && min($meter['limit'], $plan['words']) * 4 >= $spent['units'] * 5
                ? Cast::string(__('admin.pu.fits', ['n' => PlanFeatureText::number($spent['units']), 'name' => $name])) : null,
            'mayBuy' => $billing,
            'ordersWebsite' => $place === 'trial' && $refusal === null,
            // on a paid plan the row says who can order when it is not the one who looks; any other reason leaves it out
            'furtherWebsite' => $place !== 'further' ? null : match ($refusal) {
                null => 'order',
                PaidWebsiteRefused::OWNER_ONLY, PaidWebsiteRefused::NOT_ALLOWED => 'owner_only',
                default => null,
            },
            'charge' => ['min' => PlanFeatureText::number(AiSeoRun::MIN_CHARGE), 'max' => PlanFeatureText::number(AiSeoRun::units())],
            'contact' => $support['mailto'] !== '' ? $support['mailto'] : $support['tel'],
        ]);
        $view->title(__('admin.pu.title'));

        return $view;
    }

    /**
     * One block's data, or false when it cannot be read. Read in a savepoint: a failed query would
     * otherwise leave the request's transaction unusable for the blocks after it.
     *
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T|false
     */
    private static function block(Closure $read): mixed
    {
        try {
            return DB::transaction($read);
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    /**
     * The one notice above the plan: no plan, a month's use past the plan's allowance, or a plan
     * with no AI images (said only while the words it speaks of do work).
     *
     * @param  array{state: string, over: bool}|false|null  $words
     * @return 'none'|'none_words'|'over'|'no_images'|null
     */
    private static function notice(?string $plan, array|false|null $words): ?string
    {
        if ($plan === null) {
            return is_array($words) && $words['state'] === 'none' ? 'none_words' : 'none';
        }
        if (! is_array($words)) {
            return null;
        }
        if ($words['over']) {
            return 'over';
        }
        if (! in_array($words['state'], ['ok', 'low'], true)) {
            return null;
        }
        $images = self::block(static fn (): array => app(AiBookMeter::class)->meter('images'));

        return is_array($images) && $images['limit'] === 0 && $images['lots_total'] === 0 ? 'no_images' : null;
    }

    /**
     * @param  array{units: int, kinds: list<array{kind: string, units: int, runs: int}>}  $spent
     * @return array{total: string, kinds: list<array{kind: string, name: string, amount: string, hint: string}>}
     */
    private static function spent(array $spent): array
    {
        return [
            'total' => Cast::string(__('admin.pu.uses_total', ['n' => PlanFeatureText::number($spent['units'])])),
            'kinds' => array_map(static fn (array $k): array => [
                'kind' => $k['kind'],
                'name' => Cast::string(__('admin.pu.kind.'.$k['kind'])),
                'amount' => Cast::string(__('admin.pu.amount', ['n' => PlanFeatureText::number($k['units'])])),
                'hint' => Cast::string(__($k['kind'] === AiTask::Translate->value ? 'admin.pu.uses_hint_translate' : 'admin.pu.uses_hint', [
                    'n' => PlanFeatureText::number($k['runs']),
                    'avg' => PlanFeatureText::number((int) round($k['units'] / max(1, $k['runs']))),
                ])),
            ], $spent['kinds']),
        ];
    }

    /**
     * The plans on sale as the table prints them. Paid 12 months ahead, a plan costs `yearly_months` months:
     * the total is exact, the month's share rounded to the thousand. `off`: the smallest saving any plan
     * gives, null when none sells a year. `open`: some plan can be asked for now, not only «Sắp có» ones and
     * the free one, which has nothing to ask for.
     *
     * The website's own plan has no price here, unless it is the free one: the list price is what a new buyer
     * pays, and this customer may renew at another. The yearly saving is likewise counted on the plans whose
     * price is printed.
     *
     * @param  list<PlanOnSale>  $plans
     * @return array{off: int|null, months: int|null, open: bool, plans: list<array{name: string, fit: string, words: string|null, images: string|null, price: string|null, price_year: string|null, total_year: string|null, taxed: bool, free: bool, soon: bool, current: bool}>}
     */
    private static function sold(array $plans, ?int $current): array
    {
        $plans = array_map(static fn (array $p): array => $p['plan_id'] === $current ? [...$p, 'vnd' => null, 'yearly_months' => null] : $p, $plans);
        $months = array_values(array_filter(array_map(static fn (array $p): ?int => $p['yearly_months'], $plans), is_int(...)));
        $most = $months === [] ? null : max($months);

        return [
            'off' => $most === null ? null : (int) round((12 - $most) * 100 / 12),
            // named only when every plan sold by the year asks for the same number of months
            'months' => $most !== null && min($months) === $most ? $most : null,
            'open' => array_any($plans, static fn (array $p): bool => ! $p['soon'] && ! $p['free'] && $p['plan_id'] !== $current),
            'plans' => array_map(static fn (array $p): array => [
                'name' => $p['name'],
                'fit' => $p['fit'],
                'words' => $p['words'] > 0 ? PlanFeatureText::number($p['words']) : null,
                'images' => $p['images'] > 0 ? PlanFeatureText::number($p['images']) : null,
                'price' => $p['vnd'] === null ? null : PlanFeatureText::number($p['vnd']),
                'price_year' => $p['vnd'] === null || $p['yearly_months'] === null ? null : PlanFeatureText::number(intdiv($p['vnd'] * $p['yearly_months'] + 6000, 12000) * 1000),
                'total_year' => $p['vnd'] === null || $p['yearly_months'] === null ? null : PlanFeatureText::number($p['vnd'] * $p['yearly_months']),
                'taxed' => $p['taxed'],
                'free' => $p['free'],
                'soon' => $p['soon'],
                'current' => $p['plan_id'] === $current,
            ], $plans),
        ];
    }

    /**
     * The «Nội dung chữ» card from the customer's meter. `state`: ok, low (AiWordQuota::low()), out, or none (no
     * allowance and no lot: nothing ran out, there was none). `monthly`: the 1st brings new words. `over`: the
     * month's use passed the allowance, which happens when it is lowered: this website's plan, a sibling's, or
     * a sibling gone; the figures do not say which. `enough`: what is left in runs of that job, at this
     * website's own average of the last 30 days once it is known (`own`), else at the most a run takes; null
     * when less is left than the job asks for before it starts, whatever it takes on average.
     * `pace` and `main`: this website's 30 days and the kind it mostly spent them on, for the note of a
     * meter with room. `days`:
     * how long what is left lasts at this month's pace, only while low, once something was used, and when it
     * would run out within the month: the allowance is given again on the 1st, so a longer estimate is untrue.
     *
     * @param  array{used: int, limit: int, left: int, from_lots: int, lots_left: int, lots_total: int}  $m
     * @param  array{units: int, kinds: list<array{kind: string, units: int, runs: int}>}|null  $spent
     * @return array{state: 'ok'|'low'|'out'|'none', monthly: bool, over: bool, enough: string|null, own: bool, pace: string|null, main: string|null, left: string, total: string, plan_left: string, plan: string, lots_left: string, lots: string|null, plan_pct: int, lots_pct: int, days: string|null}
     */
    private static function words(array $m, ?array $spent): array
    {
        $total = $m['limit'] + $m['lots_total'];
        $planLeft = $m['left'] - $m['lots_left'];
        $state = match (true) {
            $total <= 0 => 'none',
            $m['left'] <= 0 => 'out',
            AiWordQuota::low($m) => 'low',
            default => 'ok',
        };
        // the month on the quota's clock: today counts as one of the days gone by
        $today = CarbonImmutable::now(AiQuotaBook::TIMEZONE);
        $days = $state === 'low' && $m['used'] > 0 ? $m['left'] * $today->day / $m['used'] : null;
        $seo = null;
        foreach ($spent['kinds'] ?? [] as $kind) {
            $seo = $kind['kind'] === AiTask::SeoPair->value ? max(1, (int) round($kind['units'] / max(1, $kind['runs']))) : $seo;
        }
        $main = $spent['kinds'][0]['kind'] ?? null;
        $runs = $m['left'] >= AiSeoRun::units();

        return [
            'state' => $state,
            'monthly' => $m['limit'] > 0,
            'over' => $m['limit'] > 0 && $m['limit'] < $m['used'] - $m['from_lots'],
            'enough' => $runs ? PlanFeatureText::number(intdiv($m['left'], $seo ?? AiSeoRun::units())) : null,
            'own' => $runs && $seo !== null,
            'pace' => $spent !== null && $spent['units'] > 0 ? PlanFeatureText::number($spent['units']) : null,
            'main' => $main === AiUsageLog::OTHER ? null : $main,
            'left' => PlanFeatureText::number($m['left']),
            'total' => PlanFeatureText::number($total),
            'plan_left' => PlanFeatureText::number($planLeft),
            'plan' => PlanFeatureText::number($m['limit']),
            'lots_left' => PlanFeatureText::number($m['lots_left']),
            'lots' => $m['lots_total'] > 0 ? PlanFeatureText::number($m['lots_total']) : null,
            'plan_pct' => $total > 0 ? (int) round($planLeft / $total * 100) : 0,
            'lots_pct' => $total > 0 ? (int) round($m['lots_left'] / $total * 100) : 0,
            'days' => $days !== null && $days <= $today->daysInMonth - $today->day
                ? PlanFeatureText::number(max(1, (int) round($days)))
                : null,
        ];
    }
}
