<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Platform\Payments;

use App\Modules\Admin\Livewire\Concerns\ConsoleOnly;
use App\Modules\Admin\Support\Billing\BuyerForm;
use App\Modules\Admin\Support\Billing\OrderText;
use App\Modules\Billing\Actions\CorrectInvoiceBuyer;
use App\Modules\Billing\Actions\CorrectIssuedInvoice;
use App\Modules\Billing\Actions\FillInvoiceLookup;
use App\Modules\Billing\Actions\RecordInvoiceIssued;
use App\Modules\Billing\Actions\RequestAdjustment;
use App\Modules\Billing\Actions\RequestReplacement;
use App\Modules\Billing\Actions\RetryInvoice;
use App\Modules\Billing\Actions\WithdrawInvoiceRequest;
use App\Modules\Billing\Exceptions\InvoiceRefused;
use App\Modules\Billing\Notifications\PaymentReceived;
use App\Modules\Billing\Support\BillingAccess;
use App\Modules\Billing\Support\InvoiceDesk;
use App\Modules\Billing\Support\InvoiceQueue;
use App\Modules\Billing\Support\InvoiceRecords;
use App\Modules\Billing\Support\InvoiceSeen;
use App\Modules\Billing\Support\PaymentDesk;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\BoundedRead;
use App\Modules\Shared\Support\Cast;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\MessageBag;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The tab «Hóa đơn» of «Xác nhận tiền đã về» (Index), in three groups, of which only the chosen one is read: the
 * e-invoices still to issue, the longest waiting first (InvoiceQueue); those issued, found by order code or number,
 * and the requests staff withdrew, both newest first (InvoiceRecords).
 * Staff issue one by hand on Bkav and record its series and number here, ask again for an original that failed,
 * or withdraw a replacement or an adjustment that will not be issued; one withdrawn that Bkav issued after all is
 * recorded from the withdrawn ones. The buyer of one not issued is put right (CorrectInvoiceBuyer). Of an issued one
 * staff fill in the lookup values left out (FillInvoiceLookup), put right once what they typed (CorrectIssuedInvoice),
 * or request an adjustment or a replacement (RequestAdjustment, RequestReplacement), which then waits in the first
 * group; what is refused for an invoice is locked in its menu with the reason (InvoiceRecords).
 * Reading needs platform.billing.view, writing platform.billing.manage as well and no support session; every method
 * checks it, and the Actions that write check it again.
 *
 * It decides nothing itself: a refusal that names a field stands under that field, any other at the head of the
 * dialog. What an Action did stands above the list when the row may be gone; when it stays, a toast says it and the
 * focus goes back to the row's «⋯». Invoices are named by their ulid, held in a locked
 * property, with a print of what the dialog opened on (InvoiceSeen), so that what someone else saved meanwhile is told
 * and never written over. Times are Vietnam time, as Bkav shows them.
 */
final class Invoices extends Component
{
    use ConsoleOnly;

    /** Told to Index when an invoice may have left the list, so that its tab counts again. */
    public const string CHANGED = 'payments-invoices-changed';

    public const string WAITING = 'waiting';

    public const string ISSUED = 'issued';

    public const string WITHDRAWN = 'withdrawn';

    /** The groups, in the screen's order. */
    public const array GROUPS = [self::WAITING, self::ISSUED, self::WITHDRAWN];

    /** What an adjustment does to the amounts: more, less, or nothing (information only). */
    public const array DIRECTIONS = ['up', 'down', 'info'];

    /** What the search of the issued invoices takes: an order code or an invoice number. */
    private const int SEARCH_MAX = 60;

    #[Url(except: self::WAITING)]
    public string $group = self::WAITING;

    public string $search = '';

    #[Locked]
    public int $pages = 1;

    /** «Nhập số hóa đơn» is open, for the invoice $invoice (a ulid). */
    public bool $issuing = false;

    /** «Rút yêu cầu» is open, for the invoice $invoice. */
    public bool $withdrawing = false;

    /** «Bổ sung mã tra cứu» is open, for the issued invoice $invoice. */
    public bool $filling = false;

    /** «Sửa thông tin đã nhập» is open, for the issued invoice $invoice. */
    public bool $correcting = false;

    /** «Sửa người mua» is open, for the invoice $invoice, not issued yet. */
    public bool $rebuying = false;

    /** «Yêu cầu hóa đơn điều chỉnh» is open, for the issued invoice $invoice. */
    public bool $adjusting = false;

    /** «Yêu cầu hóa đơn thay thế» is open, for the issued invoice $invoice. */
    public bool $replacing = false;

    #[Locked]
    public string $invoice = '';

    public string $series = '';

    public string $number = '';

    /** When Bkav issued it, as the date field gives it (Vietnam time, «2026-12-26T09:00»). */
    public string $issuedAt = '';

    public string $lookupCode = '';

    public string $lookupUrl = '';

    public string $reason = '';

    /**
     * What the open dialog shows of the invoice, as InvoiceSeen prints it: its details for «Sửa thông tin đã nhập», its
     * buyer for «Sửa người mua» and «Nhập số hóa đơn».
     */
    #[Locked]
    public string $seen = '';

    /**
     * Which lookup values the invoice had when the dialog opened: «Bổ sung mã tra cứu» shows them to read and never sends
     * them, «Sửa thông tin đã nhập» lets none of them be emptied.
     *
     * @var array{code: bool, url: bool}
     */
    #[Locked]
    public array $given = ['code' => false, 'url' => false];

