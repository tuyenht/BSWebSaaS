<?php

declare(strict_types=1);

namespace App\Modules\Billing\Jobs;

use App\Modules\Billing\Support\AdjustmentTurn;
use App\Modules\Billing\Support\InvoiceDesk;
use App\Modules\Billing\Support\InvoiceLocks;
use App\Modules\Shared\Billing\BillingCustomer;
use App\Modules\Shared\Billing\CheckoutLine;
use App\Modules\Shared\Billing\EInvoiceKind;
use App\Modules\Shared\Billing\EInvoiceRequest;
use App\Modules\Shared\Billing\EInvoiceResult;
use App\Modules\Shared\Billing\EInvoiceStatus;
use App\Modules\Shared\Billing\TaxCode;
use App\Modules\Shared\Billing\VatMath;
use App\Modules\Shared\Contracts\EInvoiceIssuer;
use App\Modules\Shared\Support\Cast;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use stdClass;

/**
 * Asks the bound e-invoice issuer for one invoice by its ulid (the issuer's idempotency key): an original,
 * or a replacement or an adjustment of the issued invoice it names. Writes its answer: Requested (phase 1's
 * manual issuer, every time) → nothing, the invoice waits in the staff queue; Issued → marked issued
 * through InvoiceLocks, the customer e-mailed after the commit; Failed → marked failed, its error code in
 * the Audit log and the app log (the table has no column for it), for staff to ask again (RetryInvoice) or
 * to request another.
 *
 * An adjustment goes to the issuer only in its turn: just before the issuer is asked, under its order's lock,
 * no earlier adjustment of the order may still be requested and the order's invoiced amount, counting the
 * adjustments issued and this one, must stay at zero or above (AdjustmentTurn). Otherwise it is not asked and
 * waits in the queue («đang chờ», with the reason); once an adjustment is answered (issued or failed), the
 * order's next one is asked for.
 *
 * Dispatched after the commit that requests an invoice (the CheckoutPaid listener, a staff retry or
 * request), and by the `billing:issue-invoices` sweep for every invoice still requested: after-commit
 * work can be lost (a listener that throws first, the queue down), so the event is never the only way in.
 * Safe to run twice, at once too: the issuer answers the same ulid the same way, and an answer is written
 * only to an invoice still requested, under its checkout's and its own lock; an invoice issued or failed
 * meanwhile is never moved back by a later answer. The issuer is asked outside any transaction (phase 2
 * calls an API).
 */
