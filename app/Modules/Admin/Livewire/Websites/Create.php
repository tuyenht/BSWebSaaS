<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Websites;

use App\Modules\Admin\Errors\SupportChannels;
use App\Modules\Admin\Support\Billing\OrderText;
use App\Modules\Admin\Support\Sites\NewWebsiteAddress;
use App\Modules\Admin\Support\Sites\NewWebsitePlans;
use App\Modules\Admin\Support\Sites\SiteWizard;
use App\Modules\Billing\Actions\OpenCheckout;
use App\Modules\Billing\Actions\QuoteSiteComposition;
use App\Modules\Billing\Exceptions\QuoteRefused;
use App\Modules\Billing\Support\BankName;
use App\Modules\Billing\Support\CheckoutSwitch;
use App\Modules\Billing\Support\CustomerBilling;
use App\Modules\Billing\Support\Quote;
use App\Modules\Billing\Support\TransferAccount;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Contracts\PaidWebsiteStarter;
use App\Modules\Shared\Sites\PaidWebsite;
use App\Modules\Shared\Sites\PaidWebsiteOrder;
use App\Modules\Shared\Sites\PaidWebsiteRefused;
use App\Modules\Shared\Sites\PaidWebsiteRun;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Throwable;

/**
 * «Tạo website mới»: the customer's account owner orders a further website on a ready paid plan, from the admin of
 * one it has: its details, the plan, the confirmation, then the order to pay by transfer. PaidWebsiteStarter makes
 * the website and its order, outside this request; the page only asks how that is coming along.
 *
 * Who may order is asked again by every method and every draw (access()), and by the starter. What the browser may
 * write is put in shape after each write (tidy()): text of a bounded length or one of the values offered. The step,
 * the price, the order and why the last press was refused are never written by the browser: the total sent with the
 * order is the one of the quote on the screen, and the plan and term are that quote's.
 *
 * The run's reference is the one thing kept in the address, so a reload goes on with it. The invoice details are
 * personal data: they are in the page's fields only, never in the address, a log or the browser's storage.
 *
 * @phpstan-import-type PlanCard from NewWebsitePlans
 *
 * @phpstan-type ShownQuote array{plan: string, cycle: string, name: string, net: int, vat: int, amount: int, rate: int|null}
 */
#[Layout('admin::layouts.app')]
final class Create extends Component
{
    public const int NAME_MAX = 80;

    private const int NAME_MIN = 2;

    /** Longer than any invoice detail may be, so one too long is refused in words, not cut in silence. */
    private const int DETAIL_MAX = 500;

    /** The invoice details as the server names them, with the field each is typed in: a person's, a company's. */
    private const array PERSON = ['buyer_name' => 'personName', 'invoice_email' => 'personEmail'];

    private const array COMPANY = ['buyer_name' => 'companyName', 'tax_code' => 'companyTax', 'address' => 'companyAddress', 'invoice_email' => 'companyEmail'];

    /** The run under way or done (a ulid), or nothing. */
    #[Url(as: 'run', history: false, except: '')]
    public mixed $run = '';

    public mixed $name = '';

    public mixed $address = '';

    public mixed $industry = 'fdi';

    public mixed $domain = 'later';

    /** The plan picked; nothing while the one suggested stands. */
    public mixed $planCode = '';

    public mixed $cycle = 'monthly';

    public mixed $company = false;

    public mixed $personName = '';

    public mixed $personEmail = '';

    public mixed $companyName = '';

    public mixed $companyTax = '';

    public mixed $companyAddress = '';

    public mixed $companyEmail = '';

    #[Locked]
    public int $step = 1;

    /** The address was typed: the name suggests none any more. */
    #[Locked]
    public bool $addressTyped = false;

    /** The company's details are stored, so they are shown with «Sửa» rather than asked for. */
    #[Locked]
    public bool $companyKnown = false;

    #[Locked]
    public bool $editing = false;

    /** @var ShownQuote|array{} the price on the screen; none before the last step */
    #[Locked]
    public array $quote = [];

