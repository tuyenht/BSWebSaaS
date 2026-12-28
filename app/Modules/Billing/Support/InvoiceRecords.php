<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Exceptions\InvoiceRefused;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use stdClass;

/**
 * The e-invoices that have left the staff queue (InvoiceQueue): those issued, and the requests for a replacement
 * or an adjustment staff withdrew (WithdrawInvoiceRequest) and nobody recorded as issued since. Both newest
 * first, by a time that never changes once written (2123's and 2144's guard) and then by id; a keyset cursor,
 * never an offset. Each page is one query, read in the order of its partial index (2144) no further than the page
 * needs. A request the issuer failed is in neither list. Each issued invoice says what is refused for it (locks()).
 *
 * Staff holding `platform.billing.view` or a super admin, as the queue. No bigint id leaves here: rows and the
 * cursor name invoices by ulid, and the invoice a replacement or an adjustment is for by its series and number.
 */
final readonly class InvoiceRecords
{
    /** As many as the staff screen shows at most. */
    public const int PAGE_MAX = PaymentDesk::PAGE * PaymentDesk::PAGES_MAX;

    private const string ULID = '/\A[0-9A-HJKMNP-TV-Z]{26}\z/';

    private const string ISSUED = "status = 'issued'";

    private const string WITHDRAWN = "status = 'failed' and withdrawn_at is not null";

    /** What row() reads of the invoices named by `page`, whose `at` is the time of the list. */
    private const string SELECT = <<<'SQL'
        select e.ulid, e.kind, e.buyer_snapshot ->> 'buyer_name' as buyer_name, e.adjust_net_vnd, e.adjust_vat_vnd, c.code, c.amount_vnd,
            r.series as of_series, r.number as of_number, e.series, e.number, e.issued_at, e.lookup_code, e.lookup_url,
            e.corrected_at is not null as is_corrected, e.withdrawn_at, e.withdrawn_reason, u.name as withdrawn_name,
            exists (select 1 from einvoices n where n.replaces_id = e.id and n.kind = 'replacement' and n.status <> 'failed') as is_replaced,
            exists (select 1 from einvoices n where n.replaces_id = e.id and n.kind = 'adjustment' and n.status <> 'failed') as is_adjusted
        from page join einvoices e on e.id = page.id join billing_checkouts c on c.id = e.checkout_id
            left join einvoices r on r.id = e.replaces_id left join users u on u.id = e.withdrawn_by
        order by page.at desc, page.id desc
        SQL;

    public function __construct(private BillingAccess $access) {}

    /**
     * One page of the invoices issued, after the cursor $after (the `next` of the page before; null: from the
     * start). $search: an order code or an invoice number (search()); blank: every one; anything else finds none.
     *
     * `of`: the invoice a replacement or an adjustment is for; `adjust_*`: an adjustment's signed amounts;
     * `corrected`: what staff typed was put right once (CorrectIssuedInvoice); `locks`: what is refused now (locks()).
     *
     * @return array{rows: list<array{invoice: string, kind: string, code: string, amount_vnd: int, buyer_name: string, of: array{series: string, number: int}|null, adjust_net_vnd: int|null, adjust_vat_vnd: int|null, series: string, number: int, issued_at: string, lookup_code: string|null, lookup_url: string|null, corrected: bool, locks: array{adjust: string|null, replace: string|null, fill: string|null, correct: string|null}}>, next: string|null}
     *
     * @throws AuthorizationException without platform.billing.view
     */
    public function issued(User $actor, string $search = '', ?string $after = null, int $limit = PaymentDesk::PAGE): array
    {
        $this->access->authorizeView($actor);
        $from = 'select id, issued_at as at from einvoices where '.self::ISSUED;
        $at = 'issued_at';
        $bindings = [];
        if (! InvoiceDesk::blank($search)) {
            ['code' => $code, 'number' => $number] = self::search($search);
            // each part is one index lookup: the number, or the order by its code and then its few invoices
            $parts = [];
            if ($number !== null) {
                $parts[] = $from.' and number = ?';
                $bindings[] = $number;
            }
            if ($code !== null) {
                $parts[] = "select i.id, i.issued_at as at from billing_checkouts o join einvoices i on i.checkout_id = o.id where o.code = ? and i.status = 'issued'";
                $bindings[] = $code;
            }
            if ($parts === []) {
                return ['rows' => [], 'next' => null];
            }
            $from = 'select id, at from ('.implode(' union ', $parts).') found where true';
            $at = 'at';
        }
        [$rows, $next] = self::read($from, $at, $bindings, self::cursor($after, 'issued_at', self::ISSUED), $limit);

        return ['rows' => array_map(self::issuedRow(...), $rows), 'next' => $next];
    }

    /**
     * The issued invoice $ulid as a row of issued(); null when there is none, or it is not issued.
     *
     * @return array{invoice: string, kind: string, code: string, amount_vnd: int, buyer_name: string, of: array{series: string, number: int}|null, adjust_net_vnd: int|null, adjust_vat_vnd: int|null, series: string, number: int, issued_at: string, lookup_code: string|null, lookup_url: string|null, corrected: bool, locks: array{adjust: string|null, replace: string|null, fill: string|null, correct: string|null}}|null
     *
     * @throws AuthorizationException without platform.billing.view
     */
    public function invoice(User $actor, string $ulid): ?array
    {
        $this->access->authorizeView($actor);
        if (preg_match(self::ULID, $ulid) !== 1) {
            return null;
        }
        [$rows] = self::read('select id, issued_at as at from einvoices where '.self::ISSUED.' and ulid = ?', 'issued_at', [$ulid], null, 1);

        return $rows === [] ? null : self::issuedRow($rows[0]);
    }

    /**
     * One page of the requests withdrawn, after the cursor $after. `withdrawn_by`: the person's name, '' once that
     * account is gone.
     *
     * @return array{rows: list<array{invoice: string, kind: string, code: string, amount_vnd: int, buyer_name: string, of: array{series: string, number: int}|null, adjust_net_vnd: int|null, adjust_vat_vnd: int|null, withdrawn_at: string, withdrawn_by: string, reason: string}>, next: string|null}
     *
     * @throws AuthorizationException without platform.billing.view
     */
    public function withdrawn(User $actor, ?string $after = null, int $limit = PaymentDesk::PAGE): array
    {
        $this->access->authorizeView($actor);
        [$rows, $next] = self::read('select id, withdrawn_at as at from einvoices where '.self::WITHDRAWN, 'withdrawn_at', [],
            self::cursor($after, 'withdrawn_at', 'withdrawn_at is not null'), $limit);

        return ['rows' => array_map(static fn (stdClass $r): array => self::row($r) + [
            'withdrawn_at' => Cast::string($r->withdrawn_at), 'withdrawn_by' => Cast::stringOrNull($r->withdrawn_name) ?? '', 'reason' => Cast::string($r->withdrawn_reason),
        ], $rows), 'next' => $next];
    }

    /**
     * What $typed can be: an order code (8 letters or digits, any case), an invoice number (leading zeros
     * optional), or both, for 8 digits; blanks are dropped from either.
     *
     * @return array{code: string|null, number: int|null}
     */
    private static function search(string $typed): array
    {
        try {
            $number = InvoiceDesk::number($typed);
        } catch (InvoiceRefused) {
            $number = null;
        }

        return ['code' => InvoiceDesk::orderCode($typed), 'number' => $number];
    }

    /**
     * The rows of one page of $from (which selects id and at, and ends in its conditions), newest first by $at.
     *
     * @param  list<mixed>  $bindings
     * @param  array{string, int}|null  $after
     * @return array{list<stdClass>, string|null} [the rows, the cursor of the next page]
     */
    private static function read(string $from, string $at, array $bindings, ?array $after, int $limit): array
    {
        $limit = max(1, min(self::PAGE_MAX, $limit));
        if ($after !== null) {
            $from .= " and ({$at}, id) < (?::timestamptz, ?)";
            $bindings = [...$bindings, ...$after];
        }
        $read = DB::select("with page as ({$from} order by {$at} desc, id desc limit ?) ".self::SELECT, [...$bindings, $limit + 1]);
        $rows = array_values(array_filter($read, static fn (mixed $row): bool => $row instanceof stdClass));
        $page = array_slice($rows, 0, $limit);

        return [$page, count($rows) > $limit ? Cast::string($page[count($page) - 1]->ulid) : null];
    }

    /** @return array{invoice: string, kind: string, code: string, amount_vnd: int, buyer_name: string, of: array{series: string, number: int}|null, adjust_net_vnd: int|null, adjust_vat_vnd: int|null, series: string, number: int, issued_at: string, lookup_code: string|null, lookup_url: string|null, corrected: bool, locks: array{adjust: string|null, replace: string|null, fill: string|null, correct: string|null}} */
    private static function issuedRow(stdClass $r): array
    {
        return self::row($r) + [
            'series' => Cast::string($r->series), 'number' => Cast::int($r->number), 'issued_at' => Cast::string($r->issued_at),
            'lookup_code' => Cast::stringOrNull($r->lookup_code), 'lookup_url' => Cast::stringOrNull($r->lookup_url), 'corrected' => (bool) $r->is_corrected,
            'locks' => self::locks($r),
        ];
    }

    /**
     * Why an issued invoice cannot be adjusted, replaced, given its lookup values or corrected any more, each the reason
     * its Action would refuse with (InvoiceRefused); null: it can. What depends on the amounts typed is the Action's to say.
     *
     * @return array{adjust: string|null, replace: string|null, fill: string|null, correct: string|null}
     */
    private static function locks(stdClass $r): array
    {
        $adjustment = $r->kind === 'adjustment' ? InvoiceRefused::ADJUSTS_ADJUSTMENT : null;

        return [
            'adjust' => $adjustment ?? ($r->is_replaced ? InvoiceRefused::REPLACED : null),
            'replace' => $adjustment ?? ($r->is_replaced ? InvoiceRefused::ALREADY_REPLACED : ($r->is_adjusted ? InvoiceRefused::ADJUSTED : null)),
            'fill' => $r->lookup_code !== null && $r->lookup_url !== null ? InvoiceRefused::LOOKUP_GIVEN : null,
            'correct' => $r->is_corrected ? InvoiceRefused::ALREADY_CORRECTED : null,
        ];
    }

    /** @return array{invoice: string, kind: string, code: string, amount_vnd: int, buyer_name: string, of: array{series: string, number: int}|null, adjust_net_vnd: int|null, adjust_vat_vnd: int|null} */
    private static function row(stdClass $r): array
    {
        return [
            'invoice' => Cast::string($r->ulid), 'kind' => Cast::string($r->kind), 'code' => Cast::string($r->code),
            'amount_vnd' => Cast::int($r->amount_vnd), 'buyer_name' => Cast::string($r->buyer_name),
            'of' => $r->of_number === null ? null : ['series' => Cast::string($r->of_series), 'number' => Cast::int($r->of_number)],
            'adjust_net_vnd' => $r->adjust_net_vnd === null ? null : Cast::int($r->adjust_net_vnd),
            'adjust_vat_vnd' => $r->adjust_vat_vnd === null ? null : Cast::int($r->adjust_vat_vnd),
        ];
    }

    /**
     * Where a cursor points: the time ($column) and id of the invoice it names; null: from the start.
     *
     * @param  literal-string  $column
     * @param  literal-string  $where
     * @return array{string, int}|null
     */
    private static function cursor(?string $after, string $column, string $where): ?array
    {
        if ($after === null) {
            return null;
        }
        $row = preg_match(self::ULID, $after) === 1 ? DB::selectOne("select {$column} as at, id from einvoices where ulid = ? and {$where}", [$after]) : null;
        if (! $row instanceof stdClass) {
            throw new InvalidArgumentException('The cursor names no invoice of the list.');
        }

        return [Cast::string($row->at), Cast::int($row->id)];
    }
}