final class IssueEInvoiceJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    public function __construct(public string $einvoiceUlid)
    {
        $this->afterCommit();
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(EInvoiceIssuer $issuer): void
    {
        $row = DB::selectOne(<<<'SQL'
            select e.ulid, e.kind, e.status, e.buyer_snapshot, e.checkout_id, e.adjust_net_vnd, e.adjust_vat_vnd, r.series as of_series,
                r.number as of_number, c.code, c.amount_vnd, c.paid_at, t.ulid as tenant_ulid
            from einvoices e join billing_checkouts c on c.id = e.checkout_id join tenants t on t.id = c.tenant_id
            left join einvoices r on r.id = e.replaces_id
            where e.ulid = ?
            SQL, [$this->einvoiceUlid]);
        if (! $row instanceof stdClass || $row->status !== 'requested') {
            return;
        }
        $adjustment = $row->kind === 'adjustment';
        if ($adjustment && ! InvoiceLocks::run(fn (InvoiceLocks $locks): bool => $this->inTurn($locks))) {
            return;
        }

        $snapshot = json_decode(Cast::string($row->buyer_snapshot), true, flags: JSON_THROW_ON_ERROR);
        $buyer = BillingCustomer::fromSnapshot(Cast::string($row->tenant_ulid), is_array($snapshot) ? $snapshot : []);
        $lines = self::lines(Cast::int($row->checkout_id));
        $result = $issuer->issue(new EInvoiceRequest(
            Cast::string($row->ulid), Cast::string($row->code), EInvoiceKind::from(Cast::string($row->kind)),
            $row->of_series === null ? null : Cast::string($row->of_series), $row->of_number === null ? null : Cast::int($row->of_number), $buyer,
            $lines, VatMath::vatLines($lines), Cast::int($row->amount_vnd), CarbonImmutable::parse(Cast::string($row->paid_at)),
            $adjustment ? Cast::int($row->adjust_net_vnd) : null, $adjustment ? Cast::int($row->adjust_vat_vnd) : null,
        ));
        if ($result->status === EInvoiceStatus::Requested) {
            return;
        }

        $written = InvoiceLocks::run(fn (InvoiceLocks $locks): bool => $this->write($locks, $result, $buyer, Cast::string($row->code)));
        if ($written && $result->status === EInvoiceStatus::Issued) {
            InvoiceDesk::mail($this->einvoiceUlid);
        }
        if ($written && $adjustment && ($next = AdjustmentTurn::next(Cast::int($row->checkout_id))) !== null) {
            InvoiceDesk::ask($next);
        }
    }

    /** Inside the transaction: whether the adjustment, still requested, may go to the issuer now. */
    private function inTurn(InvoiceLocks $locks): bool
    {
        $invoice = $locks->invoice($this->einvoiceUlid);

        return $invoice !== null && $invoice->status === 'requested' && AdjustmentTurn::waiting(Cast::int($invoice->id)) === null;
    }

    /** Inside the transaction: the answer written to an invoice still requested. */
    private function write(InvoiceLocks $locks, EInvoiceResult $result, BillingCustomer $buyer, string $code): bool
    {
        $invoice = $locks->invoice($this->einvoiceUlid);
        if ($invoice === null || $invoice->status !== 'requested') {
            if ($invoice !== null && $result->status === EInvoiceStatus::Issued
                && [$invoice->series, $invoice->number === null ? null : Cast::int($invoice->number)] !== [$result->series, $result->number]) {
                Log::warning('billing: an issuer answered Issued for an invoice no longer waiting; the row is kept', [
                    'invoice' => $this->einvoiceUlid, 'status' => $invoice->status, 'series' => $result->series, 'number' => $result->number,
                ]);
            }

            return false;
        }

        if ($result->status === EInvoiceStatus::Issued) {
            $locks->issue($invoice, $result, null, $buyer);
            InvoiceDesk::audit(null, 'billing.invoice.issued', [
                'invoice' => $this->einvoiceUlid, 'kind' => $invoice->kind, 'code' => $code, 'series' => $result->series, 'number' => $result->number,
                'lookup_code' => $result->lookupCode, 'lookup_url' => $result->lookupUrl, 'by' => 'issuer',
            ]);

            return true;
        }

        $locks->write($invoice, ['status' => 'failed']);
        InvoiceDesk::audit(null, 'billing.invoice.failed', ['invoice' => $this->einvoiceUlid, 'code' => $code, 'error' => $result->errorCode]);
        Log::warning('billing: the e-invoice issuer failed an invoice', ['invoice' => $this->einvoiceUlid, 'code' => $code, 'error' => $result->errorCode]);

        return true;
    }

    /**
     * The checkout's lines as the invoice bills them (frozen when it was opened), in their order.
     *
     * @return list<CheckoutLine>
     */
    private static function lines(int $checkoutId): array
    {
        $rows = DB::select(<<<'SQL'
            select i.code, l.label, l.quantity, l.unit_price_vnd, l.discount_vnd, l.net_vnd, l.tax_code, l.vat_rate_bp
            from billing_checkout_lines l join billing_items i on i.id = l.item_id
            where l.checkout_id = ?
            order by l.id
            SQL, [$checkoutId]);

        return array_values(array_map(static fn (stdClass $l): CheckoutLine => new CheckoutLine(
            Cast::string($l->code), Cast::string($l->label), Cast::int($l->quantity), Cast::int($l->unit_price_vnd), Cast::int($l->discount_vnd),
            Cast::int($l->net_vnd), TaxCode::from(Cast::string($l->tax_code)), Cast::int($l->vat_rate_bp),
        ), array_filter($rows, static fn (mixed $l): bool => $l instanceof stdClass)));
    }
}
