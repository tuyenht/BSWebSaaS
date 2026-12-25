<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Platform\Payments;

use App\Modules\Admin\Livewire\Concerns\ConsoleOnly;
use App\Modules\Billing\Actions\ConfirmPayment;
use App\Modules\Billing\Actions\RequestOriginalAfterAccountFix;
use App\Modules\Billing\Actions\ResolveAttention;
use App\Modules\Billing\Actions\ResolveAttentionItem;
use App\Modules\Billing\Actions\SaveBillingAccount;
use App\Modules\Billing\Exceptions\BillingAccountRefused;
use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Exceptions\InvoiceRefused;
use App\Modules\Billing\Notifications\PaymentReceived;
use App\Modules\Billing\Support\BillingAccounts;
use App\Modules\Billing\Support\BillingRefusal;
use App\Modules\Billing\Support\ConfirmedPayment;
use App\Modules\Billing\Support\InvoiceQueue;
use App\Modules\Billing\Support\PaymentDesk;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\BoundedRead;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteTime;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\MessageBag;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Url;
use Livewire\Component;
use RuntimeException;
use Throwable;

/**
 * «Xác nhận tiền đã về» in the platform console: the orders waiting for a bank transfer, «Ghi nhận tiền» for the
 * money seen on the statement, and what waits for staff to settle («Cần xem lại»); the e-invoices to issue
 * («Hóa đơn») are the component Invoices, drawn in the panel. Reading needs
 * platform.billing.view, recording and settling platform.billing.manage as well; an operator without the
 * first sees the no-right line and nothing is read. Every action checks its right again, and the writing is the
 * Actions' alone (ConfirmPayment, ResolveAttention, ResolveAttentionItem, SaveBillingAccount with
 * RequestOriginalAfterAccountFix), which check it too; none is open to a support session.
 *
 * The screen says what an Action returned or refused and decides nothing itself: a refusal that names a field
 * stands under that field, any other in the dialog, and what a recorded payment did stands above the list. Orders
 * and things to settle are named by their ulid, held in locked properties. Dates are Vietnam time, as on the
 * bank's statement. The switch that opens checkout to customers (CheckoutSwitch) does not matter here: an order
 * that exists can be paid.
 *
 * A customer's invoice details are personal data: they are read when their form opens, kept only while it is
 * open (closeBuyer()), and an error in saving them is reported by its kind alone. The console's requests run in
 * no database transaction, so they are saved in the request (SaveBillingAccount asks the payment gateway).
 */
#[Layout('admin::layouts.platform')]
final class Index extends Component
{
    use ConsoleOnly;

    public const string REVIEW = 'review';

    public const string INVOICES = 'invoices';

    /** The tabs, in the screen's order. */
    public const array TABS = [PaymentDesk::WAITING, self::REVIEW, PaymentDesk::PAID, PaymentDesk::CLOSED, self::INVOICES];

    public const string ZONE = SiteTime::DEFAULT_ZONE;

    /** What the search takes: the content of a transfer, an order code or an amount. */
    private const int SEARCH_MAX = 60;

    private const string REFUND = 'refund';

    private const string DISMISS = 'dismiss';

    private const string MOVE = 'move';