    /** Why the last press made nothing (one of PaidWebsiteRefused's reasons), or nothing. */
    #[Locked]
    public string $refusal = '';

    /** How far the run is (one of PaidWebsiteRun's states). */
    #[Locked]
    public string $state = '';

    /** The order to be paid (a ulid), or nothing. */
    #[Locked]
    public string $order = '';

    /** That order is the one this page's run ended with, not one found waiting. */
    #[Locked]
    public bool $made = false;

    /** The invoice details stored could not be read: nothing is ordered, or it would replace them unseen. */
    #[Locked]
    public bool $buyerUnread = false;

    /** @var list<PlanCard>|false|null for this request only: false when they cannot be read */
    protected array|false|null $cards = null;

    public function mount(): void
    {
        $this->tidy();
        if ($this->access() !== null) {
            return;
        }
        $this->fillBuyer();
        if ($this->run !== '') {
            $this->follow(false);
        }
        if ($this->run === '') {
            $this->order = $this->waiting()->order ?? '';
        }
    }

    public function updated(string $property): void
    {
        $this->tidy();
        $this->resetErrorBag($property);
        if ($property === 'name' && ! $this->addressTyped) {
            $this->address = NewWebsiteAddress::suggested(self::text($this->name));
            $this->resetErrorBag('address');
        } elseif ($property === 'address') {
            $this->addressTyped = true;
        } elseif ($property === 'industry') {
            $this->planCode = '';
        } elseif ($property === 'company') {
            $this->editing = false;
            $this->resetErrorBag();
        } elseif ($property === 'run' && $this->run !== '') {
            $this->order = '';
            $this->follow(false);
        }
    }

    /** «Chọn gói», then «Tiếp tục»: on only when what this step asks for is there. */
    public function next(): void
    {
        if ($this->access() !== null || ! $this->filling()) {
            return;
        }
        $this->refusal = '';
        if ($this->step === 1) {
            if ($this->detailsStand()) {
                $this->goTo(2);
            }

            return;
        }
        if ($this->step === 2) {
            $plan = NewWebsitePlans::chosen($this->cards() ?: [], self::text($this->planCode));
            if ($plan !== null && $this->ask($plan['code'], $this->cycleOf($plan))) {
                $this->goTo(3);
            }
        }
    }

    public function back(): void
    {
        if ($this->access() !== null || ! $this->filling() || $this->step === 1) {
            return;
        }
        $this->refusal = '';
        $this->goTo($this->step - 1);
    }

    /** «Sửa»: the invoice details in their fields. */
    public function editBuyer(): void
    {
        if ($this->access() === null) {
            $this->editing = true;
            $this->dispatch('nw-focus', at: '[data-nw-buyer] input:not([type=checkbox])');
        }
    }

    /** «Thử lại» where the plans or the stored invoice details could not be read: read again. */
    public function reload(): void
    {
        if ($this->access() === null) {
            if ($this->buyerUnread) {
                $this->fillBuyer();
            }
            $this->dispatch('nw-focus', at: '[data-nw-focus]');
        }
    }

    /** «Tạo website, chờ thanh toán»: at the total on the screen, or nothing is made. */
    public function press(PaidWebsiteStarter $starter): void
    {
        $user = auth()->user();
        if ($this->access() !== null || ! $user instanceof User || ! $this->filling() || $this->step !== 3 || $this->quote === []) {
            return;
        }
        $this->refusal = '';
        $this->resetErrorBag();
        if (! $this->detailsStand()) {
            $this->step = 1;

            return;
        }

        $locale = app(SiteLocale::class)->default();
        try {
            $run = $starter->start($user, new PaidWebsite(
                name: Str::squish(self::text($this->name)),
                hostname: NewWebsiteAddress::host(self::text($this->address)),
                locale: in_array($locale, Cast::arr(config('locales.content')), true) ? $locale : 'vi',
                planCode: $this->quote['plan'],
                cycle: $this->quote['cycle'],
                shownVnd: $this->quote['amount'],
                buyer: $this->buyer($user),
            ));
        } catch (PaidWebsiteRefused $e) {
            $this->refuse($e->reason);

            return;
        } catch (ValidationException $e) {
            $this->refuseBuyer($e);

            return;
        }

        $this->editing = false;
        $this->run = $run->ulid;
        $this->follow(true);
        $this->dispatch('nw-focus', at: '[data-nw-focus]');
    }