    /** One of DIRECTIONS; the amounts are typed without a sign. */
    public string $direction = 'up';

    /** The adjustment's amount before tax and its tax, as typed. */
    public string $net = '';

    public string $vat = '';

    /** Of an adjustment: what it puts right; of a replacement: why. */
    public string $note = '';

    /** @var array<string, mixed> the buyer's fields (BuyerForm) */
    public array $buyer = [];

    /**
     * Why the open dialog's last press changed nothing, when no single field is to blame; '' = none.
     *
     * @var array{reason: string, text: string}
     */
    #[Locked]
    public array $failure = ['reason' => '', 'text' => ''];

    /**
     * What the last action did, above the list until the next one; '' = nothing to say.
     *
     * @var array{color: string, icon: string, text: string}
     */
    #[Locked]
    public array $result = ['color' => '', 'icon' => '', 'text' => ''];

    #[Locked]
    public int $resultSeq = 0;

    /** Whoever enters the number or the buyer knows that this request was withdrawn (the dialog said so, or it was opened from the withdrawn ones): the next press saves all the same. */
    #[Locked]
    public bool $toldWithdrawn = false;

    public function boot(): void
    {
        $user = auth()->user();
        abort_unless($user instanceof User && app(PlatformAccess::class)->isOperator($user), 403);
    }

    public function updatedGroup(): void
    {
        $this->reader();
        $this->resetDialog();
        $this->search = '';
        $this->pages = 1;
    }

    public function updatedSearch(): void
    {
        $this->reader();
        $this->pages = 1;
    }

    /** «Xóa tìm kiếm»: every issued invoice again, the cursor back in the search box. */
    public function clearSearch(): void
    {
        $this->reader();
        $this->search = '';
        $this->pages = 1;
        $this->dispatch('payments-focus', id: 'inv-search');
    }

    public function loadMore(): void
    {
        $this->reader();
        $shown = PaymentDesk::PAGE * $this->pages;
        $this->pages = min($this->pages + 1, PaymentDesk::PAGES_MAX);
        if ($this->group !== self::WAITING) {
            // «Xem thêm hóa đơn» was pressed: on to the first of the rows it brought, in the table or in the cards, whichever is drawn
            $this->dispatch('payments-focus', id: 'inv-line-'.$shown);
            $this->dispatch('payments-focus', id: 'inv-card-'.$shown);
        }
    }

    /** «Thử lại»: the list is read again by the render that follows. */
    public function reload(): void
    {
        $this->reader();
    }

    public function openIssue(string $ulid): void
    {
        $this->issuing = $this->open($ulid, true);
    }

    public function openWithdraw(string $ulid): void
    {
        $this->withdrawing = $this->open($ulid, false);
    }

    /** «Ghi là đã xuất». A second press after the first went through finds no invoice open and does nothing. */
    public function record(): void
    {
        $user = $this->writer();
        if ($this->invoice === '' || ! $this->issuing) {
            return;
        }
        $this->clearFailure();
        $row = app(InvoiceQueue::class)->invoice($user, $this->invoice);
        if ($row === null) {
            $this->refused(new InvoiceRefused(InvoiceRefused::INVOICE_NOT_FOUND));
            $this->focusFirstError();

            return;
        }

        // every field that cannot be read is named at once
        $at = Index::typedTime($this->issuedAt);
        if ($at === null) {
            $this->addError('issuedAt', __('catalog.ed.sale_when_invalid'));
        }
        foreach ([
            fn (): string => InvoiceDesk::series($this->series),
            fn (): int => InvoiceDesk::number($this->number),
            fn (): ?CarbonImmutable => $at === null ? null : InvoiceDesk::issuedAt($at),
            fn (): ?string => InvoiceDesk::lookupCode($this->lookupCode),
            fn (): ?string => InvoiceDesk::lookupUrl($this->lookupUrl),
        ] as $read) {
            try {
                $read();
            } catch (InvoiceRefused $e) {
                $this->refused($e);
            }
        }
        if ($at === null || $this->errors()->isNotEmpty()) {
            $this->focusFirstError();

            return;
        }

        $unshown = $this->seen === '';
        try {
            $mailed = app(RecordInvoiceIssued::class)->handle($user, $row['invoice'], $this->series, $this->number, $at, $this->lookupCode, $this->lookupUrl, $this->toldWithdrawn, $this->seen);
        } catch (InvoiceRefused $e) {
            // withdrawn while the dialog was open: said once, then recorded, for Bkav may really have issued it
            $this->toldWithdrawn = $this->toldWithdrawn || $e->reason === InvoiceRefused::WITHDRAWN;
            if ($e->reason === InvoiceRefused::CHANGED) {
                // told once as well: the dialog shows the buyer it has now, and the next press is for that one
                $this->seen = InvoiceSeen::buyer(app(InvoiceQueue::class)->buyer($user, $this->invoice));
            }
            $this->refused($e);
            if ($unshown && $e->reason === InvoiceRefused::CHANGED) {
                // nobody need have changed it: the dialog had no buyer to show until now
                $this->failure['text'] = __('admin.payments.inv_buyer_unshown');
            }
            $this->focusFirstError();

            return;
        }

        $said = __($mailed ? 'admin.payments.inv_result_issued' : 'admin.payments.inv_result_issued_no_mail', [
            'number' => OrderText::invoiceNumber(InvoiceDesk::number($this->number)), 'series' => InvoiceDesk::series($this->series), 'code' => $row['code'],
        ]);
        $this->resetDialog();
        $this->say('success', 'ri-checkbox-circle', $said);
    }

