<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Admin\Livewire\Platform\Pricing\Index as PricingConsole;
use App\Modules\Billing\Support\CatalogSettings;
use App\Modules\Billing\Support\PublicPriceList;
use App\Modules\Shared\Support\Cast;
use App\Modules\Theme\Chrome\FloatingContact;

/**
 * The public price page's words and figures, ready to print: PublicPriceList in the language running
 * (app()->getLocale()). Every price, quota, name and state is the list's; a sentence whose figure the
 * catalog does not give is printed without it or not at all. What a customer does by themselves (buy, add,
 * upgrade) is said only while they can pay by themselves ($list->checkoutOpen); until then the page leads to
 * the support desk. Nothing here is escaped: the view does that.
 *
 * @phpstan-import-type PlanRow from PublicPriceList
 * @phpstan-import-type FeatureRow from PublicPriceList
 * @phpstan-import-type ServiceRow from PublicPriceList
 * @phpstan-import-type Limits from PublicPriceList
 *
 * @phpstan-type Button array{href: string, label: string, aria: string}
 * @phpstan-type Card array{name: string, goal: string, state: string, popular: bool, badge: string|null, month: string, year: string, per_month: bool, separately: array{month: string, year: string}, sub: array{month: string, year: string}, button: array{month: Button|null, year: Button|null}, spec: list<array{0: string, 1: string}>, lead: string|null, can: list<string>}
 * @phpstan-type Cell array{kind: 'yes'|'no'|'text', text: string}
 */