    /** Asked again by the page itself: how the run is coming along, or (the draw alone) whether the order still waits. */
    public function look(): void
    {
        if ($this->access() === null && $this->run !== '' && $this->order === '') {
            $this->follow(true);
        }
    }

    /** A new order for the website whose order ran out, at the same address. */
    public function again(): void
    {
        $waiting = $this->access() === null ? $this->waiting($this->order === '' ? null : $this->order) : null;
        if ($waiting === null || ! self::ranOut($waiting)) {
            return;
        }
        $this->startOver();
        $this->name = mb_substr($waiting->name, 0, self::NAME_MAX);
        $this->address = Str::before($waiting->address ?? '', '.'.SiteWizard::base());
        $this->addressTyped = true;
        $this->goTo(1);
    }

    /** Everything entered is dropped: «Bỏ» of the question asked before leaving, and «Tạo website khác». */
    public function discard(): void
    {
        if ($this->access() === null) {
            $this->startOver();
            $this->goTo(1);
        }
    }

    public function render(): View
    {
        $view = view('admin::livewire.websites.create', $this->shown());
        $view->title(Cast::string(__('admin.nw.title')));

        return $view;
    }

    /** @return array<string, mixed> */
    private function shown(): array
    {
        $gate = $this->access();
        if ($gate !== null) {
            return ['mode' => 'gate', 'gate' => $gate, 'owner' => $this->customer()['owner_name']];
        }
        if ($this->order !== '') {
            $order = $this->waiting($this->order);

            return $order === null ? ['mode' => 'over'] : ['mode' => 'order', ...self::payment($order), 'contact' => self::contact()];
        }
        if ($this->run !== '') {
            return ['mode' => 'running', 'percent' => match ($this->state) {
                PaidWebsiteRun::MAKING => 55,
                PaidWebsiteRun::ORDERING => 85,
                default => 20,
            }];
        }
        if (! CheckoutSwitch::enabled()) {
            return ['mode' => 'closed', 'contact' => self::contact()];
        }
        $cards = $this->cards();
        if ($cards === false || $this->buyerUnread) {
            return ['mode' => 'error'];
        }
        $plan = NewWebsitePlans::chosen($cards, self::text($this->planCode));
        if ($plan === null) {
            return ['mode' => 'closed', 'contact' => self::contact()];
        }
        $cycle = $this->cycleOf($plan);
        $quote = $this->step === 3 ? $this->quote : [];

        return [
            'mode' => 'form',
            'cards' => $cards,
            'plan' => $plan,
            'yearly' => $cycle === 'yearly',
            'base' => SiteWizard::base(),
            // an address nobody has given yet is asked for on going on, not told as wrong
            'addressError' => $this->step === 1 && ($this->address !== '' || $this->addressTyped) ? app(NewWebsiteAddress::class)->error(self::text($this->address)) : null,
            'notice' => $this->notice(),
            'contact' => self::contact(),
            'lines' => $quote === [] ? [] : self::lines($quote, $plan),
            'rate' => ($quote['rate'] ?? null) === null ? null : OrderText::rate($quote['rate']),
            'account' => $this->step === 3 ? self::account() : null,
            'days' => OpenCheckout::OPEN_DAYS,
            'asksBuyer' => $this->editing || ($this->company === true ? ! $this->companyKnown : self::text($this->personName) === '' || self::text($this->personEmail) === ''),
            'typed' => self::text($this->name) !== '' || self::text($this->address) !== '',
        ];
    }