    /** «Rút yêu cầu» in the dialog. */
    public function withdraw(): void
    {
        $user = $this->writer();
        if ($this->invoice === '' || ! $this->withdrawing) {
            return;
        }
        $this->clearFailure();
        $row = app(InvoiceQueue::class)->invoice($user, $this->invoice);

        try {
            app(WithdrawInvoiceRequest::class)->handle($user, $this->invoice, $this->reason);
        } catch (InvoiceRefused $e) {
            $this->refused($e);
            $this->focusFirstError();

            return;
        }

        $said = __('admin.payments.inv_result_withdrawn', ['kind' => $row === null ? '' : self::kind($row), 'code' => $row === null ? '' : $row['code']]);
        $this->resetDialog();
        $this->say('success', 'ri-checkbox-circle', $said);
    }

    /** «Bổ sung mã tra cứu»: a value the invoice has already is shown, not asked for. */
    public function openFill(string $ulid): void
    {
        $row = $this->issuedFor($ulid, 'fill');
        if ($row === null) {
            return;
        }
        $this->lookupCode = $row['lookup_code'] ?? '';
        $this->lookupUrl = $row['lookup_url'] ?? '';
        $this->given = ['code' => $row['lookup_code'] !== null, 'url' => $row['lookup_url'] !== null];
        $this->filling = true;
    }

    /** «Sửa thông tin đã nhập»: what the invoice has now, to be put right. */
    public function openCorrect(string $ulid): void
    {
        $row = $this->issuedFor($ulid, 'correct');
        if ($row === null) {
            return;
        }
        $this->series = $row['series'];
        $this->number = OrderText::invoiceNumber($row['number']);
        $this->lookupCode = $row['lookup_code'] ?? '';
        $this->lookupUrl = $row['lookup_url'] ?? '';
        $this->given = ['code' => $row['lookup_code'] !== null, 'url' => $row['lookup_url'] !== null];
        $this->seen = InvoiceSeen::details($row['series'], $row['number'], $row['lookup_code'], $row['lookup_url'], $row['corrected']);
        $this->correcting = true;
    }

    public function openAdjust(string $ulid): void
    {
        $this->adjusting = $this->issuedFor($ulid, 'adjust') !== null;
    }

    public function openReplace(string $ulid): void
    {
        $this->replacing = $this->issuedFor($ulid, 'replace') !== null;
    }

    /** «Sửa người mua»: the buyer this invoice, not issued yet, is made out to; of one withdrawn, only from the withdrawn ones. */
    public function openBuyer(string $ulid): void
    {
        $user = $this->writer();
        $row = app(InvoiceQueue::class)->invoice($user, $ulid);
        $this->resetDialog();
        $known = $row !== null && self::withdrawn($row) && $this->group === self::WITHDRAWN;
        if ($row !== null && self::withdrawn($row) && ! $known) {
            $this->say('info', 'ri-refresh', __('admin.payments.inv_withdrawn_buyer'));

            return;
        }
        if ($row === null || $row['status'] === 'issued') {
            $this->sayRefused(new InvoiceRefused($row === null ? InvoiceRefused::INVOICE_NOT_FOUND : InvoiceRefused::BUYER_FROZEN));

            return;
        }
        $buyer = app(InvoiceQueue::class)->buyer($user, $ulid);
        $this->buyer = BuyerForm::filled($buyer);
        $this->seen = InvoiceSeen::buyer($buyer);
        $this->invoice = $ulid;
        $this->toldWithdrawn = $known;
        $this->rebuying = true;
    }

    /** The buyer's form was closed in the browser: what it held is not kept. */
    #[Renderless]
    public function closeBuyer(): void
    {
        $this->reader();
        if ($this->buyer !== []) {
            $this->clearFailure();
            $this->rebuying = $this->toldWithdrawn = false;
            $this->invoice = $this->seen = '';
            $this->buyer = [];
        }
    }

    /** «Lưu mã tra cứu». As with record(), a second press after the first went through does nothing; so below. */
    public function fillLookup(): void
    {
        $user = $this->writer();
        if ($this->invoice === '' || ! $this->filling) {
            return;
        }
        $this->clearFailure();
        $code = $this->given['code'] ? null : $this->lookupCode;
        $url = $this->given['url'] ? null : $this->lookupUrl;
        $this->readable([fn (): ?string => InvoiceDesk::lookupCode($code), fn (): ?string => InvoiceDesk::lookupUrl($url)]);
        $ulid = $this->invoice;
        $row = app(InvoiceRecords::class)->invoice($user, $ulid);
        if (! $this->attempt(fn () => app(FillInvoiceLookup::class)->handle($user, $ulid, $code, $url))) {
            return;
        }
        $this->done('inv_done_fill', ['number' => $row === null ? '' : OrderText::invoiceNumber($row['number'])]);
    }

