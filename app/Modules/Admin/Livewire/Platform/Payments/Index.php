<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Platform\Payments;

use App\Modules\Admin\Livewire\Concerns\ConsoleOnly;
use App\Modules\Billing\Actions\ConfirmPayment;
use App\Modules\Billing\Actions\ResolveAttention;
use App\Modules\Billing\Actions\ResolveAttentionItem;
use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Notifications\PaymentReceived;
use App\Modules\Billing\Support\ConfirmedPayment;
use App\Modules\Billing\Support\PaymentDesk;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\BoundedRead;
use App\Modules\Tenancy\Context\SiteTime;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\MessageBag;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * «Xác nhận tiền đã về» in the platform console: the orders waiting for a bank transfer, «Ghi nhận tiền» for the
 * money seen on the statement, and what waits for staff to settle («Cần xem lại»). Reading needs
 * platform.billing.view, recording and settling platform.billing.manage as well; an operator without the
 * first sees the no-right line and nothing is read. Every action checks its right again, and the writing is the
 * Actions' alone (ConfirmPayment, ResolveAttention, ResolveAttentionItem), which check it too and refuse a
 * support session.
 *
 * The screen says what an Action returned or refused and decides nothing itself: a refusal that names a field
 * stands under that field, any other in the dialog, and what a recorded payment did stands above the list. Orders
 * and things to settle are named by their ulid, held in locked properties. Dates are Vietnam time, as on the
 * bank's statement. The switch that opens checkout to customers (CheckoutSwitch) does not matter here: an order
 * that exists can be paid.
 */
#[Layout('admin::layouts.platform')]
final class Index extends Component
{
    use ConsoleOnly;

    public const string REVIEW = 'review';

    /** The tabs, in the screen's order. */
    public const array TABS = [PaymentDesk::WAITING, self::REVIEW, PaymentDesk::PAID, PaymentDesk::CLOSED];

    public const string ZONE = SiteTime::DEFAULT_ZONE;

    /** What the search takes: the content of a transfer, an order code or an amount. */
    private const int SEARCH_MAX = 60;

    private const string REFUND = 'refund';

    private const string DISMISS = 'dismiss';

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

    /** REFUND or DISMISS. */
    public string $way = self::REFUND;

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

    public function openRecord(string $ulid): void
    {
        $order = app(PaymentDesk::class)->order($this->recorder(), $ulid);
        $this->resetDialog();
        if ($order === null) {
            $this->say([self::refusal(CheckoutRefused::CHECKOUT_NOT_FOUND)]);

            return;
        }
        $this->order = $order['ulid'];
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
        $received = self::typedTime($this->receivedAt);
        if ($received === null) {
            $this->addError('receivedAt', __('catalog.ed.sale_when_invalid'));
        } elseif ($received->isFuture()) {
            $this->refused(CheckoutRefused::RECEIVED_IN_FUTURE);
        }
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

        $this->resetDialog();
        $this->say(self::outcome($done, $order, $amount, $received));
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
            if ($e->reason === CheckoutRefused::ALREADY_RESOLVED) {
                $this->resetDialog();
                $this->say([self::refusal($e->reason)]);

                return;
            }
            $this->refused($e->reason, $e->text());
            $this->focusFirstError();

            return;
        }