    /**
     * Why this member cannot order here, or null: staff in a support session, one without the right to pay on this
     * website, or one who is not the customer's account owner (the new website would be the owner's).
     */
    private function access(): ?string
    {
        if (app(SupportSession::class)->active()) {
            return PaidWebsiteRefused::SUPPORT_SESSION;
        }
        if (! Gate::allows('pay', CustomerBilling::class)) {
            return PaidWebsiteRefused::NOT_ALLOWED;
        }
        $owner = $this->customer()['owner'];

        return match (true) {
            $owner === null => PaidWebsiteRefused::NO_OWNER,
            $owner !== Cast::int(auth()->id()) => PaidWebsiteRefused::OWNER_ONLY,
            default => null,
        };
    }

    /** @return array{owner: int|null, owner_name: string|null} the account owner of the current website's customer */
    private function customer(): array
    {
        $row = DB::table('sites as s')->join('tenants as t', 't.id', '=', 's.tenant_id')->leftJoin('users as u', 'u.id', '=', 't.owner_user_id')
            ->where('s.id', app(CurrentSite::class)->id())->whereNull('s.deleted_at')->whereNull('t.deleted_at')->first(['t.owner_user_id', 'u.name']);

        return ['owner' => $row?->owner_user_id === null ? null : Cast::int($row->owner_user_id), 'owner_name' => $row?->name === null ? null : Cast::string($row->name)];
    }

    /** Nothing is being made and no order waits: the steps are on the screen. */
    private function filling(): bool
    {
        return $this->run === '' && $this->order === '' && ! $this->buyerUnread && CheckoutSwitch::enabled();
    }

    private function goTo(int $step): void
    {
        $this->step = $step;
        if ($step < 3) {
            $this->quote = [];
        }
        $this->dispatch('nw-focus', at: '[data-nw-focus]');
    }

    /** Whether the name and the address can be used; the first that cannot is told and gets the focus. */
    private function detailsStand(): bool
    {
        $short = mb_strlen(Str::squish(self::text($this->name))) < self::NAME_MIN;
        if ($short) {
            $this->addError('name', Cast::string(__('admin.nw.name_short')));
        }
        $wrong = app(NewWebsiteAddress::class)->error(self::text($this->address));
        if ($wrong !== null) {
            $this->addError('address', $wrong);
        }
        if ($short || $wrong !== null) {
            $this->dispatch('nw-focus', at: '[aria-invalid=true]');

            return false;
        }

        return true;
    }

    /** @param  PlanCard  $plan */
    private function cycleOf(array $plan): string
    {
        return $this->cycle === 'yearly' && $plan['months'] !== null ? 'yearly' : 'monthly';
    }

    /** @return list<PlanCard>|false */
    private function cards(): array|false
    {
        return $this->cards ??= self::block(fn (): array => NewWebsitePlans::read(self::text($this->industry), app()->getLocale()));
    }

    /** Puts the price of plan $code on the screen; false, with the reason told, when it has none now. */
    private function ask(string $code, string $cycle): bool
    {
        $this->quote = [];
        $refused = null;
        $quote = self::block(static function () use ($code, $cycle, &$refused): ?Quote {
            try {
                return app(QuoteSiteComposition::class)->plan($code, $cycle, app()->getLocale());
            } catch (QuoteRefused $e) {
                $refused = $e->reason === QuoteRefused::CATALOG_CHANGING ? PaidWebsiteRefused::ERROR : PaidWebsiteRefused::PLAN_NOT_ON_SALE;

                return null;
            }
        });
        if (! $quote instanceof Quote) {
            $this->refusal = $refused ?? PaidWebsiteRefused::ERROR;
            $this->dispatch('nw-focus', at: '[data-nw-notice]');

            return false;
        }
        $this->quote = [
            'plan' => $code, 'cycle' => $cycle, 'name' => $quote->lines[0]->line->label ?? '',
            'net' => $quote->totals['net'], 'vat' => $quote->totals['vat'], 'amount' => $quote->totals['amount'],
            'rate' => $quote->lines[0]->line->vatRateBp ?? null,
        ];

        return true;
    }