    /**
     * «Lưu thông tin đã sửa». A lookup value the invoice has is changed, never emptied; one typed where it had none, and
     * nothing else changed, only fills it in, which leaves the one correction unused. Both are for the invoice as the
     * dialog opened on it.
     */
    public function correct(): void
    {
        $user = $this->writer();
        if ($this->invoice === '' || ! $this->correcting) {
            return;
        }
        $this->clearFailure();
        $this->readable([
            fn (): string => InvoiceDesk::series($this->series),
            fn (): int => InvoiceDesk::number($this->number),
            fn (): ?string => InvoiceDesk::lookupCode($this->lookupCode),
            fn (): ?string => InvoiceDesk::lookupUrl($this->lookupUrl),
        ]);
        foreach (['lookupCode' => 'code', 'lookupUrl' => 'url'] as $field => $held) {
            if ($this->given[$held] && InvoiceDesk::blank($this->{$field})) {
                $this->addError($field, __('admin.payments.inv_lookup_kept'));
            }
        }
        $row = app(InvoiceRecords::class)->invoice($user, $this->invoice);
        if ($row !== null && ! $row['corrected'] && $this->errors()->isEmpty() && $this->fillsOnly($row)) {
            $code = $row['lookup_code'] === null ? $this->lookupCode : null;
            $url = $row['lookup_url'] === null ? $this->lookupUrl : null;
            if ($this->attempt(fn () => app(FillInvoiceLookup::class)->handle($user, $this->invoice, $code, $url, $this->seen))) {
                $this->done('inv_done_fill', ['number' => OrderText::invoiceNumber($row['number'])]);
            }

            return;
        }
        if (! $this->attempt(fn () => app(CorrectIssuedInvoice::class)->handle($user, $this->invoice, $this->series, $this->number, $this->lookupCode, $this->lookupUrl, $this->seen))) {
            return;
        }
        $this->done('inv_done_correct', ['number' => OrderText::invoiceNumber(InvoiceDesk::number($this->number)), 'series' => InvoiceDesk::series($this->series)]);
    }

    /**
     * Whether the boxes of a correction, each of which could be read, differ from the invoice only by a lookup value it had none of.
     *
     * @param  array{series: string, number: int, lookup_code: string|null, lookup_url: string|null, ...}  $row
     */
    private function fillsOnly(array $row): bool
    {
        $code = InvoiceDesk::lookupCode($this->lookupCode);
        $url = InvoiceDesk::lookupUrl($this->lookupUrl);

        return InvoiceDesk::series($this->series) === $row['series'] && InvoiceDesk::number($this->number) === $row['number']
            && in_array($row['lookup_code'], [null, $code], true) && in_array($row['lookup_url'], [null, $url], true)
            && ($code !== $row['lookup_code'] || $url !== $row['lookup_url']);
    }

    /** «Lưu thông tin»: the buyer of this one invoice. */
    public function saveBuyer(): void
    {
        $user = $this->writer();
        if ($this->invoice === '' || ! $this->rebuying) {
            return;
        }
        $this->clearFailure();
        $ulid = $this->invoice;
        $row = app(InvoiceQueue::class)->invoice($user, $ulid);
        $changed = [];
        if (! $this->attempt(function () use ($user, $ulid, &$changed): void {
            $changed = app(CorrectInvoiceBuyer::class)->handle($user, $ulid, BuyerForm::sent($this->buyer, app(InvoiceQueue::class)->buyer($user, $ulid),
                static fn (array $input): mixed => InvoiceDesk::typedBuyer($ulid, $input)), $this->seen, $this->toldWithdrawn);
        })) {
            return;
        }
        $this->done($changed === [] ? 'inv_done_buyer_same' : 'inv_done_buyer', ['code' => $row === null ? '' : $row['code']]);
    }

    /** «Gửi yêu cầu» of an adjustment: the amounts are typed without a sign, which is that of the direction chosen; none for information only. */
    public function adjust(): void
    {
        $user = $this->writer();
        if ($this->invoice === '' || ! $this->adjusting) {
            return;
        }
        $this->clearFailure();
        $sign = match ($this->direction) {
            'up' => 1,
            'down' => -1,
            'info' => 0,
            default => abort(422),
        };
        $net = $sign === 0 ? 0 : $this->adjusted('net');
        $vat = $sign === 0 ? 0 : $this->adjusted('vat');
        if ($sign !== 0 && $net === 0 && $vat === 0) {
            // two amounts of 0 would be an adjustment of information only, which was not chosen
            $this->addError('net', __('admin.payments.inv_amount_invalid'));
        }
        if ((int) $net > 0 && (int) $vat > (int) $net) {
            // no rate gives this: most likely the two were typed into each other's box
            $this->addError('vat', __('admin.payments.inv_vat_over_net'));
        }
        $this->readable([fn (): ?string => InvoiceDesk::note($this->note)]);
        $ulid = $this->invoice;
        $row = app(InvoiceRecords::class)->invoice($user, $ulid);
        if (! $this->attempt(fn () => app(RequestAdjustment::class)->handle($user, $ulid, $sign * (int) $net, $sign * (int) $vat, null, $this->note))) {
            return;
        }
        // the request, as a replacement, is made out to the buyer the invoice has: another one is typed on the request itself
        $this->done('inv_done_adjust', ['number' => $row === null ? '' : OrderText::invoiceNumber($row['number'])]);
    }

    /** «Gửi yêu cầu» of a replacement. */
    public function replace(): void
    {
        $user = $this->writer();
        if ($this->invoice === '' || ! $this->replacing) {
            return;
        }
        $this->clearFailure();
        $ulid = $this->invoice;
        $row = app(InvoiceRecords::class)->invoice($user, $ulid);
        if (! $this->attempt(fn () => app(RequestReplacement::class)->handle($user, $ulid, null, $this->note))) {
            return;
        }
        $this->done('inv_done_replace', ['number' => $row === null ? '' : OrderText::invoiceNumber($row['number'])]);
    }

