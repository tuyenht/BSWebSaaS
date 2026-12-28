<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Websites;

use App\Modules\Admin\Errors\SupportChannels;
use App\Modules\Admin\Support\Billing\OrderText;
use App\Modules\Admin\Support\PricePage;
use App\Modules\Admin\Support\Sites\AskForNewWebsite;
use App\Modules\Admin\Support\Sites\NewWebsiteAddress;
use App\Modules\Admin\Support\Sites\NewWebsiteCustom;
use App\Modules\Admin\Support\Sites\NewWebsitePlans;
use App\Modules\Admin\Support\Sites\NewWebsiteServices;
use App\Modules\Admin\Support\Sites\SiteWizard;
use App\Modules\Billing\Actions\OpenCheckout;
use App\Modules\Billing\Actions\QuoteSiteComposition;
use App\Modules\Billing\Actions\SaveBillingAccount;
use App\Modules\Billing\Exceptions\QuoteRefused;
use App\Modules\Billing\Support\BankName;
use App\Modules\Billing\Support\CheckoutSwitch;
use App\Modules\Billing\Support\CustomerBilling;
use App\Modules\Billing\Support\CustomPlanOffer;
use App\Modules\Billing\Support\OrderStanding;
use App\Modules\Billing\Support\PublicPriceList;
use App\Modules\Billing\Support\Quote;
use App\Modules\Billing\Support\QuoteLine;
use App\Modules\Billing\Support\TransferAccount;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Contracts\PaidWebsiteStarter;
use App\Modules\Shared\Sites\PaidWebsite;
use App\Modules\Shared\Sites\PaidWebsiteEnd;
use App\Modules\Shared\Sites\PaidWebsiteOrder;
use App\Modules\Shared\Sites\PaidWebsiteRefused;
use App\Modules\Shared\Sites\PaidWebsiteRun;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Support\CustomerWebsites;
use Carbon\CarbonImmutable;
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
 * «Tạo website mới»: the customer's account owner orders a further website on a ready paid plan, or on one put
 * together from it (features added or left out, paid by the month), from the admin of one it has: its details, the plan, the confirmation, then the order to pay by transfer. PaidWebsiteStarter makes
 * the website and its order, outside this request; the page only asks how that is coming along.
 *
 * Who may order is asked again by every method and every draw (access()), and by the starter. What the browser may
 * write is put in shape after each write (tidy()): text of a bounded length or one of the values offered. The step,
 * the price, the order and why the last press was refused are never written by the browser: the total sent with the
 * order is the one of the quote on the screen, and the plan or features and the term are that quote's. What is
 * ticked is put in shape against the catalog before anything is priced (settle()); the catalog itself, which holds
 * costs, is read per request and never kept.
 *
 * The invoice details sent take the place of the stored ones on every later invoice, so they are sent only while
 * what is stored is what this page showed (or what its own last press sent): changed elsewhere since, they are
 * shown again and nothing is sent.
 *
 * The run's reference is the one thing kept in the address, so a reload goes on with it. The invoice details are
 * personal data: they are in the page's fields only, never in the address, a log or the browser's storage.
 *
 * A new website may start with the look of another one of the customer's (CustomerWebsites), whose names only the
 * account owner is shown. The starter asks again whether the one picked is the customer's.
 *
 * The free plan may be picked instead, never by the page itself: no price, no invoice details, no order. Whether this
 * customer may still have it, at the address typed, is the starter's to say (PaidWebsiteStarter::trialRefusal()), read
 * with the second step alone and asked again by the press; the website is then told as made once it is open.
 *
 * The order to pay has a payment request to print or keep as a PDF, on this page and by the browser's own print.
 *
 * The services ticked are a request for a quote beside the order (NewWebsiteServices), never a part of it. A
 * member who may not order is offered to ask the account owner to (AskForNewWebsite).
 *
 * @phpstan-import-type PlanCard from NewWebsitePlans
 * @phpstan-import-type CustomBlock from NewWebsiteCustom
 *
 * @phpstan-type Buyer array{buyer_kind: string, buyer_name: string, tax_code: string|null, address: string|null, invoice_email: string}
 * @phpstan-type ShownQuote array{plan: string, features: array<string, int>, cycle: string, name: string, lines: list<array{0: string, 1: string}>, net: int, vat: int, amount: int, rate: int|null, trial?: bool}
 */
#[Layout('admin::layouts.app')]
final class Create extends Component
{
    public const int NAME_MAX = 80;

    private const int NAME_MIN = 2;

    /** The websites offered to copy the look from; more than a customer has. */
    private const int LOOKS_MAX = 100;

    /** Longer than any invoice detail may be, so one too long is refused in words, not cut in silence. */
    private const int DETAIL_MAX = 500;

    /** The invoice details as the server names them, with the field each is typed in: a person's, a company's. */
    private const array PERSON = ['buyer_name' => 'personName', 'invoice_email' => 'personEmail'];

    private const array COMPANY = ['buyer_name' => 'companyName', 'tax_code' => 'companyTax', 'address' => 'companyAddress', 'invoice_email' => 'companyEmail'];

    /** Beside PaidWebsiteRefused's reasons: the stored invoice details were changed since the page showed them. */
    public const string BUYER_CHANGED = 'buyer_changed';

    /** The reasons a run ends with that leave no website of this customer at its address. */
    private const array NOTHING_MADE = [PaidWebsiteRefused::ADDRESS_TAKEN, PaidWebsiteRefused::ADDRESS_INVALID, PaidWebsiteRefused::DETAILS,
        PaidWebsiteRefused::OVER_LIMIT];

    /** The run under way or done (a ulid), or nothing. */
    #[Url(as: 'run', history: false, except: '')]
    public mixed $run = '';

    public mixed $name = '';

    public mixed $address = '';

    public mixed $industry = 'fdi';

    /** The website the new one gets its look from (a ulid), or nothing: the starter look. */
    public mixed $lookFrom = '';

    public mixed $domain = 'later';

    /** The plan picked, or the one suggested once the plans are on the screen; nothing before that. */
    public mixed $planCode = '';

    public mixed $cycle = 'monthly';

    /** How many of each feature are ticked, by NewWebsiteCustom's keys: the plan's own until the customer changes them. */
    public mixed $choice = [];

    /** The codes of the services ticked to be quoted. */
    public mixed $services = [];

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

    /** The name of the customer's own website that ordering at this address goes on with; nothing when it makes a new one. */
    #[Locked]
    public string $website = '';

    /** The address of the run this page follows; nothing when it only came with the page's own address. */
    #[Locked]
    public string $pressed = '';

    /** The address of the last run that failed after it may have made its website: nothing when it is not known here, null when none did. */
    #[Locked]
    public ?string $ran = null;

    /** The ERROR told now is how that run ended, not a price or a press that failed since: only then does a press go on with its website. */
    #[Locked]
    public bool $unfinished = false;

    /** What is ticked is a plan of the customer's own, no longer the ready plan picked. */
    #[Locked]
    public bool $own = false;

    /** The code of the ready plan whose features were ticked last as they are: what a plan of the customer's own starts from. */
    #[Locked]
    public string $startedFrom = '';

    /** A plan was on sale when the plans were last read: the first step, which shows none, does not read them again. */
    #[Locked]
    public bool $plansOpen = false;

    /** The company's details are stored, so they are shown with «Sửa» rather than asked for. */
    #[Locked]
    public bool $companyKnown = false;

    #[Locked]
    public bool $editing = false;

    /** @var ShownQuote|array{} the price on the screen; none before the last step */
    #[Locked]
    public array $quote = [];

    /** Why the last press made nothing (one of PaidWebsiteRefused's reasons, or BUYER_CHANGED), or nothing. */
    #[Locked]
    public string $refusal = '';

    /** The refusal told is of the free trial, which buys nothing. */
    #[Locked]
    public bool $trialRefused = false;