        $this->resetDialog();
        $this->say([['color' => 'success', 'icon' => 'ri-checkbox-circle', 'lead' => '', 'text' => __('admin.saved')]]);
    }

    public function render(): View
    {
        $this->tab = in_array($this->tab, self::TABS, true) ? $this->tab : PaymentDesk::WAITING;
        $this->search = mb_substr($this->search, 0, self::SEARCH_MAX);
        $user = $this->member();
        $allowed = $this->may($user, 'platform.billing.view');
        $data = ['counts' => ['waiting' => 0, 'review' => 0], 'rows' => [], 'more' => false, 'cut' => false, 'open' => null, 'thing' => null];
        $failed = false;

        if ($allowed) {
            $desk = app(PaymentDesk::class);
            try {
                $data = app(BoundedRead::class)->run(function () use ($desk, $user): array {
                    $list = $this->tab === self::REVIEW ? $desk->review($user, $this->pages) : $desk->orders($user, $this->tab, $this->search, $this->pages);

                    return [
                        'counts' => $desk->counts($user),
                        'rows' => $list['rows'],
                        'more' => $list['more'] && $this->pages < PaymentDesk::PAGES_MAX,
                        // the list stops at PAGES_MAX with more behind it: the screen says so
                        'cut' => $list['more'] && $this->pages >= PaymentDesk::PAGES_MAX,
                        'open' => $this->recording && $this->order !== '' ? $desk->order($user, $this->order) : null,
                        'thing' => $this->settleOpen && $this->settling !== '' ? $desk->waitingFor($user, $this->settling) : null,
                    ];
                });
            } catch (QueryException $e) {
                if (! BoundedRead::timedOut($e)) {
                    report($e);
                }
                $failed = true;
            }
        }

        $view = view('admin::livewire.platform.payments.index', $data + [
            'allowed' => $allowed,
            'failed' => $failed,
            // the Actions refuse a support session, so it is offered no button
            'mayRecord' => $allowed && $this->may($user, 'platform.billing.manage') && ! app(SupportSession::class)->active(),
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
            // the order is not paid by it: the transfer waits for staff
            return [['text' => __('admin.payments.result_already_waiting')] + self::line('info', 'ri-user-follow', 'already')];
        }
        if ($done->result === ConfirmedPayment::RECORDED) {
            $kept = self::line('warning', 'ri-close-circle', 'review');

            // the money of an order paid already or whose plan ended or changed since waits for staff too: the lead
            // names none of these, so it is left out
            return [in_array($done->why, ['cancelled', 'late'], true) ? $kept : ['lead' => ''] + $kept];
        }

        $with = ['code' => $done->code, 'amount' => PaymentReceived::vnd($amount)];
        $lines = [];
        if ($amount > $order['amount_vnd']) {
            $lines[] = self::line('warning', 'ri-coins', 'over', $with + ['excess' => PaymentReceived::vnd($amount - $order['amount_vnd'])]);
        }
        if ($received->greaterThan($order['pay_until']) && $received->lessThanOrEqualTo($order['late_until'])) {
            $lines[] = self::line('info', 'ri-time', 'late', $with + [
                'due' => $order['pay_until']->setTimezone(self::ZONE)->format('d/m'), 'received' => $received->setTimezone(self::ZONE)->format('d/m'),
            ]);
        }

        if ($lines === []) {
            $full = self::line('info', 'ri-checkbox-circle', 'full', $with);
            $lines[] = $done->mailed ? $full : ['text' => __('admin.payments.result_full_no_mail', $with)] + $full;
        }

        return $lines;
    }

    /**
     * @param  array<string, string>  $with
     * @return array{color: string, icon: string, lead: string, text: string}
     */
    private static function line(string $color, string $icon, string $key, array $with = []): array
    {
        return ['color' => $color, 'icon' => $icon, 'lead' => __('admin.payments.result_'.$key.'_lead'), 'text' => __('admin.payments.result_'.$key, $with)];
    }

    /** @return array{color: string, icon: string, lead: string, text: string} */
    private static function refusal(string $reason): array
    {
        return ['color' => 'info', 'icon' => 'ri-refresh', 'lead' => '', 'text' => (new CheckoutRefused($reason))->text()];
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
        foreach (['receivedAt' => 'pay-received', 'amount' => 'pay-amount', 'reference' => 'pay-reference', 'note' => $this->settleOpen ? 'pay-settle-note' : 'pay-note'] as $field => $input) {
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

    private function resetDialog(): void
    {
        $this->clearFailure();
        $this->recording = $this->settleOpen = $this->needsNote = false;
        $this->order = $this->settling = $this->receivedAt = $this->amount = $this->reference = $this->note = '';
        $this->way = self::REFUND;
        $this->results = [];
    }

    private function shortNote(): string
    {
        return mb_substr(trim($this->note), 0, ConfirmPayment::NOTE_MAX);
    }

    /** The time typed in the date field, read as Vietnam time; null when it is not one. */
    private static function typedTime(string $typed): ?CarbonImmutable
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
}