    /**
     * How the run is coming along. One that is not this customer's, or no longer kept, is let go: told as
     * unfinished when this page was following it ($known), in silence when it only came with the address.
     */
    private function follow(bool $known): void
    {
        $user = auth()->user();
        $run = $user instanceof User ? app(PaidWebsiteStarter::class)->run($user, self::text($this->run)) : null;
        if ($run === null) {
            $this->run = '';
            if ($known) {
                $this->refuse(PaidWebsiteRefused::ERROR);
            }

            return;
        }
        $this->state = $run->state;
        if ($run->state === PaidWebsiteRun::FAILED) {
            $this->run = '';
            $this->refuse(in_array($run->reason, PaidWebsiteRefused::REASONS, true) ? $run->reason : PaidWebsiteRefused::ERROR);
        } elseif ($run->state === PaidWebsiteRun::DONE) {
            $this->order = $run->order ?? '';
            $this->made = true;
            $this->dispatch('nw-focus', at: '[data-nw-focus]');
        }
    }

    /** Nothing payable was made, for $reason: what was entered stays, and the step where it can be put right opens. */
    private function refuse(string $reason): void
    {
        $this->refusal = $reason;
        $focus = '[data-nw-notice]';
        switch ($reason) {
            case PaidWebsiteRefused::DETAILS:
            case PaidWebsiteRefused::ADDRESS_INVALID:
            case PaidWebsiteRefused::ADDRESS_TAKEN:
                $this->step = 1;
                $field = $reason === PaidWebsiteRefused::DETAILS ? 'name' : 'address';
                $this->addError($field, (new PaidWebsiteRefused($reason))->text());
                $focus = '#nw-'.$field;
                break;
            case PaidWebsiteRefused::PLAN_NOT_ON_SALE:
                $this->step = min($this->step, 2);
                $this->quote = [];
                break;
            case PaidWebsiteRefused::TOTAL_CHANGED:
                if ($this->quote !== [] && ! $this->ask($this->quote['plan'], $this->quote['cycle'])) {
                    $this->step = 2;
                }
                break;
            case PaidWebsiteRefused::BUYER:
                $this->editing = true;
                break;
            case PaidWebsiteRefused::WAITING:
                $this->order = $this->waiting()->order ?? '';
                $this->made = false;
                break;
        }
        if ($this->quote === [] && $this->step === 3) {
            $this->step = 1; // a run read after a reload: nothing entered is known any more
        }
        $this->dispatch('nw-focus', at: $focus);
    }

    /** Each invoice detail refused, told at the field it was typed in. */
    private function refuseBuyer(ValidationException $e): void
    {
        $fields = $this->company === true ? self::COMPANY : self::PERSON;
        $this->editing = true;
        foreach ($e->errors() as $key => $words) {
            // one with no field here (the kind; a person's stored tax code or address) is told at the first
            $this->addError($fields[$key] ?? $fields['buyer_name'], implode(' ', array_filter(Cast::arr($words), is_string(...))));
        }
        $this->dispatch('nw-focus', at: '[aria-invalid=true]');
    }

    /**
     * The invoice details as the server asks for them. A person's stored tax code and address go along as they
     * are: this page does not show them, and leaving them out would empty them on the later invoices.
     *
     * @return array<string, string|null>
     */
    private function buyer(User $user): array
    {
        if ($this->company === true) {
            return ['buyer_kind' => 'company', ...array_map(fn (string $field): string => self::text($this->{$field}), self::COMPANY)];
        }
        $stored = app(CustomerBilling::class)->buyer($user);
        $person = $stored !== null && $stored['buyer_kind'] === 'person' ? $stored : null;

        return [
            'buyer_kind' => 'person', 'buyer_name' => self::text($this->personName), 'tax_code' => $person['tax_code'] ?? null,
            'address' => $person['address'] ?? null, 'invoice_email' => self::text($this->personEmail),
        ];
    }