    /** «Xuất lại»: an original that failed goes back to those waiting to be issued. */
    public function reissue(string $ulid): void
    {
        $user = $this->writer();
        $this->resetDialog();
        $row = app(InvoiceQueue::class)->invoice($user, $ulid);

        try {
            if ($row === null) {
                throw new InvoiceRefused(InvoiceRefused::INVOICE_NOT_FOUND);
            }
            app(RetryInvoice::class)->handle($user, [$row['invoice']]);
        } catch (InvoiceRefused $e) {
            $this->sayRefused($e);

            return;
        }

        $this->say('success', 'ri-checkbox-circle', __('admin.payments.inv_result_reissued', ['code' => $row['code']]));
    }

    public function render(): View
    {
        $user = $this->reader();
        $this->group = in_array($this->group, self::GROUPS, true) ? $this->group : self::WAITING;
        $this->search = mb_substr($this->search, 0, self::SEARCH_MAX);
        $data = ['rows' => [], 'more' => false, 'cut' => false, 'open' => null, 'record' => null, 'buyerMore' => '', 'count' => null];
        $failed = false;

        try {
            $data = app(BoundedRead::class)->run(function () use ($user): array {
                $queue = app(InvoiceQueue::class);
                $now = CarbonImmutable::now();
                $size = PaymentDesk::PAGE * $this->pages;
                [$rows, $next] = match ($this->group) {
                    self::ISSUED => self::lines(app(InvoiceRecords::class)->issued($user, $this->search, null, $size), self::issuedLine(...)),
                    self::WITHDRAWN => self::lines(app(InvoiceRecords::class)->withdrawn($user, null, $size), self::withdrawnLine(...)),
                    default => self::lines($queue->page($user, null, $size), static fn (array $row): array => self::line($row, $now)),
                };
                $open = ($this->issuing || $this->withdrawing || $this->rebuying) && $this->invoice !== '' ? $queue->invoice($user, $this->invoice) : null;
                $record = ($this->filling || $this->correcting || $this->adjusting || $this->replacing) && $this->invoice !== ''
                    ? app(InvoiceRecords::class)->invoice($user, $this->invoice) : null;

                return [
                    'rows' => $rows,
                    'more' => $next !== null && $this->pages < PaymentDesk::PAGES_MAX,
                    // the list stops at PAGES_MAX with more behind it: the screen says so
                    'cut' => $next !== null && $this->pages >= PaymentDesk::PAGES_MAX,
                    'open' => $open === null ? null : self::line($open, $now),
                    'record' => $record === null ? null : self::issuedLine($record),
                    'buyerMore' => $this->issuing && $open !== null ? self::buyerLine($queue->buyer($user, $this->invoice)) : '',
                    // how many wait, on the first group's tab
                    'count' => $queue->count($user),
                ];
            });
        } catch (QueryException $e) {
            if (! BoundedRead::timedOut($e)) {
                report($e);
            }
            $failed = true;
            if ($this->issuing) {
                // the dialog could not show the buyer: the next press shows it before anything is recorded
                $this->seen = '';
            }
        }

        return view('admin::livewire.platform.payments.invoices', $data + [
            'failed' => $failed,
            'found' => $this->group === self::ISSUED && ! InvoiceDesk::blank($this->search) ? trim($this->search) : '',
            // the Actions refuse a support session, so it is offered no button
            'mayWrite' => app(BillingAccess::class)->allows($user) && ! app(SupportSession::class)->active(),
        ]);
    }

    /**
     * A row of the queue in the screen's words. `can`: what it offers: `issue` a requested invoice that may be
     * issued now, `reissue` a failed one, `withdraw` a requested replacement or adjustment. `info`: an adjustment that
     * changes no amount. A dialog open on it may find
     * it issued or withdrawn meanwhile, and says so.
     *
     * @param  array{invoice: string, kind: string, status: string, code: string, amount_vnd: int, buyer_name: string, requested_at: string, paid_at: string, of: array{series: string, number: int}|null, adjust_net_vnd: int|null, adjust_vat_vnd: int|null, waiting: string|null}  $row
     * @return array{ulid: string, kind: string, change: string, code: string, buyer: string, amount: string, waited: string, color: string, badge: string, why: string, info: bool, can: array{issue: bool, reissue: bool, withdraw: bool}}
     */
    public static function line(array $row, CarbonImmutable $now): array
    {
        $requested = $row['status'] === 'requested';
        [$color, $badge] = match (true) {
            $row['waiting'] !== null => ['secondary', 'admin.payments.inv_badge_hold'],
            $requested => ['info', 'admin.payments.inv_badge_waiting'],
            $row['status'] === 'issued' => ['success', 'admin.payments.inv_group_issued'],
            self::withdrawn($row) => ['secondary', 'admin.payments.inv_group_withdrawn'],
            default => ['danger', 'admin.payments.inv_badge_failed'],
        };

        return [
            'ulid' => $row['invoice'], 'kind' => self::kind($row), 'change' => self::change($row), 'code' => $row['code'], 'buyer' => $row['buyer_name'],
            'amount' => self::amount($row), 'waited' => self::waited(CarbonImmutable::parse($row['requested_at']), $now),
            'color' => $color, 'badge' => __($badge),
            // what it waits for; what to do about it is said when the dialog refuses it
            'why' => $row['waiting'] === null ? '' : self::firstSentence((new InvoiceRefused($row['waiting']))->text()),
            'info' => $row['kind'] === 'adjustment' && (int) $row['adjust_net_vnd'] === 0 && (int) $row['adjust_vat_vnd'] === 0,
            'can' => [
                'issue' => $requested && $row['waiting'] === null,
                'reissue' => $row['status'] === 'failed' && $row['kind'] === 'original',
                'withdraw' => $requested && $row['kind'] !== 'original',
            ],
        ];
    }