    /** How far the run is (one of PaidWebsiteRun's states). */
    #[Locked]
    public string $state = '';

    /** The order to be paid (a ulid), or nothing. */
    #[Locked]
    public string $order = '';

    /** The website whose look the new one was to get and does not have, as its run or its order tells it; else nothing. */
    #[Locked]
    public string $lookMissed = '';

    /** That order is the one this page's run ended with, not one found waiting. */
    #[Locked]
    public bool $made = false;

    /** The payment request of that order is on the screen, in the order's place. */
    #[Locked]
    public bool $sheet = false;

    /** The website a trial's run made, which is open: its address and its name. */
    #[Locked]
    public string $openAt = '';

    #[Locked]
    public string $openName = '';

    /** The invoice details stored could not be read: nothing is ordered, or it would replace them unseen. */
    #[Locked]
    public bool $buyerUnread = false;

    /** The keyed digest of the stored invoice details this page showed; nothing before they were read. */
    #[Locked]
    public string $buyerSeen = '';

    /** The same of the ones its last press sent, which the run has stored by now or not. */
    #[Locked]
    public string $buyerSent = '';

    /** Whether an order waits could not be read: nothing is entered until it is. */
    #[Locked]
    public bool $orderUnread = false;

    /** @var list<PlanCard>|false|null for this request only: false when they cannot be read */
    protected array|false|null $cards = null;

    /** For this request only: why the free plan cannot be had, '' when it can. */
    protected ?string $trialOff = null;

    /** For this request only: false when it cannot be read. */
    protected CustomPlanOffer|false|null $offer = null;

    /** For this request only: false when it cannot be read. */
    protected PublicPriceList|false|null $priceList = null;

    /** Of this request: what is ticked became the customer's own in it; a plan was picked, which starts from that plan again. */
    protected bool $ticked = false;

    protected bool $planPicked = false;

    /** @var array<string, string> what ticking changed besides, in words, told once */
    protected array $said = [];

    /** The first step offered a look to choose, for the address then typed. */
    #[Locked]
    public bool $looksOffered = false;

    /** For the fields written in this request: who writes them is asked once, however many there are. */
    protected ?bool $writes = null;