    /** The invoice details stored for the customer; for one who gave none, the owner as a person. */
    private function fillBuyer(): void
    {
        $user = auth()->user();
        if (! $user instanceof User) {
            return;
        }
        $this->personName = $user->name;
        $this->personEmail = $this->companyEmail = $user->email;
        $stored = self::block(static fn (): ?array => app(CustomerBilling::class)->buyer($user));
        $this->buyerUnread = $stored === false;
        if (! is_array($stored)) {
            return;
        }
        if ($stored['buyer_kind'] === 'company') {
            [$this->company, $this->companyKnown] = [true, true];
            [$this->companyName, $this->companyTax, $this->companyAddress] = [$stored['buyer_name'], $stored['tax_code'] ?? '', $stored['address'] ?? ''];
        } else {
            [$this->personName, $this->personEmail] = [$stored['buyer_name'], $stored['invoice_email']];
        }
        $this->companyEmail = $stored['invoice_email'];
    }

    private function startOver(): void
    {
        $this->reset();
        $this->resetErrorBag();
        $this->fillBuyer();
    }

    private function waiting(?string $order = null): ?PaidWebsiteOrder
    {
        $user = auth()->user();

        return $user instanceof User ? app(PaidWebsiteStarter::class)->waiting($user, $order) : null;
    }

    /** An order past its time to pay that no transfer pays any more. */
    private static function ranOut(PaidWebsiteOrder $order): bool
    {
        return $order->late && $order->transfer === null;
    }

    /**
     * What the last press is told: how it looks, its heading, its words, and what the button does.
     *
     * @return array{color: 'danger'|'warning', icon: string, title: string, text: string, does: 'press'|'contact'|null}|null
     */
    private function notice(): ?array
    {
        if ($this->refusal === '') {
            return null;
        }
        $words = (new PaidWebsiteRefused($this->refusal))->text();
        [$color, $icon, $title, $does] = match ($this->refusal) {
            PaidWebsiteRefused::ADDRESS_TAKEN, PaidWebsiteRefused::ADDRESS_INVALID, PaidWebsiteRefused::DETAILS => ['danger', 'ri-error-warning', 'not_made', null],
            PaidWebsiteRefused::ERROR => ['danger', 'ri-error-warning', 'not_finished', 'press'],
            PaidWebsiteRefused::RUNNING => ['warning', 'ri-time', 'not_made', 'press'],
            PaidWebsiteRefused::BUYER, PaidWebsiteRefused::OVER_LIMIT => ['warning', 'ri-information', 'not_made', null],
            PaidWebsiteRefused::WAITING => ['warning', 'ri-time', 'no_order', null],
            PaidWebsiteRefused::TOTAL_CHANGED => ['warning', 'ri-price-tag-3', 'price_changed', null],
            PaidWebsiteRefused::PLAN_NOT_ON_SALE => ['warning', 'ri-price-tag-3', 'cannot_buy', null],
            default => ['warning', 'ri-bank-card', 'cannot_buy', 'contact'],
        };
        if ($this->refusal === PaidWebsiteRefused::TOTAL_CHANGED && $this->step === 3) {
            $words = Cast::string(__('admin.nw.price_changed_text'));
        }

        return ['color' => $color, 'icon' => $icon, 'title' => Cast::string(__('admin.nw.'.$title)), 'text' => $words,
            'does' => $does === 'press' && $this->step !== 3 ? null : $does];
    }