    /**
     * An issued invoice in the screen's words. `fill`: where it offers «Bổ sung mã tra cứu», on the row ('button') while it
     * has no lookup code, in the menu while only the link is missing, or nowhere ('').
     *
     * @param  array{invoice: string, kind: string, code: string, amount_vnd: int, buyer_name: string, of: array{series: string, number: int}|null, adjust_net_vnd: int|null, adjust_vat_vnd: int|null, series: string, number: int, issued_at: string, lookup_code: string|null, lookup_url: string|null, corrected: bool, locks: array{adjust: string|null, replace: string|null, fill: string|null, correct: string|null}}  $row
     * @return array{ulid: string, kind: string, change: string, code: string, buyer: string, amount: string, series: string, number: string, at: string, lookup: string, link: string, corrected: bool, fill: string, locks: array{adjust: string, replace: string, fill: string, correct: string}}
     */
    private static function issuedLine(array $row): array
    {
        return self::what($row) + [
            'series' => $row['series'], 'number' => OrderText::invoiceNumber($row['number']), 'at' => self::moment($row['issued_at']),
            // the link is the provider's, typed by staff: only an https address is opened
            'lookup' => $row['lookup_code'] ?? '', 'link' => $row['lookup_url'] !== null && str_starts_with($row['lookup_url'], 'https://') ? $row['lookup_url'] : '',
            'corrected' => $row['corrected'],
            'fill' => $row['lookup_code'] === null ? 'button' : ($row['lookup_url'] === null ? 'menu' : ''),
            'locks' => array_map(static fn (?string $reason): string => $reason === null ? '' : (new InvoiceRefused($reason))->text(), $row['locks']),
        ];
    }

    /**
     * A withdrawn request in the screen's words. `by`: '' once that account is gone.
     *
     * @param  array{invoice: string, kind: string, code: string, amount_vnd: int, buyer_name: string, of: array{series: string, number: int}|null, adjust_net_vnd: int|null, adjust_vat_vnd: int|null, withdrawn_at: string, withdrawn_by: string, reason: string}  $row
     * @return array{ulid: string, kind: string, change: string, code: string, buyer: string, amount: string, at: string, by: string, reason: string}
     */
    private static function withdrawnLine(array $row): array
    {
        return self::what($row) + ['at' => self::moment($row['withdrawn_at']), 'by' => $row['withdrawn_by'], 'reason' => $row['reason']];
    }

    /**
     * @param  array{invoice: string, kind: string, code: string, amount_vnd: int, buyer_name: string, of: array{series: string, number: int}|null, adjust_net_vnd: int|null, adjust_vat_vnd: int|null}  $row
     * @return array{ulid: string, kind: string, change: string, code: string, buyer: string, amount: string}
     */
    private static function what(array $row): array
    {
        return ['ulid' => $row['invoice'], 'kind' => self::kind($row), 'change' => self::change($row), 'code' => $row['code'], 'buyer' => $row['buyer_name'], 'amount' => self::amount($row)];
    }

    /**
     * A page a reader returned, each row put in the screen's words by $line.
     *
     * @template TRow of array<string, mixed>
     * @template TLine of array<string, mixed>
     *
     * @param  array{rows: list<TRow>, next: string|null}  $page
     * @param  Closure(TRow): TLine  $line
     * @return array{list<TLine>, string|null}
     */
    private static function lines(array $page, Closure $line): array
    {
        return [array_map($line, $page['rows']), $page['next']];
    }

    private static function moment(string $at): string
    {
        return CarbonImmutable::parse($at)->setTimezone(Index::ZONE)->format('d/m/Y H:i');
    }

    /** @param  array{kind: string, of: array{series: string, number: int}|null}  $row */
    private static function kind(array $row): string
    {
        return OrderText::invoiceKind($row['kind'], $row['of'] === null ? null : $row['of']['number']);
    }

    /**
     * What an adjustment does to the amounts, «tăng 100.000 ₫ · thuế 10.000 ₫» (the two never move opposite ways); '' for any other invoice.
     *
     * @param  array{kind: string, adjust_net_vnd: int|null, adjust_vat_vnd: int|null}  $row
     */
    private static function change(array $row): string
    {
        if ($row['kind'] !== 'adjustment') {
            return '';
        }
        $net = (int) $row['adjust_net_vnd'];
        $vat = (int) $row['adjust_vat_vnd'];

        return $net === 0 && $vat === 0
            ? __('admin.payments.inv_info_only')
            : __($net + $vat < 0 ? 'admin.payments.inv_down' : 'admin.payments.inv_up', ['net' => PaymentReceived::vnd(abs($net)), 'vat' => PaymentReceived::vnd(abs($vat))]);
    }

    /**
     * What the invoice is for: of an adjustment, its amount before tax and its tax together with their sign; else the order's amount.
     *
     * @param  array{kind: string, amount_vnd: int, adjust_net_vnd: int|null, adjust_vat_vnd: int|null}  $row
     */
    private static function amount(array $row): string
    {
        $amount = $row['kind'] === 'adjustment' ? (int) $row['adjust_net_vnd'] + (int) $row['adjust_vat_vnd'] : $row['amount_vnd'];

        return ($amount < 0 ? '−' : '').PaymentReceived::vnd(abs($amount));
    }