    /** @var array{sub: string, error: string|null, website: string|null}|null for this request only: the last address looked up */
    protected ?array $looked = null;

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
        if ($this->run === '' && $this->order === '') {
            $this->findWaiting();
        }
    }

    public function updated(string $property): void
    {
        $this->tidy();
        if (! ($this->writes ??= $this->access() === null)) {
            return;
        }
        $this->resetErrorBag($property);
        if ($property === 'name' && ! $this->addressTyped) {
            $this->address = NewWebsiteAddress::suggested(self::text($this->name));
            $this->resetErrorBag('address');
            $this->lookUp();
        } elseif ($property === 'address') {
            $this->addressTyped = true;
            $this->lookUp();
        } elseif ($property === 'industry') {
            $this->planCode = '';
            $this->own = false;
        } elseif ($property === 'planCode' || $property === 'choice' || str_starts_with($property, 'choice.')) {
            if ($property === 'planCode') {
                $this->planPicked = true;
                $this->own = false;
            } elseif (! $this->own && ! $this->planPicked) {
                $this->own = $this->ticked = true;
            }
            if ($this->refusal === PaidWebsiteRefused::COMPOSITION) {
                $this->refusal = '';
            }
        } elseif ($property === 'company') {
            $this->editing = false;
            $this->resetErrorBag();
        } elseif ($property === 'run' && $this->run !== '') {
            [$order, $pressed] = [$this->order, $this->pressed];
            $this->order = $this->pressed = '';
            if (! $this->follow(false)) {
                [$this->order, $this->pressed] = [$order, $pressed];   // the run named is none of theirs: the page stays with what it had
            } elseif ($this->order !== $order) {
                $this->sheet = false;
            }
        }
    }

    /** «Chọn gói», then «Tiếp tục»: on only when what this step asks for is there. */
    public function next(): void
    {
        if ($this->rightLost() || ! $this->filling()) {
            return;
        }
        $this->refusal = '';
        $this->trialRefused = false;
        if ($this->step === 1) {
            if ($this->detailsStand()) {
                $this->goTo(2);
                $this->pick();
            }

            return;
        }
        if ($this->step === 2) {
            $offer = $this->offer();
            if ($offer === false) {
                return;
            }
            $features = $this->settle($offer);
            if ($this->refusal !== '') {
                $this->dispatch('nw-focus', at: '[data-nw-notice]');

                return;
            }
            if ($features !== null) {
                if ($this->ask('', 'monthly', $features)) {
                    $this->goTo(3);
                }

                return;
            }
            $plan = $this->pick();
            if ($plan !== null && $plan['free']) {
                $this->quote = ['plan' => $plan['code'], 'features' => [], 'cycle' => '', 'name' => $plan['name'], 'lines' => [],
                    'net' => 0, 'vat' => 0, 'amount' => 0, 'rate' => null, 'trial' => true];
                $this->goTo(3);
            } elseif ($plan !== null && $this->ask($plan['code'], $this->cycleOf($plan))) {
                $this->goTo(3);
            }
        }
    }

    public function back(): void
    {
        if ($this->rightLost() || ! $this->filling() || $this->step === 1) {
            return;
        }
        $this->refusal = '';
        $this->goTo($this->step - 1);
    }

    /** «Lấy thêm các việc này»: the ready plan joined with what is ticked, as the tip on the screen tells it. */
    public function takeTip(): void
    {
        $offer = ! $this->rightLost() && $this->filling() && $this->step === 2 ? $this->offer() : false;
        $features = $offer === false ? null : $this->settle($offer);
        $tip = $offer === false || $features === null ? null : $offer->quote($features)['tip'];
        if ($offer !== false && $tip !== null) {
            $this->choice = NewWebsiteCustom::keyed($offer, $tip['features']);
            $this->refusal = '';
            $this->say('tip');
            $this->dispatch('nw-focus', at: '[data-nw-custom]');
        }
    }

    /** «Về đúng gói»: the features of the plan picked, as it is sold. */
    public function asPlan(): void
    {
        if (! $this->rightLost() && $this->filling() && $this->step === 2) {
            $this->own = false;
            $this->refusal = '';
            $this->dispatch('nw-focus', at: '[data-nw-custom]');
        }
    }

    /** «Sửa»: the invoice details in their fields. */
    public function editBuyer(): void
    {
        if (! $this->rightLost()) {
            $this->editing = true;
            $this->dispatch('nw-focus', at: '[data-nw-buyer] input:not([type=checkbox])');
        }
    }

    /** «Thử lại» where something this page needs could not be read: read again. What was typed stays. */
    public function reload(): void
    {
        $user = auth()->user();
        if ($this->rightLost() || ! $user instanceof User) {
            return;
        }
        if ($this->orderUnread) {
            $this->findWaiting();
        }
        if ($this->buyerUnread) {
            $stored = self::stored($user);
            $this->buyerUnread = $stored === false;
            if ($stored !== false && $this->buyerSeen === '') {
                $this->showBuyer($user, $stored);
            }
        }
        if ($this->step === 2) {
            $this->pick();
        }
        $this->dispatch('nw-focus', at: '[data-nw-focus]');
    }

    /** «Tạo website, chờ thanh toán»: at the total on the screen, or nothing is made. */
    public function press(PaidWebsiteStarter $starter): void
    {
        $user = auth()->user();
        if ($this->rightLost() || ! $user instanceof User || ! $this->filling() || $this->step !== 3 || $this->quote === []) {
            return;
        }
        $this->refusal = '';
        $this->resetErrorBag();
        if (! $this->detailsStand()) {
            $this->step = 1;

            return;
        }
        // a page opened before the free plan could be picked has no such word
        $trial = $this->quote['trial'] ?? false;
        $buyer = $trial ? [] : $this->buyerToSend($user);
        if ($buyer === null) {
            return;
        }

        $locale = app(SiteLocale::class)->default();
        try {
            $run = $starter->start($user, new PaidWebsite(
                name: $this->website !== '' ? $this->website : Str::squish(self::text($this->name)),
                hostname: NewWebsiteAddress::host(self::text($this->address)),
                locale: in_array($locale, Cast::arr(config('locales.content')), true) ? $locale : 'vi',
                planCode: $trial ? '' : $this->quote['plan'],
                cycle: $this->quote['cycle'],
                shownVnd: $this->quote['amount'],
                buyer: $buyer,
                composition: $this->quote['features'],
                // the choice is not on the screen for one that is there already: what an earlier run of it was
                // asked for is the starter's to know, after a reload too. One left at «none» is an answer
                lookFrom: match (true) {
                    $this->website !== '' || ! $this->looksOffered => '',
                    self::text($this->lookFrom) === '' => PaidWebsite::NO_LOOK,
                    default => self::text($this->lookFrom),
                },
                trial: $trial,
            ));
        } catch (PaidWebsiteRefused $e) {
            $this->refuse($e->reason);

            return;
        } catch (ValidationException $e) {
            $this->refuseBuyer($e);

            return;
        }

        $this->editing = false;
        $this->buyerSent = $trial ? '' : self::digest(self::asStored(Cast::string($this->customer()['ulid']), $buyer));
        $this->pressed = self::text($this->address);
        $this->run = $run->ulid;
        app(NewWebsiteServices::class)->ask($user, $run->ulid,
            $this->website !== '' ? $this->website : Str::squish(self::text($this->name)),
            NewWebsiteAddress::host(self::text($this->address)), $this->tickedServices());
        $this->follow(true);
        $this->dispatch('nw-focus', at: '[data-nw-focus]');
    }

    /** «Gửi đề nghị cho {chủ}», where this member may not order: a mail to the account owner. */
    public function askOwner(AskForNewWebsite $asking): void
    {
        $user = auth()->user();
        if (! $user instanceof User) {
            return;
        }
        $gate = $this->access();
        $customer = $this->customer();
        if (! $this->asksOwner($gate) || $asking->owner($user, $customer['owner']) === null) {
            // the button was drawn before this changed, and goes away with this answer
            $this->dispatch('bs-toast', text: __('admin.nw.ask_not_now'), tone: 'warn');
            $this->dispatch('nw-focus', at: $gate === null ? '[data-nw-focus]' : '[data-nw-gate]');

            return;
        }
        if ($asking->ask($user, $customer['owner'])) {
            $this->dispatch('bs-toast', text: __('admin.nw.ask_toast', ['owner' => self::ownerName($customer['owner_name'])]));
        }
        $this->dispatch('nw-focus', at: '[data-nw-asked]');
    }

    /** Asked again by the page itself: how the run is coming along, or (the draw alone) whether the order still waits. */
    public function look(): void
    {
        if ($this->access() === null && $this->run !== '' && $this->order === '' && $this->openAt === '') {
            $this->follow(true);
        }
    }

    /** «Tải đề nghị thanh toán (PDF)»: the payment request in the order's place, while the order has one. */
    public function openSheet(): void
    {
        $order = $this->access() === null && $this->order !== '' ? $this->waiting($this->order) : null;
        if ($order instanceof PaidWebsiteOrder && $order->request !== null) {
            $this->sheet = true;
        }
        $this->focusOnWhatStands();
    }

    /** «Quay lại»: from the payment request to its order, on the button that opened it while that is still there. */
    public function closeSheet(): void
    {
        if (! $this->sheet) {
            return;
        }
        $order = $this->access() === null ? $this->waiting($this->order) : null;
        $this->sheet = false;
        if ($order instanceof PaidWebsiteOrder && $order->request !== null) {
            $this->dispatch('nw-focus', at: '[data-nw-sheet-open]');
        } else {
            $this->focusOnWhatStands();
        }
    }

    /** A new order for the website whose order ran out, at the same address, while the server takes one. */
    public function again(): void
    {
        $waiting = $this->access() === null && $this->order !== '' ? $this->waiting($this->order) : null;
        if (! $waiting instanceof PaidWebsiteOrder || ! $waiting->renewable) {
            $this->focusOnWhatStands();

            return;
        }
        $this->startOver();
        $this->name = mb_substr($waiting->name, 0, self::NAME_MAX);
        $this->address = Str::before($waiting->address ?? '', '.'.SiteWizard::base());
        $this->addressTyped = true;
        $this->lookUp();
        $this->goTo(1);
    }

    /** «Tạo website khác», the order being over: what was typed before that order was found waiting is still there. */
    public function another(): void
    {
        if ($this->access() !== null || ! $this->isOver()) {
            $this->focusOnWhatStands();

            return;
        }
        if ($this->refusal !== PaidWebsiteRefused::WAITING) {
            $this->startOver();
        }
        $this->order = $this->run = $this->refusal = '';
        $this->goTo($this->quote === [] ? 1 : 3);
    }

    /** Everything entered is dropped: «Bỏ» of the question asked before leaving. */
    public function discard(): void
    {
        if (! $this->rightLost() && ($this->filling() || $this->isOver())) {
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
            $customer = $this->customer();

            return ['mode' => 'gate', 'gate' => $gate, 'owner' => $customer['owner_name'], 'ask' => $this->asking($gate, $customer)];
        }
        if ($this->orderUnread) {
            return self::unread('admin.nw.error_order');
        }
        if ($this->order !== '') {
            $order = $this->waiting($this->order);
            if ($order === false) {
                return self::unread('admin.nw.error_order');
            }
            if ($this->sheet && $order?->request === null) {
                // paid, cancelled or late meanwhile: nobody is left with a paper that asks for its money
                $this->sheet = false;
                $this->dispatch('nw-focus', at: '[data-nw-focus]');
            }

            return $order === null ? ['mode' => 'over', ...$this->ended()] : ['mode' => 'order', ...self::payment($order), 'paper' => $this->sheet ? self::paper($order) : null, 'refused' => $this->refusal === PaidWebsiteRefused::WAITING, 'contact' => self::contact(),
                'servicesSent' => $this->run === '' ? null : NewWebsiteServices::sent(self::text($this->run))];
        }
        if ($this->run !== '' && $this->openAt !== '') {
            $list = $this->priceList();
            $trial = $list === false ? null : $list->trial;

            return ['mode' => 'opened', 'adminUrl' => self::adminOf($this->openAt, true, 'admin.dashboard'), 'text' => $trial === null ? '' : NewWebsitePlans::trialText($trial, true),
                'contact' => self::contact(), 'servicesSent' => NewWebsiteServices::sent(self::text($this->run))];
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
        if ($this->buyerUnread) {
            return self::unread('admin.nw.error_buyer');
        }
        // the first step shows no plan: once one was seen on sale, its keys do not read the price list
        $cards = $this->step === 1 && $this->plansOpen ? [] : $this->cards();
        if ($cards === false) {
            return self::unread('admin.nw.error_title');
        }
        $quote = $this->step === 3 ? $this->quote : [];
        // the last step tells what its price is for, whatever plan the browser marks since
        $plan = NewWebsitePlans::chosen($cards, ($quote['plan'] ?? '') === '' ? self::text($this->planCode) : $quote['plan']);
        if ($plan === null && ! ($this->step === 1 && $this->plansOpen)) {
            return ['mode' => 'closed', 'contact' => self::contact()];
        }
        $custom = null;
        $offer = $this->step === 2 ? $this->offer() : null;
        if ($offer === false) {
            return self::unread('admin.nw.error_title');
        }
        if ($offer !== null) {
            $features = $this->settle($offer);
            $plan = NewWebsitePlans::chosen($cards, self::text($this->planCode));
            $start = $plan === null ? null : $offer->startFrom($plan['code']);
            $custom = $offer->sellable && ($features ?? $start) !== null ? NewWebsiteCustom::block($offer, $features ?? $start, $features !== null) : null;
        }
        $free = $quote['trial'] ?? false;
        $account = $this->step === 3 && ! $free ? self::block(self::account(...)) : null;
        if ($account === false) {
            return self::unread('admin.nw.error_account');
        }

        $looks = $this->looks();

        // the plans just read it: the services cost no read of their own
        $list = $this->step === 1 ? false : $this->priceList();
        $services = $list === false ? [] : NewWebsiteServices::rows($list);
        // the free plan has no term: the other cards keep the one picked
        $term = $plan !== null && $plan['free'] ? NewWebsitePlans::chosen($cards, '') : $plan;

        return [
            'mode' => 'form',
            'looks' => $looks,
            'serviceRows' => $this->step === 2 ? $services : [],
            'pricePage' => $this->step === 2 && PricePage::enabled() ? PricePage::url(app()->getLocale()) : null,
            'cards' => $cards,
            'plan' => $plan,
            'months' => $term['months'] ?? null,
            'yearly' => $term !== null && $this->cycleOf($term) === 'yearly',
            'free' => $free,
            'freeText' => $free && $list !== false && $list->trial !== null ? NewWebsitePlans::trialText($list->trial) : '',
            'base' => SiteWizard::base(),
            // an address nobody has given yet is asked for on going on, not told as wrong
            'addressError' => $this->step === 1 && ($this->address !== '' || $this->addressTyped) ? $this->lookUp()['error'] : null,
            'addressNote' => $this->addressNote(),
            // told at the features themselves while they are on the screen
            'notice' => $custom !== null && $this->refusal === PaidWebsiteRefused::COMPOSITION ? null : $this->notice(),
            'contact' => self::contact(),
            'custom' => $custom,
            'fixed' => $offer?->sellable === true && $custom === null,
            'offReasons' => array_map(static fn (array $card): string => $card['off'] === '' ? '' : (new PaidWebsiteRefused($card['off']))->text(), array_column($cards, null, 'code')),
            'customRefused' => $custom['refusal'] ?? ($custom !== null && $this->refusal === PaidWebsiteRefused::COMPOSITION ? (new PaidWebsiteRefused($this->refusal))->text() : null),
            'said' => array_values($this->said),
            'lines' => $quote === [] || $plan === null ? [] : self::lines($quote, $plan, array_values(NewWebsiteServices::chosen($services, $this->tickedServices()))),
            'rate' => ($quote['rate'] ?? null) === null ? null : OrderText::rate($quote['rate']),
            'account' => $account,
            'days' => OpenCheckout::OPEN_DAYS,
            'asksBuyer' => $this->editing || ($this->company === true ? ! $this->companyKnown : self::text($this->personName) === '' || self::text($this->personEmail) === ''),
            'foot' => $offer !== null && $custom !== null && $custom['own']
                ? implode(' · ', array_filter([$offer->name ?? '', $custom['figures']['price'] ?? ''])) : $this->foot($quote, $plan),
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

    /** @return array{ulid: string|null, owner: int|null, owner_name: string|null} the current website's customer and its account owner */
    private function customer(): array
    {
        $row = DB::table('sites as s')->join('tenants as t', 't.id', '=', 's.tenant_id')->leftJoin('users as u', 'u.id', '=', 't.owner_user_id')
            ->where('s.id', app(CurrentSite::class)->id())->whereNull('s.deleted_at')->whereNull('t.deleted_at')->first(['t.ulid', 't.owner_user_id', 'u.name']);

        return ['ulid' => $row?->ulid === null ? null : Cast::string($row->ulid), 'owner' => $row?->owner_user_id === null ? null : Cast::int($row->owner_user_id), 'owner_name' => $row?->name === null ? null : Cast::string($row->name)];
    }

    /** Whether a member refused for $gate is one the account owner can order for. */
    private function asksOwner(?string $gate): bool
    {
        return $gate === PaidWebsiteRefused::NOT_ALLOWED || $gate === PaidWebsiteRefused::OWNER_ONLY;
    }

    /**
     * The button that asks the account owner, or the day it was pressed; null where neither belongs.
     *
     * @param  array{owner: int|null, owner_name: string|null, ...}  $customer
     * @return array{owner: string, sentOn: string|null}|null
     */
    private function asking(string $gate, array $customer): ?array
    {
        $user = auth()->user();
        $asking = app(AskForNewWebsite::class);
        if (! $user instanceof User || ! $this->asksOwner($gate) || $asking->owner($user, $customer['owner']) === null) {
            return null;
        }
        $at = $asking->askedOn($user);

        return ['owner' => self::ownerName($customer['owner_name']), 'sentOn' => $at === null ? null : app(SiteTime::class)->day($at, app()->getLocale())];
    }

    /** The owner's name, or words for them: never their address. */
    private static function ownerName(?string $name): string
    {
        return trim((string) $name) !== '' ? trim((string) $name) : Cast::string(__('admin.nw.ask_owner'));
    }

    /**
     * The websites whose look the new one may start with, while that is asked: on the first step, and only for a
     * website that is not there yet. One picked that is not among them is dropped, as the select then shows it.
     *
     * @return list<array{ulid: string, name: string}>
     */
    private function looks(): array
    {
        if ($this->step !== 1 || $this->website !== '') {
            return [];
        }
        $looks = self::block(static fn (): array => CustomerWebsites::of(Cast::int(app(CurrentSite::class)->id()), self::LOOKS_MAX)) ?: [];
        $this->looksOffered = $looks !== [];
        if (! in_array($this->lookFrom, array_column($looks, 'ulid'), true)) {
            $this->lookFrom = '';
        }

        return $looks;
    }

    /** @return list<string> the codes ticked, as tidy() leaves them */
    private function tickedServices(): array
    {
        return array_values(array_filter(Cast::arr($this->services), is_string(...)));
    }

    /** Nothing is being made and no order waits: the steps are on the screen. */
    private function filling(): bool
    {
        return $this->run === '' && $this->order === '' && ! $this->buyerUnread && ! $this->orderUnread && CheckoutSwitch::enabled();
    }

    private function goTo(int $step): void
    {
        $this->step = $step;
        if ($step < 3) {
            $this->quote = [];
        }
        $this->dispatch('nw-focus', at: '[data-nw-focus]');
    }

    /** The focus to the head of what this answer draws: the button pressed may be gone with what it stood for. */
    private function focusOnWhatStands(): void
    {
        $this->dispatch('nw-focus', at: $this->access() === null ? '[data-nw-focus]' : '[data-nw-gate]');
    }

    /** Whether this member may order no more: the answer draws that in place of what was pressed, and it gets the focus. */
    private function rightLost(): bool
    {
        if ($this->access() === null) {
            return false;
        }
        $this->focusOnWhatStands();

        return true;
    }

    /** Whether the name and the address can be used; the first that cannot is told and gets the focus. */
    private function detailsStand(): bool
    {
        $wrong = $this->lookUp()['error'];
        // a website that is there already keeps its own name
        $short = $this->website === '' && mb_strlen(Str::squish(self::text($this->name))) < self::NAME_MIN;
        if ($short) {
            $this->addError('name', Cast::string(__('admin.nw.name_short')));
        }
        if ($wrong !== null) {
            $this->addError('address', $wrong);
        }
        if ($short || $wrong !== null) {
            $this->dispatch('nw-focus', at: '[aria-invalid=true]');

            return false;
        }

        return true;
    }

    /**
     * What stands at the address now, and which website of the customer's own ordering there goes on with.
     *
     * @return array{sub: string, error: string|null, website: string|null}
     */
    private function lookUp(): array
    {
        $sub = self::text($this->address);
        if ($this->looked === null || $this->looked['sub'] !== $sub) {
            $this->looked = ['sub' => $sub, ...app(NewWebsiteAddress::class)->check($sub)];
        }
        $this->website = $this->looked['website'] ?? '';

        return $this->looked;
    }

    /** After a run that may have made its website before it failed: which address goes on with it, unless that is the one typed. */
    private function addressNote(): ?string
    {
        return match (true) {
            $this->ran === null, $this->website !== '', $this->ran === $this->address && $this->ran !== '' => null,
            $this->ran === '' => Cast::string(__('admin.nw.address_again')),
            default => Cast::string(__('admin.nw.address_left', ['host' => NewWebsiteAddress::host($this->ran)])),
        };
    }

    /**
     * The plan the page goes on with, kept as the one picked from now on. Null when none can be read or is on
     * sale, and when the one picked is no longer: that is told, and another is taken only by the next press.
     *
     * @return PlanCard|null
     */
    private function pick(): ?array
    {
        $cards = $this->cards();
        if ($cards === false) {
            return null;
        }
        $picked = self::text($this->planCode);
        $plan = NewWebsitePlans::chosen($cards, $picked);
        $this->planCode = $plan['code'] ?? '';
        $free = $picked === '' ? null : array_find($cards, static fn (array $card): bool => $card['free'] && $card['code'] === $picked);
        if ($free !== null && $free['off'] !== '') {
            $this->refusal = $free['off'];
            $this->trialRefused = true;
            $this->dispatch('nw-focus', at: '[data-nw-notice]');

            return null;
        }
        // a plan of the customer's own stands without the one it was started from
        if ($picked !== '' && $picked !== $this->planCode && ! $this->own) {
            $this->refusal = PaidWebsiteRefused::PLAN_NOT_ON_SALE;
            $this->trialRefused = false;
            $this->dispatch('nw-focus', at: '[data-nw-notice]');

            return null;
        }

        return $plan;
    }

    /** @param  PlanCard  $plan */
    private function cycleOf(array $plan): string
    {
        return $this->cycle === 'yearly' && $plan['months'] !== null ? 'yearly' : 'monthly';
    }

    /** @return list<PlanCard>|false */
    private function cards(): array|false
    {
        if ($this->cards === null) {
            $list = $this->priceList();
            $this->cards = $list === false ? false : self::block(fn (): array => NewWebsitePlans::read(self::text($this->industry), app()->getLocale(), $list, $list->trial === null ? '' : $this->trialOff()));
            $this->plansOpen = $this->cards !== false && NewWebsitePlans::chosen($this->cards, '') !== null;
        }

        return $this->cards;
    }

    /**
     * Why the free plan cannot be had, or ''. Read for the step that offers it alone: the first shows no plan, the
     * last one tells what was picked, and the press asks again. What cannot be read is no yes, and the plans on sale
     * stand all the same.
     */
    private function trialOff(): string
    {
        $user = auth()->user();
        if ($this->step !== 2 || ! $user instanceof User) {
            return '';
        }

        if ($this->trialOff === null) {
            $refused = self::block(fn (): ?string => app(PaidWebsiteStarter::class)->trialRefusal($user, NewWebsiteAddress::host(self::text($this->address))));
            $this->trialOff = $refused === false ? PaidWebsiteRefused::TRIAL_UNCHECKED : $refused ?? '';
        }

        return $this->trialOff;
    }

    /** The price list the plans and the services are told from; false when it cannot be read. */
    private function priceList(): PublicPriceList|false
    {
        return $this->priceList ??= self::block(static fn (): PublicPriceList => NewWebsitePlans::priceList(app()->getLocale()));
    }

    /** What can be put together, and its prices; false when that cannot be read. */
    private function offer(): CustomPlanOffer|false
    {
        return $this->offer ??= self::block(static fn (): CustomPlanOffer => CustomPlanOffer::read(app()->getLocale()));
    }

    /**
     * Puts what is ticked in shape against $offer, and tells a plan of the customer's own from a ready one: its
     * features, or null when the ready plan picked is meant (nothing was changed, or what is ticked is exactly a
     * ready plan, which is the one picked from now on: told, and brought into view, when it is another). A feature that needs several pages brings their base, and
     * such a plan is paid by the month: both are told. With no custom plan sold any more, that is the reason told
     * and the ready plan is back.
     *
     * @return array<string, int>|null feature code → quantity
     */
    private function settle(CustomPlanOffer $offer): ?array
    {
        $cards = $this->cards() ?: [];
        $from = NewWebsitePlans::chosen($cards, self::text($this->planCode))['code'] ?? '';
        $start = $offer->startFrom($from);
        // a plan sold only whole offers nothing to tick
        $changed = $this->own && ($start !== null || ! $this->ticked);
        $ticked = $changed ? NewWebsiteCustom::shaped($offer, $this->choice) : [];
        $features = NewWebsiteCustom::onItsBase($offer, $ticked);
        $this->own = false;
        if ($features !== []) {
            $exact = $offer->quote($features)['figures']['exact']['code'] ?? null;
            $card = $exact === null ? null : array_find($cards, static fn (array $card): bool => ! $card['soon'] && mb_strtolower($card['code']) === $exact);
            if ($card !== null) {
                if ($card['code'] !== $this->planCode) {
                    $this->say('plan', ['plan' => $card['name']]);
                    $this->dispatch('nw-reveal');
                }
                $this->planCode = $card['code'];
                $from = $card['code'];
                $start = $offer->startFrom($from);
                $features = [];
            } elseif ($start !== null && $features == NewWebsiteCustom::shaped($offer, NewWebsiteCustom::keyed($offer, $start))) {
                $features = [];
            } elseif (! $offer->sellable) {
                $this->refusal = PaidWebsiteRefused::COMPOSITION;
                $features = [];
            }
        }
        if ($changed && $offer->isOnePage($ticked) && ! $offer->isOnePage($features === [] ? $start ?? [] : $features)) {
            $this->say('pages');
        }
        $this->choice = NewWebsiteCustom::keyed($offer, $features === [] ? $start ?? [] : $features);
        if ($features === []) {
            $this->startedFrom = $start === null ? '' : $from;

            return null;
        }
        $this->own = true;
        if ($this->cycle === 'yearly') {
            $this->cycle = 'monthly';
            $this->say('monthly');
        }

        return $features;
    }

    /** @param  array<string, string>  $with */
    private function say(string $what, array $with = []): void
    {
        $this->said[$what] = Cast::string(__('admin.nw.own_said_'.$what, $with));
    }

    /**
     * Puts the price of plan $code, or of the plan the customer put together from $features, on the screen; false,
     * with the reason told, when it has none now.
     *
     * @param  array<string, int>  $features
     */
    private function ask(string $code, string $cycle, array $features = []): bool
    {
        $this->quote = [];
        $refused = null;
        $name = null;
        $lines = [];
        $quote = self::block(function () use ($code, $cycle, $features, &$refused, &$name, &$lines): ?Quote {
            try {
                if ($features === []) {
                    return app(QuoteSiteComposition::class)->plan($code, $cycle, app()->getLocale());
                }
                $reads = 0;
                do {
                    $offer = $this->offer();
                    if ($offer === false) {
                        return null;
                    }
                    $figures = $offer->quote($features)['figures'];
                    if ($figures === null) {
                        $refused = PaidWebsiteRefused::COMPOSITION;

                        return null;
                    }
                    $quote = app(QuoteSiteComposition::class)->composition($features, null, $cycle, app()->getLocale());
                    $agree = $quote->totals['net'] === $figures['price'];
                    if (! $agree) {
                        $this->offer = null;   // the price list changed between the two reads
                    }
                } while (! $agree && ++$reads < 2);
                if (! $agree) {
                    return null;
                }
                if ($figures['exact'] === null) {
                    $name = $offer->name;
                    // on sale no more: the choice stands, and names no other plan in its place
                    $from = array_find($this->cards() ?: [], fn (array $card): bool => ! $card['soon'] && $card['code'] === $this->startedFrom);
                    $lines = NewWebsiteCustom::lines($quote, $figures, $name ?? '', $from['name'] ?? '');
                }

                return $quote;
            } catch (QuoteRefused $e) {
                $refused = match (true) {
                    $e->reason === QuoteRefused::CATALOG_CHANGING => PaidWebsiteRefused::ERROR,
                    $features !== [] => PaidWebsiteRefused::COMPOSITION,
                    default => PaidWebsiteRefused::PLAN_NOT_ON_SALE,
                };

                return null;
            }
        });
        if (! $quote instanceof Quote) {
            $this->refusal = $refused ?? PaidWebsiteRefused::ERROR;
            $this->trialRefused = $this->unfinished = false;
            $this->dispatch('nw-focus', at: '[data-nw-notice]');

            return false;
        }
        $rates = array_unique(array_map(static fn (QuoteLine $line): int => $line->line->vatRateBp, $quote->lines));
        $this->quote = [
            'plan' => $code, 'features' => $features, 'cycle' => $cycle, 'name' => $name ?? $quote->lines[0]->line->label ?? '', 'lines' => $lines,
            'net' => $quote->totals['net'], 'vat' => $quote->totals['vat'], 'amount' => $quote->totals['amount'],
            // features taxed at different rates have none to name
            'rate' => count($rates) === 1 ? $rates[0] : null,
        ];

        return true;
    }

    /**
     * How the run is coming along. One that is not this customer's, or no longer kept, is let go: told as
     * unfinished when this page was following it ($known), in silence when it only came with the address.
     * Whether there is such a run.
     */
    private function follow(bool $known): bool
    {
        $user = auth()->user();
        $run = $user instanceof User ? self::block(fn (): ?PaidWebsiteRun => app(PaidWebsiteStarter::class)->run($user, self::text($this->run))) : null;
        if ($run === false) {
            return false;   // asked again by the page itself
        }
        if ($run === null) {
            $this->run = '';
            if ($known) {
                $this->stopped(PaidWebsiteRefused::ERROR);
            }

            return false;
        }
        $this->state = $run->state;
        $this->lookMissed = $run->lookMissed ?? '';
        if ($run->state === PaidWebsiteRun::FAILED) {
            $this->run = '';
            $this->stopped(in_array($run->reason, PaidWebsiteRefused::REASONS, true) ? $run->reason : PaidWebsiteRefused::ERROR);
        } elseif ($run->state === PaidWebsiteRun::DONE) {
            $this->order = $run->order ?? '';
            [$this->openAt, $this->openName] = [$run->address ?? '', $run->name ?? ''];
            $this->made = true;
            $this->dispatch('nw-focus', at: '[data-nw-focus]');
        }

        return true;
    }

    /** The run failed, for $reason: its website may be there all the same, and the invoice details it was sent may be stored. */
    private function stopped(string $reason): void
    {
        // a trial past the limit is found so once its website is there, and may be found so before
        if (! in_array($reason, self::NOTHING_MADE, true) || ($reason === PaidWebsiteRefused::OVER_LIMIT && ($this->quote['trial'] ?? false))) {
            $this->ran = $this->pressed;
        }
        $this->pressed = '';
        if ($this->address !== '') {
            $this->lookUp();
        }
        $user = auth()->user();
        $stored = $user instanceof User ? self::stored($user) : false;
        if ($stored !== false && $this->buyerSent !== '' && hash_equals($this->buyerSent, self::digest($stored))) {
            $this->buyerSeen = $this->buyerSent;
            $this->companyKnown = ($stored['buyer_kind'] ?? null) === 'company';
        }
        $this->refuse($reason);
        // also when it ended on another total and the new price cannot be read
        $this->unfinished = $this->refusal === PaidWebsiteRefused::ERROR && $this->ran !== null;
    }

    /** Nothing payable was made, for $reason: what was entered stays, and the step where it can be put right opens. */
    private function refuse(string $reason): void
    {
        $this->refusal = $reason;
        $this->trialRefused = $this->quote['trial'] ?? false;   // read before the price is dropped below
        $this->unfinished = false;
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
                // told here: the one the page now shows picked is the one the next press goes on with
                $this->planCode = NewWebsitePlans::chosen($this->cards() ?: [], self::text($this->planCode))['code'] ?? '';
                break;
            case PaidWebsiteRefused::COMPOSITION:
                $this->step = min($this->step, 2);
                $this->quote = [];
                break;
            case PaidWebsiteRefused::TRIAL_USED:
            case PaidWebsiteRefused::TRIAL_UNCHECKED:
            case PaidWebsiteRefused::OVER_LIMIT:
                if ($reason !== PaidWebsiteRefused::OVER_LIMIT || ($this->quote['trial'] ?? false)) {
                    // to the plans: a paid one is what is left, and the page shows one picked
                    $this->step = min($this->step, 2);
                    $this->quote = [];
                    $this->planCode = NewWebsitePlans::chosen($this->cards() ?: [], '')['code'] ?? '';
                }
                break;
            case PaidWebsiteRefused::TOTAL_CHANGED:
                if ($this->quote !== [] && ! $this->ask($this->quote['plan'], $this->quote['cycle'], $this->quote['features'])) {
                    $this->step = 2;
                }
                break;
            case PaidWebsiteRefused::BUYER:
                $this->editing = true;
                break;
            case PaidWebsiteRefused::WAITING:
                $this->findWaiting();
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
     * The invoice details to send, as the server asks for them; null, with the reason told, when the stored ones
     * cannot be read now or are not the ones this page showed: these are shown in their place. A person's stored
     * tax code and address go along as they are: this page does not show them, and leaving them out would empty
     * them on the later invoices. Compared here only: the run stores what was sent a moment later, as the newest.
     *
     * @return Buyer|null
     */
    private function buyerToSend(User $user): ?array
    {
        $stored = self::stored($user);
        if ($stored === false) {
            $this->buyerUnread = true;
            $this->dispatch('nw-focus', at: '[data-nw-focus]');

            return null;
        }
        if (! in_array(self::digest($stored), [$this->buyerSeen, $this->buyerSent], true)) {
            $this->showBuyer($user, $stored);
            $this->refusal = self::BUYER_CHANGED;
            $this->dispatch('nw-focus', at: '[data-nw-notice]');

            return null;
        }
        if ($this->company === true) {
            return ['buyer_kind' => 'company', ...array_map(fn (string $field): string => self::text($this->{$field}), self::COMPANY)];
        }
        $person = $stored !== null && $stored['buyer_kind'] === 'person' ? $stored : null;

        return [
            'buyer_kind' => 'person', 'buyer_name' => self::text($this->personName), 'tax_code' => $person['tax_code'] ?? null,
            'address' => $person['address'] ?? null, 'invoice_email' => self::text($this->personEmail),
        ];
    }

    private function fillBuyer(): void
    {
        $user = auth()->user();
        if (! $user instanceof User) {
            return;
        }
        $stored = self::stored($user);
        $this->buyerUnread = $stored === false;
        if ($stored !== false) {
            $this->showBuyer($user, $stored);
        }
    }

    /**
     * The invoice details stored for the customer, in the fields; for one who gave none, the owner as a person.
     *
     * @param  Buyer|null  $stored
     */
    private function showBuyer(User $user, ?array $stored): void
    {
        $this->buyerSeen = self::digest($stored);
        $this->editing = false;
        $this->company = $this->companyKnown = ($stored['buyer_kind'] ?? null) === 'company';
        [$this->personName, $this->personEmail, $this->companyEmail] = [$user->name, $user->email, $stored['invoice_email'] ?? $user->email];
        if ($stored === null) {
            return;
        }
        if ($this->companyKnown) {
            [$this->companyName, $this->companyTax, $this->companyAddress] = [$stored['buyer_name'], $stored['tax_code'] ?? '', $stored['address'] ?? ''];
        } else {
            [$this->personName, $this->personEmail] = [$stored['buyer_name'], $stored['invoice_email']];
        }
    }

    /** @return Buyer|false|null the invoice details stored; null when none are, false when they cannot be read */
    private static function stored(User $user): array|false|null
    {
        return self::block(static fn (): ?array => app(CustomerBilling::class)->buyer($user));
    }

    /**
     * $buyer, which the server has taken, in the spelling it is stored in.
     *
     * @param  Buyer  $buyer
     * @return Buyer
     */
    private static function asStored(string $customer, array $buyer): array
    {
        $kept = SaveBillingAccount::buyer($customer, $buyer);

        return ['buyer_kind' => $kept->buyerKind->value, 'buyer_name' => $kept->buyerName, 'tax_code' => $kept->taxCode, 'address' => $kept->address, 'invoice_email' => $kept->invoiceEmail];
    }

    /**
     * Tells two sets of invoice details apart without holding them: keyed, so that they cannot be guessed from it.
     *
     * @param  Buyer|null  $buyer
     */
    private static function digest(?array $buyer): string
    {
        $of = $buyer === null ? null : [$buyer['buyer_kind'], $buyer['buyer_name'], $buyer['tax_code'], $buyer['address'], $buyer['invoice_email']];

        return hash_hmac('sha256', json_encode($of, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), Cast::string(config('app.key')));
    }

    private function startOver(): void
    {
        $this->reset();
        $this->resetErrorBag();
        $this->fillBuyer();
    }

    /** Order $order while it waits, or whichever one does; null when none does, false when that cannot be read. */
    private function waiting(?string $order = null): PaidWebsiteOrder|false|null
    {
        $user = auth()->user();

        return $user instanceof User ? self::block(static fn (): ?PaidWebsiteOrder => app(PaidWebsiteStarter::class)->waiting($user, $order)) : null;
    }

    /** The order that waits, when one does, takes the place of the steps. */
    private function findWaiting(): void
    {
        $waiting = $this->waiting();
        $this->orderUnread = $waiting === false;
        $this->order = $waiting instanceof PaidWebsiteOrder ? $waiting->order : '';
        $this->lookMissed = $waiting instanceof PaidWebsiteOrder ? $waiting->lookMissed ?? '' : '';
    }

    /** The order on the screen waits no more: paid, cancelled, or gone. */
    private function isOver(): bool
    {
        return $this->order !== '' && $this->waiting($this->order) === null;
    }

    /**
     * What the order that waits no more ended as, and the admin of its website while that opens; without words of
     * its own when that is not known.
     *
     * @return array{end: string, name: string, adminUrl: string|null, opens: bool}
     */
    private function ended(): array
    {
        $user = auth()->user();
        $end = $user instanceof User ? self::block(fn (): ?PaidWebsiteEnd => app(PaidWebsiteStarter::class)->ended($user, $this->order)) : null;
        if (! $end instanceof PaidWebsiteEnd) {
            return ['end' => '', 'name' => '', 'adminUrl' => null, 'opens' => false];
        }

        return ['end' => $end->state, 'name' => $end->name, 'adminUrl' => self::adminOf($end->address, $end->websiteOpen, 'admin.dashboard'), 'opens' => $end->websitePaused];
    }

    /** Page $route of the admin of the website at $address; null while that admin opens to nobody. */
    private static function adminOf(?string $address, bool $open, string $route): ?string
    {
        return $address === null || ! $open ? null : request()->getScheme().'://'.$address.route($route, absolute: false);
    }

    /** @return array{mode: 'error', unread: string} the error state, naming what could not be read */
    private static function unread(string $title): array
    {
        return ['mode' => 'error', 'unread' => Cast::string(__($title))];
    }

    /**
     * What the last press is told: how it looks, its heading, its words, and what the button does.
     *
     * @return array{color: 'danger'|'warning'|'info', icon: string, title: string, text: string, does: 'press'|'contact'|null}|null
     */
    private function notice(): ?array
    {
        if ($this->refusal === '') {
            return null;
        }
        $words = match (true) {
            $this->refusal === self::BUYER_CHANGED => Cast::string(__('admin.nw.buyer_changed_text')),
            $this->refusal === PaidWebsiteRefused::TOTAL_CHANGED && $this->step === 3 => Cast::string(__('admin.nw.price_changed_text')),
            $this->refusal === PaidWebsiteRefused::LAST_DAYS => self::lastDays(),
            $this->refusal !== PaidWebsiteRefused::ERROR => (new PaidWebsiteRefused($this->refusal))->text(),
            // only a run may have left its website half done; only its own address goes on with it
            ! $this->unfinished, $this->ran === null => Cast::string(__('admin.nw.error_nothing')),
            $this->ran === '' => Cast::string(__('admin.nw.error_enter')),
            default => Cast::string(__('admin.nw.error_same', ['host' => NewWebsiteAddress::host($this->ran)])),
        };
        [$color, $icon, $title, $does] = match ($this->refusal) {
            PaidWebsiteRefused::ADDRESS_TAKEN, PaidWebsiteRefused::ADDRESS_INVALID, PaidWebsiteRefused::DETAILS => ['danger', 'ri-error-warning', 'not_made', null],
            PaidWebsiteRefused::ERROR => ['danger', 'ri-error-warning', $this->unfinished ? 'not_finished' : 'not_made', 'press'],
            self::BUYER_CHANGED => ['warning', 'ri-information', 'buyer_changed', null],
            PaidWebsiteRefused::RUNNING => ['warning', 'ri-time', 'not_made', 'press'],
            // past the limit, only a trial has a website that is there already
            PaidWebsiteRefused::BUYER, PaidWebsiteRefused::OVER_LIMIT => ['warning', 'ri-information', $this->refusal === PaidWebsiteRefused::OVER_LIMIT && $this->website !== '' ? 'free_refused' : 'not_made', null],
            PaidWebsiteRefused::WAITING => ['warning', 'ri-time', $this->trialRefused ? 'not_made' : 'no_order', null],
            PaidWebsiteRefused::TOTAL_CHANGED => ['warning', 'ri-price-tag-3', 'price_changed', null],
            PaidWebsiteRefused::PLAN_NOT_ON_SALE => ['warning', 'ri-price-tag-3', $this->trialRefused ? 'free_refused' : 'cannot_buy', null],
            PaidWebsiteRefused::COMPOSITION => ['warning', 'ri-price-tag-3', 'cannot_buy', null],
            PaidWebsiteRefused::TRIAL_USED, PaidWebsiteRefused::TRIAL_UNCHECKED => ['info', 'ri-information', 'free_refused', null],
            default => ['warning', 'ri-bank-card', $this->trialRefused ? 'not_made' : 'cannot_buy', 'contact'],
        };

        return ['color' => $color, 'icon' => $icon, 'title' => Cast::string(__('admin.nw.'.$title)), 'text' => $words,
            'does' => $does === 'press' && $this->step !== 3 ? null : $does];
    }

    /**
     * That an earlier order's money is being checked, with the day after which one can be placed again, read now: a
     * run keeps its reason alone. Without that day once there is none, or when it cannot be read.
     */
    private static function lastDays(): string
    {
        $user = auth()->user();
        $after = $user instanceof User ? self::block(static fn (): ?CarbonImmutable => app(CustomerBilling::class)->waitingEnds($user)) : null;

        return $after instanceof CarbonImmutable
            ? Cast::string(__('provisioning.paid_website.last_days_date', ['date' => OrderText::day($after)]))
            : (new PaidWebsiteRefused(PaidWebsiteRefused::LAST_DAYS))->text();
    }

    /**
     * What the price is made of, line by line. The month and the months given are told only when they are the quote's.
     *
     * @param  ShownQuote  $quote
     * @param  PlanCard  $plan
     * @param  list<string>  $services  the names of those to be quoted apart, in no amount here
     * @return list<array{0: string, 1: string}>
     */
    private static function lines(array $quote, array $plan, array $services = []): array
    {
        $lines = [];
        $months = $plan['months'];
        if ($quote['trial'] ?? false) {
            return [[$quote['name'], Cast::string(__('admin.nw.free_price'))],
                ...($services === [] ? [] : [[Cast::string(__('admin.nw.svc_line', ['names' => implode(', ', $services)])), Cast::string(__('admin.nw.svc_line_price'))]])];
        }
        $apart = $services === [] ? [] : [[Cast::string(__('admin.nw.svc_line', ['names' => implode(', ', $services)])), Cast::string(__('admin.nw.svc_line_price'))]];
        if ($quote['lines'] !== []) {
            $lines = [...$quote['lines'], ...$apart];
        } elseif ($months !== null && self::isYearOf($quote, $plan)) {
            $lines[] = [$quote['name'], Cast::string(__('admin.nw.per_month', ['price' => OrderText::vnd($plan['monthly'])]))];
            array_push($lines, ...$apart);
            $lines[] = $months < 12
                ? [Cast::string(__('admin.nw.line_year', ['n' => $months])), '−'.OrderText::vnd($plan['monthly'] * (12 - $months))]
                : [Cast::string(__('admin.nw.line_year_plain')), OrderText::vnd($quote['net'])];
        } else {
            $price = OrderText::vnd($quote['net']);
            $lines[] = [$quote['name'], $quote['cycle'] === 'yearly' ? $price : Cast::string(__('admin.nw.per_month', ['price' => $price]))];
            array_push($lines, ...$apart);
        }
        $lines[] = [Cast::string(__('admin.nw.line_net')), OrderText::vnd($quote['net'])];
        $lines[] = [$quote['rate'] === null ? Cast::string(__('admin.bl.vat')) : Cast::string(__('admin.nw.line_vat', ['rate' => OrderText::rate($quote['rate'])])), '+'.OrderText::vnd($quote['vat'])];

        return $lines;
    }

    /**
     * Quote $quote is a year of $plan at the month and the months its card tells.
     *
     * @param  ShownQuote  $quote
     * @param  PlanCard  $plan
     */
    private static function isYearOf(array $quote, array $plan): bool
    {
        return $quote['cycle'] === 'yearly' && $plan['months'] !== null && $quote['plan'] === $plan['code'] && $quote['net'] === $plan['monthly'] * $plan['months'];
    }

    /**
     * The words beside the buttons: on the last step those of the price that is ordered, before it those of the
     * plan and the term picked.
     *
     * @param  ShownQuote|array{}  $quote
     * @param  PlanCard|null  $plan
     */
    private function foot(array $quote, ?array $plan): string
    {
        if ($this->step === 1 || $plan === null) {
            return Cast::string(__('admin.nw.foot_step'));
        }
        if ($quote === [] ? $plan['free'] : ($quote['trial'] ?? false)) {
            return ($quote['name'] ?? $plan['name']).' · '.OrderText::vnd(0);
        }
        if ($quote === []) {
            return $this->cycleOf($plan) === 'yearly'
                ? Cast::string(__('admin.nw.foot_year', ['plan' => $plan['name'], 'price' => $plan['price'], 'total' => OrderText::vnd($plan['monthly'] * ($plan['months'] ?? 0))]))
                : Cast::string(__('admin.nw.foot_month', ['plan' => $plan['name'], 'price' => $plan['price']]));
        }

        return match (true) {
            self::isYearOf($quote, $plan) => Cast::string(__('admin.nw.foot_year', ['plan' => $quote['name'], 'price' => $plan['price'], 'total' => OrderText::vnd($quote['net'])])),
            $quote['cycle'] === 'yearly' => $quote['name'].' · '.OrderText::vnd($quote['net']),
            default => Cast::string(__('admin.nw.foot_month', ['plan' => $quote['name'], 'price' => OrderText::vnd($quote['net'])])),
        };
    }

    /** Where the money will be sent, in one line; null while no account receives it. */
    private static function account(): ?string
    {
        $to = TransferAccount::current();

        return $to === null ? null : self::receiver($to->bankBin, $to->accountNumber, $to->accountName);
    }

    private static function receiver(string $bankBin, string $number, string $name): string
    {
        return implode(' · ', [BankName::of($bankBin) ?? $bankBin, trim(chunk_split($number, 4, ' ')), $name]);
    }

    /**
     * The order as the website's own page of it tells it (Settings\BillingOrder): the account only while a new
     * transfer would count, and past that the last day one already sent does.
     *
     * @return array<string, mixed>
     */
    private static function payment(PaidWebsiteOrder $order): array
    {
        $standing = OrderStanding::tryFrom($order->standing) ?? OrderStanding::Expired;
        $asks = $standing->asksTransfer();
        $to = $asks ? $order->transfer : null;
        $bank = $to === null ? '' : BankName::of($to->bankBin) ?? $to->bankBin;

        return [
            'due' => $order,
            'standing' => $standing->value,
            'asks' => $asks,
            'qr' => $to === null || $order->qrSvg === null ? null : 'data:image/svg+xml;base64,'.base64_encode($order->qrSvg),
            'transfer' => $to === null ? [] : [
                ['key' => 'bank', 'value' => $bank, 'copy' => $bank, 'mono' => false],
                ['key' => 'account', 'value' => trim(chunk_split($to->accountNumber, 4, ' ')), 'copy' => $to->accountNumber, 'mono' => true],
                ['key' => 'holder', 'value' => $to->accountName, 'copy' => $to->accountName, 'mono' => false],
                ['key' => 'amount', 'value' => OrderText::inline($to->amountVnd), 'copy' => (string) $to->amountVnd, 'mono' => false],
                ['key' => 'content', 'value' => $to->content, 'copy' => $to->content, 'mono' => true],
            ],
            'adminUrl' => self::adminOf($order->address, $order->websiteOpen, 'admin.dashboard'),
            'billingUrl' => self::adminOf($order->address, $order->websiteOpen, 'admin.billing.index'),
        ];
    }

    /**
     * The payment request of the order: its lines and its tax add up to its total, all as stored with the order. The
     * account is told as on the last step.
     *
     * @return array{lines: list<array{0: string, 1: string}>, account: string}
     */
    private static function paper(PaidWebsiteOrder $order): array
    {
        $request = $order->request;
        $to = $order->transfer;
        $lines = array_map(static fn (array $line): array => [$line['label'], OrderText::vnd($line['amount'])], $request->lines ?? []);
        if (($request->promotionVnd ?? 0) > 0) {
            $lines[] = [Cast::string(__('admin.nw.sheet_promotion')), '−'.OrderText::vnd($request->promotionVnd ?? 0)];
        }
        $rate = $request?->vatRateBp;
        $lines[] = [$rate === null ? Cast::string(__('admin.bl.vat')) : Cast::string(__('admin.bl.vat_rate', ['rate' => OrderText::rate($rate)])), '+'.OrderText::vnd($order->vatVnd)];

        return ['lines' => $lines, 'account' => $to === null ? '' : self::receiver($to->bankBin, $to->accountNumber, $to->accountName)];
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
        $this->lookFrom = is_string($this->lookFrom) && preg_match('/\A[0-9A-Za-z]{26}\z/', $this->lookFrom) === 1 ? $this->lookFrom : '';
        $this->domain = $this->domain === 'now' ? 'now' : 'later';
        $this->planCode = mb_substr(self::text($this->planCode), 0, 64);
        $this->cycle = $this->cycle === 'yearly' ? 'yearly' : 'monthly';
        $this->company = $this->company === true;
        $this->choice = is_array($this->choice) ? array_filter(array_slice($this->choice, 0, 200, true), is_int(...)) : [];
        $this->services = is_array($this->services)
            ? array_values(array_unique(array_filter(array_slice($this->services, 0, 100), static fn (mixed $code): bool => is_string($code) && strlen($code) <= 64)))
            : [];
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
