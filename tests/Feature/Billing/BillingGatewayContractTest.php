<?php

use App\Modules\Billing\Gateways\SelfGateway;
use App\Modules\Billing\Support\TransferAccount;
use App\Modules\Shared\Billing\BuyerKind;
use App\Modules\Shared\Billing\CheckoutSession;
use App\Modules\Shared\Billing\GatewayUnavailable;
use App\Modules\Shared\Contracts\BillingGateway;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\BillingMoney;
use Tests\Fixtures\FakeBillingGateway;

/*
 * What every payment gateway promises (Shared\Contracts\BillingGateway; billing-pricing-spec §6, §13.2):
 * every call safe to repeat — a customer gets one client reference, a checkout opened again gets the same
 * session, a cancel repeated or for a checkout the gateway never saw does nothing — and money in integer
 * VND. Each gateway joins the dataset when it is built: the fakes, and phase 1's `self` gateway as the app
 * binds it, with a receiving account set.
 */

dataset('billing gateways', [
    'fake self' => [fn (): BillingGateway => new FakeBillingGateway],
    'fake whmcs' => [fn (): BillingGateway => new FakeBillingGateway('whmcs')],
    'self (bank transfer)' => [function (): BillingGateway {
        TransferAccount::tidy('970436', '0123456789', 'CONG TY THU NGHIEM')->save();

        return tap(app(BillingGateway::class), fn (BillingGateway $gateway) => expect($gateway)->toBeInstanceOf(SelfGateway::class));
    }],
]);

afterEach(function (): void {
    DB::connection('pgsql_admin')->table('platform_settings')->where('group_name', 'billing')->where('key', TransferAccount::KEY)->delete();
});

it('names itself as the checkouts store it', function (BillingGateway $gateway): void {
    expect($gateway->key())->toBeIn(['self', 'whmcs']);
})->with('billing gateways');

it('gives a customer one client reference, however often asked', function (BillingGateway $gateway): void {
    $customer = BillingMoney::customer();
    $ref = $gateway->ensureCustomer($customer);

    expect($ref)->toBeString()->not->toBe('')
        ->and(mb_strlen($ref))->toBeLessThanOrEqual(64)
        ->and($gateway->ensureCustomer($customer))->toBe($ref)
        ->and($gateway->ensureCustomer(BillingMoney::customer(BuyerKind::Person)))->toBe($ref);    // same customer, buyer data changed
})->with('billing gateways');

it('opens a checkout once: the same ulid gets the same session', function (BillingGateway $gateway): void {
    $request = BillingMoney::checkoutRequest();
    $session = $gateway->openCheckout($request);
    $other = $gateway->openCheckout(BillingMoney::checkoutRequest(code: 'ZZ99YY88'));

    expect($gateway->openCheckout($request))->toEqual($session)
        ->and($gateway->openCheckout(BillingMoney::checkoutRequest($request->checkoutUlid)))->toEqual($session)    // rebuilt alike
        ->and($other)->not->toEqual($session)
        ->and($session->expiresAt->lessThanOrEqualTo($request->expiresAt))->toBeTrue();
})->with('billing gateways');

it('asks for the amount due in whole VND', function (BillingGateway $gateway): void {
    // net 333 330 at 8 %: 26 666 (taxed once on the year), amount 359 996
    $request = BillingMoney::checkoutRequest(lines: BillingMoney::lines([[333_330, 1, 0, 'vat', 800]]));
    $session = $gateway->openCheckout($request);

    expect($request->amountVnd)->toBe(359_996);
    if ($gateway->key() === 'self') {
        // a transfer: no reference until the money is confirmed, no pay link, the order code as the content
        expect($session->gatewayRef)->toBeNull()
            ->and($session->payUrl)->toBeNull()
            ->and($session->transfer?->amountVnd)->toBe(359_996)
            ->and($session->transfer?->content)->toContain($request->code);
    } else {
        expect($session->transfer)->toBeNull()
            ->and($session->payUrl)->toStartWith('https://');
    }
})->with('billing gateways');

it('cancels a checkout as often as asked, and one it never saw as a no-op', function (BillingGateway $gateway): void {
    $request = BillingMoney::checkoutRequest();
    $gateway->openCheckout($request);

    expect(fn () => $gateway->cancelCheckout($request->checkoutUlid))->not->toThrow(Throwable::class)
        ->and(fn () => $gateway->cancelCheckout($request->checkoutUlid))->not->toThrow(Throwable::class)
        ->and(fn () => $gateway->cancelCheckout((string) Str::ulid()))->not->toThrow(Throwable::class);
})->with('billing gateways');

