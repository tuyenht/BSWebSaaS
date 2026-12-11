<?php

use App\Modules\Billing\Issuers\ManualBkavIssuer;
use App\Modules\Shared\Billing\EInvoiceKind;
use App\Modules\Shared\Billing\EInvoiceResult;
use App\Modules\Shared\Billing\EInvoiceStatus;
use App\Modules\Shared\Contracts\EInvoiceIssuer;
use Tests\Fixtures\BillingMoney;
use Tests\Fixtures\FakeEInvoiceIssuer;

/*
 * What every e-invoice issuer promises (Shared\Contracts\EInvoiceIssuer; billing-pricing-spec §13.3): it
 * names its provider as einvoices stores it, and issuing is idempotent per invoice ulid — a Requested or
 * Issued answer is given again for the same ulid — with money in integer VND. Each issuer joins the dataset
 * when it is built: the fake, and phase 1's manual Bkav issuer as the app binds it.
 */

dataset('e-invoice issuers', [
    'fake' => [fn (): EInvoiceIssuer => new FakeEInvoiceIssuer],
    'manual Bkav' => [fn (): EInvoiceIssuer => tap(app(EInvoiceIssuer::class), fn (EInvoiceIssuer $issuer) => expect($issuer)->toBeInstanceOf(ManualBkavIssuer::class))],
]);

it('names its provider as einvoices stores it', function (EInvoiceIssuer $issuer): void {
    expect($issuer->provider())->toBe('bkav');
})->with('e-invoice issuers');

it('issues an invoice once: the same ulid gets the same answer', function (EInvoiceIssuer $issuer, EInvoiceKind $kind): void {
    $request = BillingMoney::invoiceRequest(kind: $kind);
    $result = $issuer->issue($request);

    expect($result->status)->toBeIn([EInvoiceStatus::Requested, EInvoiceStatus::Issued, EInvoiceStatus::Failed]);
    if ($result->status !== EInvoiceStatus::Failed) {
        expect($issuer->issue($request))->toEqual($result)
            ->and($issuer->issue(BillingMoney::invoiceRequest($request->einvoiceUlid, $kind)))->toEqual($result);    // rebuilt alike
    }
})->with('e-invoice issuers')->with([EInvoiceKind::Original, EInvoiceKind::Replacement, EInvoiceKind::Adjustment]);

it('bills the checkout in whole VND', function (EInvoiceIssuer $issuer): void {
    $request = BillingMoney::invoiceRequest(lines: BillingMoney::lines([[15, 1, 0, 'vat', 1000], [100, 1, 0, 'exempt', 0]]));

    expect($issuer->issue($request))->toBeInstanceOf(EInvoiceResult::class)
        ->and($request->amountVnd)->toBe(117)->toBeInt();
})->with('e-invoice issuers');

// The fake's own promises, which the tests of the Billing actions rely on.

it('answers requested like the manual issuer, or what a test scripts', function (): void {
    $issuer = FakeEInvoiceIssuer::install();
    $issued = new EInvoiceResult(EInvoiceStatus::Issued, 'BKAV-1', 'C26TAB', 7, issuedAt: now()->toImmutable());

    expect($issuer->issue(BillingMoney::invoiceRequest())->status)->toBe(EInvoiceStatus::Requested)
        ->and($issuer->issueNext($issued)->issue(BillingMoney::invoiceRequest()))->toBe($issued)
        ->and(app(EInvoiceIssuer::class))->toBe($issuer)
        ->and($issuer->requests())->toHaveCount(2);
});

it('lets a failed invoice be asked again on the same ulid', function (): void {
    $issuer = new FakeEInvoiceIssuer;
    $request = BillingMoney::invoiceRequest();
    $issuer->issueNext(new EInvoiceResult(EInvoiceStatus::Failed, errorCode: 'TIMEOUT'));

    expect($issuer->issue($request)->status)->toBe(EInvoiceStatus::Failed)
        ->and($issuer->issue($request)->status)->toBe(EInvoiceStatus::Requested)
        ->and($issuer->issue($request)->status)->toBe(EInvoiceStatus::Requested)
        ->and($issuer->requests())->toHaveCount(3);
});

it('refuses the same invoice asked again for other money', function (): void {
    $issuer = new FakeEInvoiceIssuer;
    $request = BillingMoney::invoiceRequest();
    $issuer->issue($request);

    expect(fn () => $issuer->issue(BillingMoney::invoiceRequest($request->einvoiceUlid, lines: [BillingMoney::line(2)])))
        ->toThrow(LogicException::class, 'other money');
});

it('tells two order codes apart that only compare equal as numbers', function (): void {
    $issuer = new FakeEInvoiceIssuer;
    $request = BillingMoney::invoiceRequest(code: '0001E3');    // '0001E3' == '001000' in PHP: both read as 1000
    $issuer->issue($request);

    expect(fn () => $issuer->issue(BillingMoney::invoiceRequest($request->einvoiceUlid, code: '001000')))
        ->toThrow(LogicException::class, 'other money');
});