    #[Url(except: PaymentDesk::WAITING)]
    public string $tab = PaymentDesk::WAITING;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Locked]
    public int $pages = 1;

    /** «Ghi nhận tiền» is open, for the order $order (a ulid). */
    public bool $recording = false;

    #[Locked]
    public string $order = '';

    /** That order was paid already when «Ghi nhận tiền» opened. */
    #[Locked]
    public bool $openedPaid = false;

    /** When the bank credited the money, as the date field gives it (Vietnam time, «2026-12-24T09:42»). */
    public string $receivedAt = '';

    public string $amount = '';

    public string $reference = '';

    public string $note = '';

    /** The bank reference was once dismissed: the note says why it is used again. */
    #[Locked]
    public bool $needsNote = false;

    /** «Xử lý» is open, for the thing $settling (PaymentDesk's key). */
    public bool $settleOpen = false;

    #[Locked]
    public string $settling = '';

    /** REFUND, MOVE or DISMISS. */
    public string $way = self::REFUND;

    /** The order chosen to take the money (a ulid), for MOVE. */
    public string $target = '';

    /** «Sửa thông tin» is open, for the thing $settling. */
    public bool $buyerOpen = false;

    /** @var array<string, string|null> the customer's invoice details as typed, by SaveBillingAccount::FIELDS */
    public array $buyer = [];

    /** The details stored when the form opened make no invoice. */
    #[Locked]
    public bool $unreadable = false;

    /**
     * Why the open dialog's last press changed nothing, when no single field is to blame; '' = none.
     *
     * @var array{reason: string, text: string}
     */
    #[Locked]
    public array $failure = ['reason' => '', 'text' => ''];

    /**
     * What the last recording or settling did, above the list until the next one.
     *
     * @var list<array{color: string, icon: string, lead: string, text: string}>
     */
    #[Locked]
    public array $results = [];

    #[Locked]
    public int $resultSeq = 0;

    public function boot(): void
    {
        $user = auth()->user();
        abort_unless($user instanceof User && app(PlatformAccess::class)->isOperator($user), 403);
    }

    public function setTab(string $tab): void
    {
        $this->reader();
        $this->tab = $tab;
        $this->search = '';
        $this->pages = 1;
        $this->results = [];
    }

    public function updatedSearch(): void
    {
        $this->reader();
        $this->pages = 1;
    }

    public function loadMore(): void
    {
        $this->reader();
        $this->pages = min($this->pages + 1, PaymentDesk::PAGES_MAX);
    }

    /** «Thử lại»: the list is read again by the render that follows. */
    public function retry(): void
    {
        $this->reader();
    }

    /** An invoice may have left «Hóa đơn»: the render that follows counts the tabs again. */
    #[On(Invoices::CHANGED)]
    public function invoicesChanged(): void
    {
        $this->reader();
    }

    public function openRecord(string $ulid): void
    {
        $order = app(PaymentDesk::class)->order($this->recorder(), $ulid);
        $this->resetDialog();
        if ($order === null) {
            $this->say([self::refusal(CheckoutRefused::CHECKOUT_NOT_FOUND)]);

            return;
        }
        $this->order = $order['ulid'];
        $this->openedPaid = $order['status'] === 'paid';
        $this->recording = true;
    }

    /** «Ghi nhận tiền» in the dialog. A second press after the first went through finds no order and does nothing. */
    public function record(): void
    {
        $user = $this->recorder();
        if ($this->order === '') {
            return;
        }
        $order = app(PaymentDesk::class)->order($user, $this->order);
        if ($order === null) {
            $this->resetDialog();
            $this->say([self::refusal(CheckoutRefused::CHECKOUT_NOT_FOUND)]);

            return;
        }
        $this->clearFailure();

        // every field that cannot be read is named at once
        $amount = PaymentDesk::amount($this->amount);
        $received = $this->receivedTime();
        if ($amount === null || $amount < 1 || $amount > ConfirmPayment::RECEIVED_MAX) {
            $this->refused(CheckoutRefused::AMOUNT_INVALID);
        }
        if (ConfirmPayment::reference($this->reference) === null) {
            $this->refused(CheckoutRefused::REFERENCE_INVALID);
        }
        if ($amount === null || $received === null || $this->errors()->isNotEmpty()) {
            $this->focusFirstError();

            return;
        }

        try {
            $done = app(ConfirmPayment::class)->handle($user, $order['ulid'], $amount, $this->reference, $received, $this->needsNote ? $this->shortNote() : null);
        } catch (AuthorizationException) {
            abort(403);
        } catch (CheckoutRefused $e) {
            $this->refused($e->reason, $e->text());
            $this->focusFirstError();

            return;
        }

        // the transaction paid the order before the dialog opened: nobody has just recorded it
        $lines = $done->result === ConfirmedPayment::ALREADY_APPLIED && $this->openedPaid
            ? [['color' => 'info', 'icon' => 'ri-information', 'lead' => '', 'text' => __('admin.payments.result_paid_by_it')]]
            : self::outcome($done, $order, $amount, $received);
        $this->resetDialog();
        $this->say($lines);
    }

    public function openSettle(string $key): void
    {
        $row = app(PaymentDesk::class)->waitingFor($this->recorder(), $key);
        $this->resetDialog();
        if ($row === null) {
            $this->say([self::refusal(CheckoutRefused::ALREADY_RESOLVED)]);

            return;
        }
        if ($row['kind'] === 'buyer_details') {
            return;
        }
        $this->settling = $row['key'];
        $this->settleOpen = true;
    }

    /** «Lưu cách xử lý». */
    public function settle(): void
    {
        $user = $this->recorder();
        if ($this->settling === '') {
            return;
        }
        $row = app(PaymentDesk::class)->waitingFor($user, $this->settling);
        if ($row === null) {
            $this->resetDialog();
            $this->say([self::refusal(CheckoutRefused::ALREADY_RESOLVED)]);

            return;
        }
        $this->clearFailure();
        if ($row['kind'] === 'transfer' && $this->way === self::MOVE) {
            $this->move($user, $row);

            return;
        }
        $note = $this->shortNote();

        try {
            match (true) {
                $row['kind'] === 'overpaid' => app(ResolveAttention::class)->handle($user, $row['order'], $note),
                $this->way === self::DISMISS => app(ResolveAttentionItem::class)->dismiss($user, (string) $row['item'], $note),
                $this->way === self::REFUND => app(ResolveAttentionItem::class)->refund($user, (string) $row['item'], $note),
                default => abort(422),
            };
        } catch (AuthorizationException) {
            abort(403);
        } catch (CheckoutRefused $e) {
            $this->notSettled($user, $e);

            return;
        }

        $this->resetDialog();
        $this->say([self::done($row['kind'] === 'overpaid' ? __('admin.payments.result_refunded', ['amount' => PaymentReceived::vnd($row['amount_vnd'])]) : __('admin.saved'))]);
    }

    /** «Sửa thông tin»: the invoice details of the customer whose order waits for them, as they are stored now. */
    public function openBuyer(string $key): void
    {
        $user = $this->corrector();
        $row = app(PaymentDesk::class)->waitingFor($user, $key);
        $this->resetDialog();
        if ($row === null) {
            $this->say([self::refusal(CheckoutRefused::ALREADY_RESOLVED)]);

            return;
        }
        if ($row['kind'] !== 'buyer_details') {
            return;
        }
        $stored = app(BillingAccounts::class)->find($user, $row['tenant']);
        foreach (SaveBillingAccount::FIELDS as $field) {
            $this->buyer[$field] = $stored[$field] ?? ($field === 'buyer_kind' ? 'person' : '');
        }
        try {
            SaveBillingAccount::buyer($row['tenant'], $this->buyer);
            $this->unreadable = false;
        } catch (ValidationException) {
            $this->unreadable = true;
        }
        $this->settling = $row['key'];
        $this->buyerOpen = true;
    }

    /** The form was closed in the browser: what it held is not kept. */
    #[Renderless]
    public function closeBuyer(): void
    {
        $this->reader();
        $this->resetDialog(keepResults: true);
    }

    /**
     * «Lưu thông tin»: the details are saved, then the order's invoice is requested. The second may be refused
     * though the details are saved, and the words then say only what was done.
     */
    public function saveBuyer(): void
    {
        $user = $this->corrector();
        if ($this->settling === '') {
            return;
        }
        $row = app(PaymentDesk::class)->waitingFor($user, $this->settling);
        if ($row === null || $row['kind'] !== 'buyer_details') {
            $this->resetDialog();
            $this->say([self::refusal(CheckoutRefused::ALREADY_RESOLVED)]);

            return;
        }
        $this->clearFailure();

        try {
            app(SaveBillingAccount::class)->handle($user, $row['tenant'], $this->typedBuyer($user, $row['tenant']));
        } catch (AuthorizationException) {
            abort(403);
        } catch (ValidationException $e) {
            foreach ($e->validator->errors()->messages() as $field => $messages) {
                $this->addError('buyer.'.$field, Cast::string($messages[0] ?? ''));
            }
            $this->focusFirstError();

            return;
        } catch (BillingAccountRefused $e) {
            $this->failure = ['reason' => $e->reason, 'text' => $e->text()];
            $this->focusFirstError();

            return;
        } catch (Throwable $e) {
            // a database error names the values it refused
            report(new RuntimeException('A customer\'s invoice details could not be saved: '.BillingRefusal::kind($e)));
            $this->failure = ['reason' => 'failed', 'text' => __('admin.payments.buyer_not_saved')];
            $this->focusFirstError();

            return;
        }

        $saved = __('admin.bl.saved');
        try {
            app(RequestOriginalAfterAccountFix::class)->handle($user, $row['order']);
            $lines = [self::done($saved.' '.__('admin.payments.buyer_requested', ['code' => $row['code']]))];
        } catch (AuthorizationException) {
            abort(403);
        } catch (InvoiceRefused $e) {
            $lines = [self::done($saved), $e->reason === InvoiceRefused::NOTHING_WAITING
                ? ['text' => __('admin.payments.buyer_requested_before', ['code' => $row['code']])] + self::refusal(CheckoutRefused::ALREADY_RESOLVED)
                : self::notRequested($row['code'])];
        } catch (Throwable $e) {
            report(new RuntimeException('An invoice could not be requested after its details were saved: '.BillingRefusal::kind($e)));
            $lines = [self::done($saved), self::notRequested($row['code'])];
        }
        $this->resetDialog();
        $this->say($lines);
    }

    public function render(): View
    {
        $this->tab = in_array($this->tab, self::TABS, true) ? $this->tab : PaymentDesk::WAITING;
        $this->search = mb_substr($this->search, 0, self::SEARCH_MAX);
        $user = $this->member();
        $allowed = $this->may($user, 'platform.billing.view');
        $data = ['counts' => ['waiting' => 0, 'review' => 0, 'invoices' => 0], 'rows' => [], 'more' => false, 'cut' => false, 'open' => null, 'thing' => null, 'paid' => null, 'targets' => [], 'fix' => null];
        $failed = false;

        if ($allowed) {
            $desk = app(PaymentDesk::class);
            try {
                $data = app(BoundedRead::class)->run(function () use ($desk, $user): array {
                    $thing = ($this->settleOpen || $this->buyerOpen) && $this->settling !== '' ? $desk->waitingFor($user, $this->settling) : null;
                    $settle = $this->settleOpen ? $thing : null;
                    $list = match ($this->tab) {
                        self::REVIEW => $desk->review($user, $this->pages),
                        // Invoices reads its own
                        self::INVOICES => ['rows' => [], 'more' => false],
                        default => $desk->orders($user, $this->tab, $this->search, $this->pages),
                    };

                    return [
                        'counts' => [...$desk->counts($user), 'invoices' => app(InvoiceQueue::class)->count($user)],
                        'rows' => $list['rows'],
                        'more' => $list['more'] && $this->pages < PaymentDesk::PAGES_MAX,
                        // the list stops at PAGES_MAX with more behind it: the screen says so
                        'cut' => $list['more'] && $this->pages >= PaymentDesk::PAGES_MAX,
                        'open' => $this->recording && $this->order !== '' ? $desk->order($user, $this->order) : null,
                        'thing' => $settle,
                        // the order an excess was paid for, and those the money of any other can be moved to
                        'paid' => $settle !== null && $settle['kind'] === 'overpaid' ? $desk->order($user, $settle['order']) : null,
                        'targets' => $settle !== null && $settle['kind'] === 'transfer' ? $desk->targets($user, (string) $settle['item']) : [],
                        'fix' => $this->buyerOpen ? $thing : null,
                    ];
                });
            } catch (QueryException $e) {
                if (! BoundedRead::timedOut($e)) {
                    report($e);
                }
                $failed = true;
            }
        }
        // the one order that can take the money is chosen already
        if ($this->target === '' && count($data['targets']) === 1) {
            $this->target = $data['targets'][0]['ulid'];
        }

        $mayManage = $allowed && $this->may($user, 'platform.billing.manage');
        $support = app(SupportSession::class)->active();
        $view = view('admin::livewire.platform.payments.index', $data + [
            'allowed' => $allowed,
            'failed' => $failed,
            // the Actions refuse a support session, so it is offered no button
            'mayRecord' => $mayManage && ! $support,
            // whoever has the right is told that the session is in the way, not that the right is missing
            'support' => $mayManage && $support,
        ]);
        $view->title(__('admin.payments.title'));

        return $view;
    }

    /**
     * How an order's time to pay reads on $now's day in Vietnam: the badge's colour and words, and the line
     * under the date. An order still waiting past its `late_until` is overdue, and nothing is said about a late
     * transfer: from the minute its time is over for a change of a running plan (it takes no late money) and for a
     * renewal (it is paid as long as its plan waits, with no date to promise); once its late days end for a
     * first plan and an order of services, listed ExpireBilling::CONFIRM_DAYS more for staff to confirm, unless its plan is given up first.
     *
     * @param  array{status: string, pay_until: CarbonImmutable, late_until: CarbonImmutable}  $order
     * @return array{color: string, badge: string, date: string, note: string}
     */
    public static function due(array $order, string $list, CarbonImmutable $now): array
    {
        // the last day of late money, all of it; with the hour where a first plan is given up during that day
        $last = $order['late_until']->setTimezone(self::ZONE);
        $day = $order['pay_until']->setTimezone(self::ZONE);
        $left = (int) $now->setTimezone(self::ZONE)->startOfDay()->diffInDays($day->startOfDay());
        [$color, $badge, $note] = match (true) {
            $list === PaymentDesk::PAID => ['success', __('admin.payments.tab_paid'), ''],
            $order['status'] === 'cancelled' => ['secondary', __('admin.payments.badge_cancelled'), ''],
            $list === PaymentDesk::CLOSED => ['secondary', __('admin.payments.badge_expired'), __('admin.payments.due_over')],
            $now->greaterThan($order['late_until']) => ['warning', __('admin.payments.badge_overdue'), __('admin.payments.due_over')],
            $left > 0 => ['info', __('admin.payments.tab_waiting'), __('admin.payments.due_left', ['n' => $left])],
            $left === 0 => ['warning', __('admin.payments.badge_today'), __('admin.payments.due_today')],
            default => ['warning', __('admin.payments.badge_late'), __('admin.payments.due_late', ['date' => $last->format($last->equalTo($last->endOfDay()) ? 'd/m' : 'H:i d/m')])],
        };

        return ['color' => $color, 'badge' => $badge, 'date' => $day->format('d/m/Y'), 'note' => $note];
    }

    /**
     * What ConfirmPayment did, in the screen's words. $order is the order as it was just before.
     *
     * @param  array{code: string, status: string, amount_vnd: int, pay_until: CarbonImmutable, late_until: CarbonImmutable}  $order
     * @return list<array{color: string, icon: string, lead: string, text: string}>
     */
    private static function outcome(ConfirmedPayment $done, array $order, int $amount, CarbonImmutable $received): array
    {
        if ($done->result === ConfirmedPayment::ALREADY_APPLIED) {
            return [self::line('info', 'ri-user-follow', 'already')];
        }
        if ($done->result === ConfirmedPayment::ALREADY_RECORDED) {
            // the order is not paid by it: the transfer waits for staff, perhaps since long ago, so no lead says «just»
            return [['lead' => '', 'text' => __('admin.payments.result_already_waiting')] + self::line('info', 'ri-user-follow', 'already')];
        }
        if ($done->result === ConfirmedPayment::RECORDED) {
            $kept = self::line('warning', 'ri-close-circle', 'review');

            // the money of an order paid already or whose plan ended or changed since waits for staff too: no lead
            // names these
            return [match (true) {
                in_array($done->why, ['cancelled', 'late'], true) => $kept,
                $done->overdue => ['lead' => __('admin.payments.result_change_late_lead')] + $kept,
                default => ['lead' => ''] + $kept,
            }];
        }

        $with = ['code' => $done->code, 'amount' => PaymentReceived::vnd($amount)];
        // the customer's mail is named only when it was handed over, each line having its words with and without it
        $told = $done->mailed ? '' : '_no_mail';
        $lines = [];
        if ($amount > $order['amount_vnd']) {
            $lines[] = ['text' => __('admin.payments.result_over'.$told, $with + ['excess' => PaymentReceived::vnd($amount - $order['amount_vnd'])])] + self::line('warning', 'ri-coins', 'over');
        }
        if ($received->greaterThan($order['pay_until']) && $received->lessThanOrEqualTo($order['late_until'])) {
            $lines[] = ['text' => __('admin.payments.result_late'.$told, $with + [
                'due' => $order['pay_until']->setTimezone(self::ZONE)->format('d/m'), 'received' => $received->setTimezone(self::ZONE)->format('d/m'),
            ])] + self::line('info', 'ri-time', 'late');
        }

        if ($lines === []) {
            $lines[] = ['text' => __('admin.payments.result_full'.$told, $with)] + self::line('info', 'ri-checkbox-circle', 'full');
        }

        return $lines;
    }

    /** @return array{color: string, icon: string, lead: string, text: string} */
    private static function line(string $color, string $icon, string $key): array
    {
        return ['color' => $color, 'icon' => $icon, 'lead' => __('admin.payments.result_'.$key.'_lead'), 'text' => __('admin.payments.result_'.$key)];
    }

    /** @return array{color: string, icon: string, lead: string, text: string} */
    private static function done(string $text): array
    {
        return ['color' => 'success', 'icon' => 'ri-checkbox-circle', 'lead' => '', 'text' => $text];
    }

    /** @return array{color: string, icon: string, lead: string, text: string} */
    private static function refusal(string $reason): array
    {
        return ['color' => 'info', 'icon' => 'ri-refresh', 'lead' => '', 'text' => (new CheckoutRefused($reason))->text()];
    }

    /** @return array{color: string, icon: string, lead: string, text: string} */
    private static function notRequested(string $code): array
    {
        return ['color' => 'warning', 'icon' => 'ri-error-warning', 'lead' => '', 'text' => __('admin.payments.buyer_not_requested', ['code' => $code])];
    }

    /**
     * «Chuyển sang đơn khác của cùng khách»: the money of $row pays the order chosen, told as a recorded payment is.
     * Whether that order is the same customer's and still takes money is the Action's to say, under its locks.
     *
     * @param  array{item: string|null, code: string, amount_vnd: int}  $row
     */
    private function move(User $user, array $row): void
    {
        $received = $this->receivedTime();
        $order = $this->target === '' ? null : app(PaymentDesk::class)->order($user, $this->target);
        if ($order === null) {
            $this->addError('target', $this->target === '' ? __('admin.payments.target_required') : (new CheckoutRefused(CheckoutRefused::CHECKOUT_NOT_FOUND))->text());
        } elseif ($order['amount_vnd'] !== $row['amount_vnd']) {
            // the whole transfer pays an order due exactly that: a smaller one would leave an excess (what an order is due never changes)
            $this->addError('target', (new CheckoutRefused(CheckoutRefused::REFERENCE_WAITING, null, ['code' => $row['code']]))->text());
        }
        if ($received === null || $order === null || $this->errors()->isNotEmpty()) {
            $this->focusFirstError();

            return;
        }

        try {
            $done = app(ResolveAttentionItem::class)->move($user, (string) $row['item'], $order['ulid'], $received, $this->shortNote());
        } catch (AuthorizationException) {
            abort(403);
        } catch (CheckoutRefused $e) {
            $this->notSettled($user, $e);

            return;
        }

        $this->resetDialog();
        $this->say(self::outcome($done, $order, $row['amount_vnd'], $received));
    }

    /** The open «Xử lý» after a refusal: closed when someone else settled the thing meanwhile, else it says why. */
    private function notSettled(User $user, CheckoutRefused $e): void
    {
        // the refusal may name what the other person did instead (the transfer pays another order now)
        if ($e->reason === CheckoutRefused::ALREADY_RESOLVED || app(PaymentDesk::class)->waitingFor($user, $this->settling) === null) {
            $this->resetDialog();
            $this->say([self::refusal(CheckoutRefused::ALREADY_RESOLVED)]);

            return;
        }
        $this->refused($e->reason, $e->text());
        $this->focusFirstError();
    }

    /**
     * What is saved for the customer. A person's invoice needs no tax code or address and the form does not ask for
     * them: those of a company are left out, and those stored for a person are kept while they can be read.
     *
     * @return array<string, string|null>
     */
    private function typedBuyer(User $user, string $tenant): array
    {
        $input = [];
        foreach (SaveBillingAccount::FIELDS as $field) {
            $value = $this->buyer[$field] ?? null;
            $input[$field] = is_string($value) ? $value : null;
        }
        if ($input['buyer_kind'] === 'company') {
            return $input;
        }
        $stored = app(BillingAccounts::class)->find($user, $tenant);
        $kept = $stored !== null && $stored['buyer_kind'] === 'person' ? $stored : null;
        $input['tax_code'] = $kept['tax_code'] ?? null;
        $input['address'] = $kept['address'] ?? null;
        try {
            SaveBillingAccount::buyer($tenant, $input);
        } catch (ValidationException $e) {
            foreach (['tax_code', 'address'] as $field) {
                $input[$field] = $e->validator->errors()->has($field) ? null : $input[$field];
            }
        }

        return $input;
    }

    /** The time typed in the date field, in UTC; null, with the reason under the field, when it cannot be read or is still to come. */
    private function receivedTime(): ?CarbonImmutable
    {
        $received = self::typedTime($this->receivedAt);
        if ($received === null) {
            $this->addError('receivedAt', __('catalog.ed.sale_when_invalid'));
        } elseif ($received->isFuture()) {
            $this->refused(CheckoutRefused::RECEIVED_IN_FUTURE);
        }

        return $received;
    }

    /** Puts a refusal where the screen shows it: under its field, or in the dialog. */
    private function refused(string $reason, ?string $text = null): void
    {
        $text ??= (new CheckoutRefused($reason))->text();
        $field = match ($reason) {
            CheckoutRefused::AMOUNT_INVALID => 'amount',
            CheckoutRefused::REFERENCE_INVALID => 'reference',
            CheckoutRefused::RECEIVED_IN_FUTURE, CheckoutRefused::RECEIVED_BEFORE_ORDER => 'receivedAt',
            CheckoutRefused::NOTE_REQUIRED => 'note',
            // of a move, what the order chosen cannot take stands under the orders to choose from
            CheckoutRefused::REFERENCE_WAITING, CheckoutRefused::MOVE_SAME_ORDER, CheckoutRefused::CHECKOUT_NOT_FOUND,
            CheckoutRefused::PAID_THROUGH_GATEWAY => $this->settleOpen ? 'target' : null,
            default => null,
        };
        if ($field !== null) {
            $this->addError($field, $text);

            return;
        }
        $this->needsNote = $this->needsNote || $reason === CheckoutRefused::REFERENCE_DISMISSED;
        $this->failure = ['reason' => $reason, 'text' => $text];
    }

    private function errors(): MessageBag
    {
        $bag = $this->getErrorBag();

        return $bag instanceof MessageBag ? $bag : new MessageBag;
    }

    private function focusFirstError(): void
    {
        $id = null;
        $inputs = [
            'target' => 'pay-target', 'receivedAt' => $this->settleOpen ? 'pay-moved-received' : 'pay-received', 'amount' => 'pay-amount',
            'reference' => 'pay-reference', 'note' => $this->settleOpen ? 'pay-settle-note' : 'pay-note',
            // in the order the form shows them
            'buyer.buyer_kind' => 'pay-buyer-kind', 'buyer.buyer_name' => 'pay-buyer-name', 'buyer.tax_code' => 'pay-buyer-tax',
            'buyer.invoice_email' => 'pay-buyer-email', 'buyer.address' => 'pay-buyer-address',
        ];
        foreach ($inputs as $field => $input) {
            $id ??= $this->errors()->has($field) ? $input : null;
        }
        $this->dispatch('payments-focus', id: $id ?? 'pay-failure');
    }

    /** @param  list<array{color: string, icon: string, lead: string, text: string}>  $results */
    private function say(array $results): void
    {
        $this->results = $results;
        $this->resultSeq++;
        $this->dispatch('payments-focus', id: 'pay-result');
    }

    private function clearFailure(): void
    {
        $this->resetErrorBag();
        $this->failure = ['reason' => '', 'text' => ''];
    }

    private function resetDialog(bool $keepResults = false): void
    {
        $this->clearFailure();
        $this->recording = $this->settleOpen = $this->buyerOpen = $this->needsNote = $this->unreadable = $this->openedPaid = false;
        $this->order = $this->settling = $this->receivedAt = $this->amount = $this->reference = $this->note = $this->target = '';
        $this->buyer = [];
        $this->way = self::REFUND;
        $this->results = $keepResults ? $this->results : [];
    }

    private function shortNote(): string
    {
        return mb_substr(trim($this->note), 0, ConfirmPayment::NOTE_MAX);
    }

    /** The time typed in the date field, read as Vietnam time; null when it is not one. */
    public static function typedTime(string $typed): ?CarbonImmutable
    {
        try {
            $at = CarbonImmutable::createFromFormat('!Y-m-d\TH:i', substr($typed, 0, 16), self::ZONE);
        } catch (InvalidFormatException) {
            return null;
        }

        return $at instanceof CarbonImmutable && $at->format('Y-m-d\TH:i') === substr($typed, 0, 16) ? $at->utc() : null;
    }

    private function member(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    private function may(User $user, string $permission): bool
    {
        $platform = app(PlatformAccess::class);

        return $platform->isSuperAdmin($user) || $platform->can($user, $permission);
    }

    /** The member, who may read customers' orders. */
    private function reader(): User
    {
        $user = $this->member();
        abort_unless($this->may($user, 'platform.billing.view'), 403);

        return $user;
    }

    /** The member, who may record money and settle it. */
    private function recorder(): User
    {
        $user = $this->reader();
        abort_unless($this->may($user, 'platform.billing.manage'), 403);

        return $user;
    }

    /** The member, who may put a customer's invoice details right: as recorder(), never in a support session. */
    private function corrector(): User
    {
        $user = $this->recorder();
        abort_if(app(SupportSession::class)->active(), 403);

        return $user;
    }
}