final readonly class PricePageContent
{
    /** The perks of every plan → their icon (view partial price-page-icon). */
    private const array PERKS = [
        'https' => 'lock', 'speed' => 'bolt', 'backup' => 'save', 'signin' => 'shield',
        'updates' => 'sync', 'contact' => 'chat', 'search' => 'search', 'tracking' => 'chart',
    ];

    private bool $vi;

    public function __construct(private PublicPriceList $list)
    {
        $this->vi = app()->getLocale() === 'vi';
    }

    /** @return array<string, mixed> what the view prints */
    public function toArray(): array
    {
        $yearOff = $this->yearOff();

        return [
            'lead' => $this->lead(),
            'yearly' => $this->yearly(),
            'yearOff' => $yearOff === null ? null : '−'.$yearOff.'%',
            'vat' => $this->vatNote().' '.self::t('price_page.invoice_mail'),
            'perks' => $this->perks(),
            'trial' => $this->trial(),
            'cards' => array_map($this->card(...), $this->list->plans),
            'free' => $this->free(),
            'freeLead' => ($this->list->trial === null ? '' : self::t('price_page.free_trial').' ').self::t('price_page.free_apps'),
            'compareLead' => self::t('price_page.compare_lead').$this->monthlyOnly(),
            'rows' => $this->rows(),
            'addOnLead' => $this->addOnLead(),
            'addOns' => $this->addOns(),
            'packs' => $this->packs(),
            'services' => $this->services(),
            'servicesLead' => self::t('price_page.services_lead').' '.$this->vatNote(),
            'faq' => $this->faq(),
            'description' => $this->description(),
            'jsonLd' => $this->jsonLd(),
        ];
    }

    /** @param  array<string, string>  $with */
    private static function t(string $key, array $with = []): string
    {
        return Cast::string(__($key, $with));
    }

    private function number(int|float $n, int $decimals = 0): string
    {
        $text = number_format($n, $decimals, $this->vi ? ',' : '.', $this->vi ? '.' : ',');

        return $decimals === 0 ? $text : rtrim(rtrim($text, '0'), ',.');
    }

    private function money(int $vnd): string
    {
        return $this->number($vnd)."\u{A0}₫";
    }

    private function perMonth(int $vnd): string
    {
        return $this->money($vnd).self::t('price_page.per_month');
    }

    private function percent(int $bp): string
    {
        return $this->number($bp / 100, 2).'%';
    }

    /** «10% VAT», or «VAT» alone when the prices are under more than one rate. */
    private function vat(): string
    {
        return $this->list->vatBp === null ? 'VAT' : $this->percent($this->list->vatBp).' VAT';
    }

    /** Whether VAT is added to the prices of the page when they are paid (a rate of 0 stands for no VAT too). */
    private function vatNote(): string
    {
        return $this->list->vatBp === 0 ? self::t('price_page.vat_zero') : self::t('price_page.vat', ['vat' => $this->vat()]);
    }

    /** A plan put together from features is paid by the month: said wherever a yearly price stands beside one. */
    private function monthlyOnly(): string
    {
        return $this->yearly() ? ' '.self::t('price_page.monthly_only') : '';
    }

    private function yearly(): bool
    {
        return array_filter($this->list->plans, static fn (array $p): bool => $p['yearly'] !== null) !== [];
    }

    /** A room of 1 GB or more is told in GB, rounded down: never more than the plan gives. */
    private function size(?int $mb): string
    {
        return match (true) {
            $mb === null => self::t('price_page.unlimited'),
            $mb >= 1000 => $this->number(intdiv($mb, 100) / 10, 1).' GB',
            default => $this->number($mb).' MB',
        };
    }

    private function count(?int $n): string
    {
        return $n === null ? self::t('price_page.unlimited') : $this->number($n);
    }

    /** «Không có», «Tới 30» or «Không giới hạn». */
    private function upTo(?int $n): string
    {
        return match ($n) {
            null => self::t('price_page.unlimited'),
            0 => self::t('price_page.no'),
            default => self::t('price_page.up_to', ['n' => $this->number($n)]),
        };
    }

    /**
     * A year's price by the month, to the thousand above: a rounded figure is never less than what is paid. For
     * every screen that tells a year by the month.
     */
    public static function monthOfYear(int $yearly): int
    {
        return intdiv($yearly + 11_999, 12_000) * 1000;
    }

    /** What a year saves over twelve months, in whole percent rounded down, when every plan on sale saves the same. */
    private function yearOff(): ?int
    {
        $months = array_unique(array_filter(array_column($this->list->plans, 'yearly_months'), is_int(...)));
        $sameForAll = count($months) === 1 && array_filter($this->list->plans, static fn (array $p): bool => $p['state'] === 'sale' && $p['yearly'] === null) === [];

        return $sameForAll && reset($months) < 12 ? intdiv((12 - reset($months)) * 100, 12) : null;
    }

    /** «Cheaper than one by one» is said only while it is true of every plan with a price. */
    private function lead(): string
    {
        $priced = array_filter($this->list->plans, static fn (array $p): bool => $p['monthly'] !== null);
        $cheaper = $priced !== [] && array_filter($priced, static fn (array $p): bool => $p['separately'] === null || $p['separately'] <= $p['monthly']) === [];

        return implode(' ', [self::t('price_page.lead'), ...($cheaper ? [self::t('price_page.lead_cheaper')] : []), self::t('price_page.lead_paid')]);
    }

    /** @return list<array{icon: string, title: string, text: string}> */
    private function perks(): array
    {
        $perks = [];
        foreach (self::PERKS as $key => $icon) {
            $perks[] = [
                'icon' => $icon,
                'title' => self::t("price_page.perk.{$key}", ['n' => $this->number(count(FloatingContact::CHANNELS))]),
                'text' => self::t("price_page.perk.{$key}_text"),
            ];
        }

        return $perks;
    }

    /** @return array{name: string, where: string, limits: string|null, button: Button|null}|null */
    private function trial(): ?array
    {
        $trial = $this->list->trial;
        if ($trial === null) {
            return null;
        }

        $signup = PricePage::signupUrl();

        return [
            'name' => $trial['name'],
            'where' => self::t('price_page.trial.where'),
            'limits' => $trial['limits'] === null ? null : implode(' · ', $this->trialLimits($trial['limits'])),
            'button' => $this->button($signup ?? PricePage::supportUrl($trial['name']), $signup === null ? 'talk' : 'try', $trial['name']),
        ];
    }

    /**
     * @param  Limits  $limits
     * @return list<string>
     */
    private function trialLimits(array $limits): array
    {
        $parts = [];
        foreach (['entries' => $limits['entries'], 'products' => $limits['products']] as $key => $n) {
            if ($n !== null && $n > 0) {
                $parts[] = self::t("price_page.trial.{$key}", ['n' => $this->number($n)]);
            }
        }
        if ($limits['storage_mb'] !== null) {
            $parts[] = self::t('price_page.trial.storage', ['size' => $this->size($limits['storage_mb'])]);
        }
        foreach (['users' => $limits['users'], 'locales' => $limits['locales']] as $key => $n) {
            if ($n !== null) {
                $parts[] = trans_choice("price_page.trial.{$key}", $n, ['n' => $this->number($n)]);
            }
        }
        if ($limits['words'] > 0) {
            $parts[] = self::t('price_page.trial.words', ['n' => $this->number($limits['words'])]);
        }

        return $parts;
    }

    /** @return Button|null */
    private function button(?string $href, string $label, string $about): ?array
    {
        $text = self::t("price_page.button.{$label}");

        return $href === null ? null : ['href' => $href, 'label' => $text, 'aria' => $text.': '.$about];
    }

    /**
     * @param  PlanRow  $plan
     * @return Card
     */
    private function card(array $plan): array
    {
        $sale = $plan['state'] === 'sale';
        $monthly = $plan['monthly'];
        $yearly = $plan['yearly'];

        $month = $plan['state'] === 'quote' ? self::t('price_page.by_quote') : ($monthly === null ? '' : $this->money($monthly));
        $sub = $plan['waits_for'] === [] ? '' : self::t('price_page.opens_with', ['features' => implode(', ', $plan['waits_for'])]);
        $subs = ['month' => $sub, 'year' => $sub];
        if ($monthly !== null && $yearly !== null) {
            $save = $monthly * 12 - $yearly;
            $subs = [
                'month' => self::t('price_page.pay_yearly_for', ['price' => $this->perMonth(self::monthOfYear($yearly))]),
                'year' => $save > 0
                    ? self::t('price_page.billed_yearly', ['total' => $this->money($yearly), 'save' => $this->money($save)])
                    : self::t('price_page.billed_yearly_plain', ['total' => $this->money($yearly)]),
            ];
        }

        return [
            'name' => $plan['name'], 'goal' => (string) $plan['fit'], 'state' => $plan['state'],
            'popular' => $sale && $plan['recommended'],
            'badge' => $plan['state'] === 'soon' ? self::t('price_page.soon_badge') : ($sale && $plan['recommended'] ? self::t('price_page.recommended') : null),
            'month' => $month,
            'year' => $yearly === null ? $month : $this->money(self::monthOfYear($yearly)),
            'per_month' => $monthly !== null,
            'separately' => $this->separately($plan),
            'sub' => $subs,
            'button' => ['month' => $this->planButton($plan, 'month'), 'year' => $this->planButton($plan, $yearly === null ? 'month' : 'year')],
            'spec' => $this->spec($plan),
            'lead' => $plan['builds_on'] === null ? null : self::t('price_page.all_of', ['plan' => $plan['builds_on']]),
            'can' => array_map(fn (string $name): string => $name.(in_array($name, $plan['waits_for'], true) ? ' ('.self::t('price_page.soon').')' : ''), $plan['adds']),
        ];
    }

    /**
     * To sign-up while a customer can buy the plan there by themselves, else to the support desk.
     *
     * @param  PlanRow  $plan
     * @param  'month'|'year'  $period
     * @return Button|null
     */
    private function planButton(array $plan, string $period): ?array
    {
        $signup = $plan['state'] === 'sale' && $this->list->checkoutOpen ? PricePage::signupUrl($plan['code'], $period) : null;

        return $signup !== null
            ? $this->button($signup, 'choose', $plan['name'])
            : $this->button(PricePage::supportUrl($plan['name']), $plan['state'] === 'soon' ? 'notify' : 'talk', $plan['name']);
    }

    /**
     * «Mua lẻ … · tiết kiệm …»: the plan's features at the monthly prices they are sold at one by one,
     * and what the plan saves on them (whole percent, rounded down), over a year when it is paid by the year.
     *
     * @param  PlanRow  $plan
     * @return array{month: string, year: string}
     */
    private function separately(array $plan): array
    {
        $retail = $plan['separately'];
        $monthly = $plan['monthly'];
        if ($retail === null || $monthly === null || $retail <= $monthly) {
            return ['month' => '', 'year' => ''];
        }
        $line = function (int $year) use ($retail): string {
            $save = intdiv(($retail * 12 - $year) * 100, $retail * 12);

            return $save < 1 ? '' : self::t('price_page.separately', ['price' => $this->perMonth($retail), 'save' => $save.'%']);
        };

        return ['month' => $line($monthly * 12), 'year' => $line($plan['yearly'] ?? $monthly * 12)];
    }

    /**
     * @param  PlanRow  $plan
     * @return list<array{0: string, 1: string}>
     */
    private function spec(array $plan): array
    {
        $limits = $plan['limits'];
        if ($limits === null) {
            return [];
        }

        return [
            [self::t('price_page.spec.pages'), $limits['pages'] === 1 ? self::t('price_page.one_page') : $this->upTo($limits['pages'])],
            [self::t('price_page.spec.posts'), $this->upTo($limits['posts'])],
            [self::t('price_page.spec.products'), $this->upTo($limits['products'])],
            [self::t('price_page.spec.storage'), $this->size($limits['storage_mb'])],
            [self::t('price_page.spec.users'), $this->count($limits['users'])],
            [self::t('price_page.spec.domains'), $limits['domains'] === 0 ? self::t('price_page.no') : $this->count($limits['domains'])],
            [self::t('price_page.spec.locales'), $this->count($limits['locales'])],
        ];
    }

    /** @return list<array{name: string, text: string|null}> what every plan has */
    private function free(): array
    {
        $free = [];
        foreach ($this->list->features as $feature) {
            if ($feature['everywhere']) {
                $free[] = ['name' => $this->featureName($feature), 'text' => $feature['fit']];
            }
        }

        return $free;
    }

    /** @param  FeatureRow  $feature */
    private function featureName(array $feature): string
    {
        return $feature['name'].($feature['state'] === 'soon' ? ' ('.self::t('price_page.soon').')' : '');
    }

    /** @return list<array{name: string, text: string|null, cells: list<Cell>}> the comparison, one cell per card */
    private function rows(): array
    {
        $plans = $this->list->plans;
        $yes = ['kind' => 'yes', 'text' => self::t('price_page.yes')];
        $no = ['kind' => 'no', 'text' => self::t('price_page.no')];

        $rows = [];
        foreach ($this->perks() as $perk) {
            $rows[] = ['name' => $perk['title'], 'text' => $perk['text'], 'cells' => array_map(static fn (): array => $yes, $plans)];
        }
        foreach ($this->list->features as $feature) {
            if ($feature['everywhere']) {
                continue;
            }
            $rows[] = ['name' => $this->featureName($feature), 'text' => $feature['fit'], 'cells' => array_map(function (array $plan) use ($feature, $yes, $no): array {
                $qty = $plan['holds'][mb_strtolower($feature['code'])] ?? 0;

                return match (true) {
                    $feature['state'] === 'soon' => ['kind' => 'no', 'text' => self::t('price_page.soon')],
                    $qty > 1 || ($qty === 1 && $feature['counted']) => ['kind' => 'text', 'text' => '+'.$this->number($qty)],
                    $qty === 1 => $yes,
                    $feature['price'] !== null && $feature['price'] > 0 && ! $feature['base'] => ['kind' => 'text', 'text' => '+'.$this->money($feature['price'])],
                    default => $no,
                };
            }, $plans)];
        }

        $text = static fn (string $value): array => ['kind' => 'text', 'text' => $value];
        $rows[] = ['name' => self::t('price_page.row.words'), 'text' => null, 'cells' => array_map(fn (array $p): array => $text($this->number($p['words'])), $plans)];
        $rows[] = ['name' => self::t('price_page.row.images'), 'text' => null, 'cells' => array_map(fn (array $p): array => $text($this->number($p['images'])), $plans)];
        if (array_filter(array_column($plans, 'limits'), is_array(...)) !== []) {
            // a plan whose table is not written yet has no figure to show
            $figure = fn (array $p, string $said): array => match (true) {
                $p['limits'] !== null => $text($said),
                $p['state'] === 'soon' => ['kind' => 'no', 'text' => self::t('price_page.soon')],
                default => ['kind' => 'no', 'text' => '—'],
            };
            $rows[] = ['name' => self::t('price_page.row.storage'), 'text' => null, 'cells' => array_map(fn (array $p): array => $figure($p, $this->size($p['limits']['storage_mb'] ?? null)), $plans)];
            $rows[] = ['name' => self::t('price_page.row.users'), 'text' => null, 'cells' => array_map(fn (array $p): array => $figure($p, $this->count($p['limits']['users'] ?? null)), $plans)];
        }

        return $rows;
    }

    /** What features added cost: each step «up to», as a set is never sold below what it costs to run. */
    private function addOnLead(): string
    {
        $contact = $this->list->checkoutOpen ? '' : ' '.self::t('price_page.add_lead_contact');
        $steps = [];
        foreach ($this->list->compositionSteps as $i => [$n, $bp]) {
            $last = $i === array_key_last($this->list->compositionSteps);
            $steps[] = self::t($last ? 'price_page.add_step_last' : 'price_page.add_step', ['n' => $this->number($n), 'save' => $this->percent($bp)]);
        }

        return ($steps === [] ? self::t('price_page.add_lead') : self::t('price_page.add_lead_steps', ['steps' => implode(', ', $steps)])).$contact.$this->monthlyOnly();
    }

    /** @return list<array{title: string, rows: list<array{name: string, text: string|null, price: string}>}> */
    private function addOns(): array
    {
        $groups = ['content' => [], 'room' => []];
        foreach ($this->list->features as $feature) {
            if ($feature['price'] === null || $feature['price'] < 1 || $feature['base']) {
                continue;
            }
            $price = '+'.$this->perMonth($feature['price']);
            foreach ($feature['tiers'] as $tier) {
                $price .= self::t('price_page.from_unit', ['n' => $this->number($tier['from']), 'price' => $this->money($tier['vnd'])]);
            }
            $groups[$feature['counted'] ? 'room' : 'content'][] = ['name' => $feature['name'], 'text' => $feature['fit'], 'price' => $price];
        }

        $shown = [];
        foreach ($groups as $key => $rows) {
            if ($rows !== []) {
                $shown[] = ['title' => self::t("price_page.add_group.{$key}"), 'rows' => $rows];
            }
        }

        return $shown;
    }

    /** @return list<array{title: string, rows: list<array{name: string, price: string}>}> the AI packs: by the month, then once */
    private function packs(): array
    {
        $groups = [];
        foreach ($this->list->packs as $pack) {
            $title = match ($pack['months']) {
                null => self::t('price_page.pack.monthly'),
                0 => self::t('price_page.pack.once'),
                default => self::t('price_page.pack.once_for', ['n' => $this->number($pack['months'])]),
            };
            $groups[$title][$pack['book']][] = [
                'name' => self::t('price_page.pack.'.($pack['book'] === 'images' ? 'images' : 'words'), ['n' => $this->number($pack['units'])]),
                'price' => $pack['months'] === null ? $this->perMonth($pack['price']) : $this->money($pack['price']),
            ];
        }

        $shown = [];
        foreach ($groups as $title => $books) {
            krsort($books); // words, then images
            $shown[] = ['title' => (string) $title, 'rows' => array_merge(...array_values($books))];
        }

        return $shown;
    }

    /** @return list<array{title: string, items: list<array{name: string, price: string, unit: string, fit: string|null, can: list<string>, tiers: list<array{0: string, 1: string}>, button: Button|null}>}> */
    private function services(): array
    {
        $groups = ['once' => [], 'monthly' => [], 'quote' => []];
        foreach ($this->list->services as $service) {
            $groups[$service['state'] === 'quote' ? 'quote' : ($service['recurrence'] === 'monthly' ? 'monthly' : 'once')][] = [
                'name' => $service['name'].($service['state'] === 'soon' ? ' ('.self::t('price_page.soon').')' : ''),
                'price' => match (true) {
                    $service['state'] === 'soon' => self::t('price_page.soon_badge'),
                    $service['price'] === null => self::t('price_page.by_quote'),
                    $service['from'] => self::t('price_page.from', ['price' => $this->money($service['price'])]),
                    default => $this->money($service['price']),
                },
                // a price level is per piece (an article, a product): «/tháng» after it would read as a flat fee
                'unit' => match (true) {
                    $service['price'] === null, $service['state'] === 'soon' => '',
                    $service['recurrence'] !== 'monthly' => self::t('price_page.once'),
                    $service['from'] || $service['minimum'] !== null => '',
                    default => self::t('price_page.per_month'),
                },
                'fit' => $service['fit'], 'can' => $service['benefits'], 'tiers' => $this->tiers($service),
                'button' => $this->button(PricePage::supportUrl($service['name']), $service['state'] === 'soon' ? 'notify' : 'ask', $service['name']),
            ];
        }

        $shown = [];
        foreach ($groups as $key => $items) {
            if ($items !== []) {
                $shown[] = ['title' => self::t("price_page.service_group.{$key}"), 'items' => $items];
            }
        }

        return $shown;
    }

    /**
     * @param  ServiceRow  $service
     * @return list<array{0: string, 1: string}>
     */
    private function tiers(array $service): array
    {
        $rows = array_map(fn (array $tier): array => [$tier['name'], match (true) {
            $tier['soon'] => self::t('price_page.soon_badge'),
            $tier['price'] === null => self::t('price_page.by_quote'),
            default => $this->money($tier['price']),
        }], $service['tiers']);
        if ($service['minimum'] !== null) {
            $rows[] = [self::t('price_page.minimum'), $this->number($service['minimum'])];
        }
        foreach ($service['quantity_steps'] as [$from, $bp]) {
            $rows[] = [self::t('price_page.from_quantity', ['n' => $this->number($from)]), '−'.$this->percent($bp)];
        }
        foreach ($service['commitment_steps'] as [$months, $bp]) {
            $rows[] = [self::t('price_page.commitment', ['n' => $this->number($months)]), '−'.$this->percent($bp)];
        }

        return $rows;
    }

    /** @return list<array{q: string, a: string}> */
    private function faq(): array
    {
        $open = $this->list->checkoutOpen;
        $words = self::t('price_page.faq.words_a').($open && $this->list->packs !== [] ? ' '.self::t('price_page.faq.words_more') : '');
        $faq = [
            ['q' => self::t('price_page.faq.pay_q'), 'a' => self::t('price_page.faq.pay_a')],
            ['q' => self::t('price_page.faq.invoice_q'), 'a' => self::t('price_page.faq.invoice_a', ['vat' => $this->vatNote()])],
            ['q' => self::t('price_page.faq.missing_q'), 'a' => self::t($open ? 'price_page.faq.missing_a' : 'price_page.faq.missing_contact')],
            ['q' => self::t('price_page.faq.words_q'), 'a' => $words],
        ];

        $limits = $this->list->trial['limits'] ?? null;
        if ($limits !== null) {
            $answer = [self::t('price_page.faq.trial_a', ['limits' => implode(', ', $this->trialLimits($limits))]),
                self::t('price_page.trial.where'), self::t('price_page.faq.trial_leave')];
            if (config('trial.idle_pause_enabled') === true) {
                $answer[] = self::t('price_page.faq.trial_idle', ['n' => $this->number(Cast::int(config('trial.idle_pause_days')))]);
            }
            $faq[] = ['q' => self::t('price_page.faq.trial_q'), 'a' => implode(' ', $answer)];
        }

        $pages = self::t('price_page.faq.pages_a');
        foreach ($this->list->plans as $plan) {
            if ($plan['state'] === 'sale' && ($plan['limits']['pages'] ?? 0) > 1 && ($plan['limits']['posts'] ?? null) === null) {
                $pages .= ' '.self::t('price_page.faq.pages_limit', ['plan' => $plan['name'], 'n' => $this->number($plan['limits']['pages'])]);

                break;
            }
        }
        $faq[] = ['q' => self::t('price_page.faq.pages_q'), 'a' => $pages];

        $storage = self::t('price_page.faq.storage_a');
        foreach ($this->list->features as $feature) {
            if ($feature['adds_mb'] !== null && $feature['price'] !== null) {
                $storage .= ' '.self::t('price_page.faq.storage_more', ['price' => $this->money($feature['price']), 'size' => $this->size($feature['adds_mb'])]);

                break;
            }
        }
        $faq[] = ['q' => self::t('price_page.faq.storage_q'), 'a' => $storage];
        $faq[] = ['q' => self::t('price_page.faq.change_q'), 'a' => self::t('price_page.faq.change_a', ['n' => $this->number(CatalogSettings::noticeDays())])];

        return $faq;
    }

    private function description(): string
    {
        $prices = array_filter(array_column($this->list->plans, 'monthly'), is_int(...));

        return ($prices === []
            ? self::t('price_page.description', ['brand' => PricePage::brand()['name']])
            : self::t('price_page.description_from', ['brand' => PricePage::brand()['name'], 'price' => $this->perMonth(min($prices))])).' '.$this->vatNote();
    }

    /**
     * The plans on sale for search engines: a Product each, an Offer per period, before VAT; «in stock» only
     * while a customer can buy one by themselves.
     */
    private function jsonLd(): string
    {
        $url = PricePage::url(app()->getLocale());
        $stock = $this->list->checkoutOpen ? 'https://schema.org/InStock' : null;
        $offer = static function (int $vnd, string $unit, ?string $until) use ($url, $stock): array {
            return array_filter([
                '@type' => 'Offer', 'url' => $url, 'price' => $vnd, 'priceCurrency' => 'VND',
                'availability' => $stock, 'priceValidUntil' => $until,
                'priceSpecification' => [
                    '@type' => 'UnitPriceSpecification', 'price' => $vnd, 'priceCurrency' => 'VND',
                    'valueAddedTaxIncluded' => false, 'billingDuration' => 1, 'unitCode' => $unit,
                ],
            ], static fn (mixed $value): bool => $value !== null);
        };

        $products = [];
        foreach ($this->list->plans as $plan) {
            if ($plan['state'] !== 'sale' || $plan['monthly'] === null) {
                continue;
            }
            // the last whole day of this price, by the clock its next price is dated in; today when that starts today
            $until = $plan['until'] === null ? null
                : max($plan['until']->setTimezone(PricingConsole::TIMEZONE)->subDay()->format('Y-m-d'), $this->list->at->setTimezone(PricingConsole::TIMEZONE)->format('Y-m-d'));
            $offers = [$offer($plan['monthly'], 'MON', $until)];
            if ($plan['yearly'] !== null) {
                $offers[] = $offer($plan['yearly'], 'ANN', $until);
            }
            $products[] = array_filter([
                '@type' => 'Product', 'name' => $plan['name'], 'description' => $plan['fit'],
                'brand' => ['@type' => 'Brand', 'name' => PricePage::brand()['name']], 'offers' => $offers,
            ], static fn (mixed $value): bool => $value !== null);
        }

        // <, >, & and quotes as \u escapes: a name can never close the script element it is printed in
        return json_encode(['@context' => 'https://schema.org', '@graph' => $products],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    }
}