it('types every amount of money as an integer', function (): void {
    $money = [];
    foreach (glob(base_path('app/Modules/Shared/Billing/*.php')) ?: [] as $file) {
        $class = new ReflectionClass('App\\Modules\\Shared\\Billing\\'.basename($file, '.php'));
        foreach ($class->getProperties() as $property) {
            if (str_ends_with($property->getName(), 'Vnd')) {
                $type = $property->getType();
                $money[$class->getShortName().'::'.$property->getName()] = $type instanceof ReflectionNamedType ? $type->getName() : (string) $type;
            }
        }
    }

    expect($money)->not->toBeEmpty()
        ->and(array_unique(array_values($money)))->toBe(['int'])
        ->and(array_keys($money))->toContain('CheckoutLine::netVnd', 'CheckoutRequest::amountVnd', 'EInvoiceRequest::adjustVatVnd', 'TransferInstructions::amountVnd');
});

// The fake's own promises, which the tests of the Billing actions rely on.

it('refuses to open a checkout again with other money', function (): void {
    $gateway = new FakeBillingGateway;
    $request = BillingMoney::checkoutRequest();
    $gateway->openCheckout($request);

    expect(fn () => $gateway->openCheckout(BillingMoney::checkoutRequest($request->checkoutUlid, [BillingMoney::line(2)])))
        ->toThrow(LogicException::class, 'never priced again')
        ->and($gateway->opened())->toHaveCount(1)->toHaveKey($request->checkoutUlid);
});

it('tells two order codes apart that only compare equal as numbers', function (): void {
    $gateway = new FakeBillingGateway;
    $request = BillingMoney::checkoutRequest(code: '0001E3');    // '0001E3' == '001000' in PHP: both read as 1000
    $gateway->openCheckout($request);

    expect(fn () => $gateway->openCheckout(BillingMoney::checkoutRequest($request->checkoutUlid, code: '001000')))
        ->toThrow(LogicException::class, 'never priced again');
});

it('never opens a cancelled checkout again', function (): void {
    $gateway = new FakeBillingGateway;
    $request = BillingMoney::checkoutRequest();
    $gateway->openCheckout($request);
    $gateway->cancelCheckout($request->checkoutUlid);
    $neverSeen = BillingMoney::checkoutRequest();
    $gateway->cancelCheckout($neverSeen->checkoutUlid);

    expect(fn () => $gateway->openCheckout($request))->toThrow(LogicException::class, 'never opened again')
        ->and(fn () => $gateway->openCheckout($neverSeen))->toThrow(LogicException::class, 'never opened again')
        ->and($gateway->opened())->toHaveCount(1);
});

it('fails the next call once when told the gateway cannot be reached', function (): void {
    $gateway = FakeBillingGateway::install();
    $request = BillingMoney::checkoutRequest();

    $gateway->failNext(new GatewayUnavailable('timeout'));
    expect(fn () => $gateway->openCheckout($request))->toThrow(GatewayUnavailable::class, 'timeout')
        ->and($gateway->opened())->toBe([])
        ->and($gateway->openCheckout($request))->toBeInstanceOf(CheckoutSession::class)
        ->and(app(BillingGateway::class))->toBe($gateway);

    $gateway->failNext(new GatewayUnavailable('timeout'));
    expect(fn () => $gateway->cancelCheckout($request->checkoutUlid))->toThrow(GatewayUnavailable::class)
        ->and($gateway->cancelled())->toBe([]);
    $gateway->cancelCheckout($request->checkoutUlid);
    $gateway->cancelCheckout($request->checkoutUlid);
    expect($gateway->cancelled())->toBe([$request->checkoutUlid]);

    $customer = BillingMoney::customer();
    $gateway->failNext(new GatewayUnavailable('timeout'));
    expect(fn () => $gateway->ensureCustomer($customer))->toThrow(GatewayUnavailable::class)
        ->and($gateway->customers)->toBe([])
        ->and($gateway->ensureCustomer($customer))->toBe('fake-'.$customer->tenantUlid);
});

it('opens a checkout of 0 VND with no transfer to make', function (): void {
    $session = new FakeBillingGateway()->openCheckout(BillingMoney::checkoutRequest(lines: BillingMoney::lines([[100_000, 1, 100_000, 'vat', 1000]])));

    expect($session->transfer)->toBeNull();
});