    /**
     * What the invoice says of buyer $buyer beside the name, to hold against Bkav: tax code, address, e-mail.
     *
     * @param  array<string, string|null>|null  $buyer
     */
    private static function buyerLine(?array $buyer): string
    {
        return implode(' · ', array_filter([$buyer['tax_code'] ?? '', $buyer['address'] ?? '', $buyer['invoice_email'] ?? ''], static fn (string $part): bool => $part !== ''));
    }

    /** «2 ngày · từ 23/12 10:05»: whole days, below one whole hours, below one whole minutes. */
    private static function waited(CarbonImmutable $since, CarbonImmutable $now): string
    {
        $minutes = max(0, intdiv($now->getTimestamp() - $since->getTimestamp(), 60));
        [$unit, $n] = match (true) {
            $minutes >= 1440 => ['days', intdiv($minutes, 1440)],
            $minutes >= 60 => ['hours', intdiv($minutes, 60)],
            default => ['minutes', $minutes],
        };

        return __('admin.payments.inv_waited', [
            'time' => trans_choice('admin.payments.inv_'.$unit, $n, ['n' => $n]), 'at' => $since->setTimezone(Index::ZONE)->format('d/m H:i'),
        ]);
    }

    private static function firstSentence(string $text): string
    {
        return preg_match('/\A.+?(?:。|\.(?=\s|\z))/us', $text, $m) === 1 ? $m[0] : $text;
    }

    /**
     * Whether the dialog may open for invoice $ulid, to enter its number ($issue) or to withdraw it. The list may be
     * older than what others did: the invoice is read again, and the line above the list says why the dialog stays shut.
     * From the withdrawn ones its number is entered with no word that it was withdrawn: the list says so.
     */
    private function open(string $ulid, bool $issue): bool
    {
        $row = app(InvoiceQueue::class)->invoice($this->writer(), $ulid);
        $this->resetDialog();
        $known = $row !== null && self::withdrawn($row) && $issue && $this->group === self::WITHDRAWN;
        if ($row !== null && self::withdrawn($row) && ! $known) {
            $this->say('info', 'ri-refresh', __('admin.payments.inv_withdrawn_already'));

            return false;
        }
        $reason = match (true) {
            $row === null => InvoiceRefused::INVOICE_NOT_FOUND,
            $row['status'] === 'issued' => InvoiceRefused::ALREADY_ISSUED,
            $issue => $row['waiting'],
            $row['kind'] === 'original' => InvoiceRefused::NOT_WITHDRAWABLE,
            default => null,
        };
        if ($reason !== null) {
            $this->sayRefused(new InvoiceRefused($reason));

            return false;
        }
        $this->invoice = $ulid;
        $this->toldWithdrawn = $known;
        $this->seen = $issue ? InvoiceSeen::buyer(app(InvoiceQueue::class)->buyer($this->writer(), $ulid)) : '';

        return true;
    }

    /**
     * The issued invoice $ulid, held for a dialog that does $what (a key of InvoiceRecords' `locks`); null when it cannot
     * be done, with the reason above the list: the list may be older than what others did.
     *
     * @return array{invoice: string, kind: string, code: string, amount_vnd: int, buyer_name: string, of: array{series: string, number: int}|null, adjust_net_vnd: int|null, adjust_vat_vnd: int|null, series: string, number: int, issued_at: string, lookup_code: string|null, lookup_url: string|null, corrected: bool, locks: array{adjust: string|null, replace: string|null, fill: string|null, correct: string|null}}|null
     */
    private function issuedFor(string $ulid, string $what): ?array
    {
        $row = app(InvoiceRecords::class)->invoice($this->writer(), $ulid);
        $this->resetDialog();
        $reason = $row === null ? InvoiceRefused::INVOICE_NOT_FOUND : $row['locks'][$what] ?? null;
        if ($reason !== null) {
            $this->sayRefused(new InvoiceRefused($reason));

            return null;
        }
        $this->invoice = $ulid;

        return $row;
    }

    /** The amount typed in $field ('net' or 'vat'), blank as 0; null, with the reason under the field, when it is none. */
    private function adjusted(string $field): ?int
    {
        $typed = $field === 'net' ? $this->net : $this->vat;
        $amount = InvoiceDesk::blank($typed) ? 0 : PaymentDesk::amount($typed);
        if ($amount === null || $amount > RequestAdjustment::MAX_VND) {
            $this->addError($field, $amount === null ? __('admin.payments.inv_amount_invalid') : (new InvoiceRefused(InvoiceRefused::AMOUNT_INVALID))->text());

            return null;
        }

        return $amount;
    }

    /**
     * Reads every field of $reads, so that all that cannot be read are named at once.
     *
     * @param  list<Closure(): mixed>  $reads
     */
    private function readable(array $reads): void
    {
        foreach ($reads as $read) {
            try {
                $read();
            } catch (InvoiceRefused $e) {
                $this->refused($e);
            }
        }
    }

    /**
     * Runs $action once every field could be read. False when a field or the Action refused: the dialog stays, what was
     * typed kept, the focus on the first thing to put right.
     *
     * @param  Closure(): mixed  $action
     */
    private function attempt(Closure $action): bool
    {
        if ($this->errors()->isEmpty()) {
            try {
                $action();

                return true;
            } catch (InvoiceRefused $e) {
                $this->refused($e);
            } catch (ValidationException $e) {
                foreach ($e->validator->errors()->messages() as $field => $messages) {
                    $this->addError('buyer.'.$field, Cast::string($messages[0] ?? ''));
                }
            }
        }
        $this->focusFirstError();

        return false;
    }