    /**
     * What the price is made of, line by line. The month and the months given are told only when they are the quote's.
     *
     * @param  ShownQuote  $quote
     * @param  PlanCard  $plan
     * @return list<array{0: string, 1: string}>
     */
    private static function lines(array $quote, array $plan): array
    {
        $lines = [];
        $months = $plan['months'];
        if ($quote['cycle'] === 'yearly' && $months !== null && $quote['plan'] === $plan['code'] && $quote['net'] === $plan['monthly'] * $months) {
            $lines[] = [$quote['name'], Cast::string(__('admin.nw.per_month', ['price' => OrderText::vnd($plan['monthly'])]))];
            $lines[] = [Cast::string(__('admin.nw.line_year', ['n' => $months])), '−'.OrderText::vnd($plan['monthly'] * (12 - $months))];
        } else {
            $price = OrderText::vnd($quote['net']);
            $lines[] = [$quote['name'], $quote['cycle'] === 'yearly' ? $price : Cast::string(__('admin.nw.per_month', ['price' => $price]))];
        }
        $lines[] = [Cast::string(__('admin.nw.line_net')), OrderText::vnd($quote['net'])];
        $lines[] = [$quote['rate'] === null ? Cast::string(__('admin.bl.vat')) : Cast::string(__('admin.nw.line_vat', ['rate' => OrderText::rate($quote['rate'])])), '+'.OrderText::vnd($quote['vat'])];

        return $lines;
    }

    /** Where the money will be sent, in one line; null while no account receives it. */
    private static function account(): ?string
    {
        $to = TransferAccount::current();

        return $to === null ? null : implode(' · ', [BankName::of($to->bankBin) ?? $to->bankBin, trim(chunk_split($to->accountNumber, 4, ' ')), $to->accountName]);
    }

    /** @return array<string, mixed> */
    private static function payment(PaidWebsiteOrder $order): array
    {
        $to = $order->transfer;
        $bank = $to === null ? '' : BankName::of($to->bankBin) ?? $to->bankBin;
        $admin = $order->address === null ? null : request()->getScheme().'://'.$order->address;

        return [
            'due' => $order,
            'ranOut' => self::ranOut($order),
            'qr' => $order->qrSvg === null ? null : 'data:image/svg+xml;base64,'.base64_encode($order->qrSvg),
            'transfer' => $to === null ? [] : [
                ['key' => 'bank', 'value' => $bank, 'copy' => $bank, 'mono' => false],
                ['key' => 'account', 'value' => trim(chunk_split($to->accountNumber, 4, ' ')), 'copy' => $to->accountNumber, 'mono' => true],
                ['key' => 'holder', 'value' => $to->accountName, 'copy' => $to->accountName, 'mono' => false],
                ['key' => 'amount', 'value' => OrderText::vnd($to->amountVnd), 'copy' => (string) $to->amountVnd, 'mono' => false],
                ['key' => 'content', 'value' => $to->content, 'copy' => $to->content, 'mono' => true],
            ],
            'adminUrl' => $admin === null ? null : $admin.route('admin.dashboard', absolute: false),
            'billingUrl' => $admin === null ? null : $admin.route('admin.billing.index', absolute: false),
        ];
    }

    private static function contact(): string
    {
        $support = SupportChannels::all();

        return $support['mailto'] !== '' ? $support['mailto'] : $support['tel'];
    }

    /** Everything the browser may write, in the shape the rest of this class reads it. */
    private function tidy(): void
    {
        $this->run = is_string($this->run) && preg_match('/\A[0-9A-Za-z]{26}\z/', $this->run) === 1 ? $this->run : '';
        $this->name = mb_substr(self::text($this->name), 0, self::NAME_MAX);
        $this->address = mb_strtolower(trim(mb_substr(self::text($this->address), 0, 80)));
        $this->industry = isset(NewWebsitePlans::INDUSTRIES[self::text($this->industry)]) ? $this->industry : 'fdi';
        $this->domain = $this->domain === 'now' ? 'now' : 'later';
        $this->planCode = mb_substr(self::text($this->planCode), 0, 64);
        $this->cycle = $this->cycle === 'yearly' ? 'yearly' : 'monthly';
        $this->company = $this->company === true;
        foreach ([...array_values(self::PERSON), ...array_values(self::COMPANY)] as $field) {
            $this->{$field} = mb_substr(self::text($this->{$field}), 0, self::DETAIL_MAX);
        }
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    /**
     * What $read gives, or false when it cannot be read: in a savepoint, so that a failed query leaves the
     * request's transaction usable.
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
}