    /**
     * An Action went through on a row that stays: the dialog closes, a toast says it, the focus is on the row's «⋯», in
     * the table or in the cards, whichever is drawn.
     *
     * @param  array<string, string>  $with
     */
    private function done(string $key, array $with): void
    {
        $ulid = $this->invoice;
        $this->resetDialog();
        $this->dispatch('bs-toast', text: __('admin.payments.'.$key, $with));
        $this->dispatch('payments-focus', id: 'inv-more-row-'.$ulid);
        $this->dispatch('payments-focus', id: 'inv-more-card-'.$ulid);
        $this->changed();
    }

    /**
     * A replacement or an adjustment staff withdrew: it is never asked again, so `failed` says no more than that.
     *
     * @param  array{kind: string, status: string}  $row
     */
    private static function withdrawn(array $row): bool
    {
        return $row['status'] === 'failed' && $row['kind'] !== 'original';
    }

    /** Puts a refusal where the open dialog shows it: under its field, or at the head. */
    private function refused(InvoiceRefused $e): void
    {
        $field = match ($e->reason) {
            InvoiceRefused::SERIES_INVALID => 'series',
            InvoiceRefused::NUMBER_INVALID => 'number',
            InvoiceRefused::ISSUED_IN_FUTURE, InvoiceRefused::ISSUED_BEFORE_ORDER, InvoiceRefused::ISSUED_BEFORE_INVOICE => 'issuedAt',
            InvoiceRefused::LOOKUP_CODE_INVALID => 'lookupCode',
            InvoiceRefused::LOOKUP_URL_INVALID => 'lookupUrl',
            InvoiceRefused::REASON_REQUIRED => 'reason',
            InvoiceRefused::NOTE_TOO_LONG => $this->withdrawing ? 'reason' : 'note',
            InvoiceRefused::VAT_MISSING => 'vat',
            default => null,
        };
        if ($field !== null) {
            $this->addError($field, $e->text());

            return;
        }
        $this->failure = ['reason' => $e->reason, 'text' => match (true) {
            // of these two the dialog knows more than the Action: where to go now, and which press comes next
            $this->rebuying && $e->reason === InvoiceRefused::WITHDRAWN => __('admin.payments.inv_withdrawn_buyer'),
            $this->issuing && $e->reason === InvoiceRefused::CHANGED => __($this->toldWithdrawn ? 'admin.payments.inv_buyer_changed_withdrawn' : 'admin.payments.inv_buyer_changed'),
            default => $e->text(),
        }];
        // someone else may have recorded or withdrawn it meanwhile
        $this->changed();
    }

    private function errors(): MessageBag
    {
        $bag = $this->getErrorBag();

        return $bag instanceof MessageBag ? $bag : new MessageBag;
    }

    private function focusFirstError(): void
    {
        $id = null;
        // in the order the dialogs show them
        foreach (['series' => 'inv-series', 'number' => 'inv-number', 'issuedAt' => 'inv-issued', 'lookupCode' => 'inv-code', 'lookupUrl' => 'inv-url', 'reason' => 'inv-reason',
            'net' => 'inv-net', 'vat' => 'inv-vat', 'note' => 'inv-note', 'buyer.buyer_kind' => 'inv-buyer-kind', 'buyer.buyer_name' => 'inv-buyer-name',
            'buyer.tax_code' => 'inv-buyer-tax', 'buyer.invoice_email' => 'inv-buyer-email', 'buyer.address' => 'inv-buyer-address'] as $field => $input) {
            $id ??= $this->errors()->has($field) ? $input : null;
        }
        $this->dispatch('payments-focus', id: $id ?? 'inv-failure');
    }

    private function sayRefused(InvoiceRefused $e): void
    {
        $e->reason === InvoiceRefused::NOT_WRITTEN ? $this->say('danger', 'ri-tools', $e->text()) : $this->say('info', 'ri-refresh', $e->text());
    }

    private function say(string $color, string $icon, string $text): void
    {
        $this->result = ['color' => $color, 'icon' => $icon, 'text' => $text];
        $this->resultSeq++;
        $this->dispatch('payments-focus', id: 'inv-result');
        $this->changed();
    }

    private function changed(): void
    {
        $this->dispatch(self::CHANGED);
    }

    private function clearFailure(): void
    {
        $this->resetErrorBag();
        $this->failure = ['reason' => '', 'text' => ''];
    }

    private function resetDialog(): void
    {
        $this->clearFailure();
        $this->issuing = $this->withdrawing = $this->filling = $this->correcting = $this->rebuying = $this->adjusting = $this->replacing = $this->toldWithdrawn = false;
        $this->invoice = $this->seen = $this->series = $this->number = $this->issuedAt = $this->lookupCode = $this->lookupUrl = $this->reason = $this->net = $this->vat = $this->note = '';
        $this->direction = 'up';
        $this->given = ['code' => false, 'url' => false];
        $this->buyer = [];
        $this->result = ['color' => '', 'icon' => '', 'text' => ''];
    }

    /** The member, who may read customers' invoices. */
    private function reader(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);
        app(BillingAccess::class)->authorizeView($user);

        return $user;
    }

    /** The member, who may change customers' invoices, never in a support session. */
    private function writer(): User
    {
        $user = $this->reader();
        app(BillingAccess::class)->authorize($user);
        app(SupportSession::class)->forbid();

        return $user;
    }
}
