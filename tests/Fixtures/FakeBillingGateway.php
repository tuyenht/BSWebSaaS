<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use App\Modules\Shared\Billing\BillingCustomer;
use App\Modules\Shared\Billing\CheckoutRequest;
use App\Modules\Shared\Billing\CheckoutSession;
use App\Modules\Shared\Billing\GatewayUnavailable;
use App\Modules\Shared\Billing\TransferInstructions;
use App\Modules\Shared\Contracts\BillingGateway;
use InvalidArgumentException;
use LogicException;

/**
 * A payment gateway for tests: keeps what it is asked in memory and answers like the real ones. As `self`
 * (the default) it answers a transfer to make (no reference, no pay link); as `whmcs` a reference and a
 * pay link. A checkout opened again gets the same session, and one opened again with other money is
 * refused (LogicException, compared strictly): it proves a caller never prices an open checkout twice. A
 * checkout once cancelled is never opened again (LogicException): a gateway takes no money for it.
 * failNext() makes the next ensureCustomer, open or cancel throw GatewayUnavailable. Bind it with install()
 * (or app()->instance()).
 */
final class FakeBillingGateway implements BillingGateway
{
    /** @var array<string, BillingCustomer> customer ulid → the customer last ensured */
    public array $customers = [];

    /** @var array<string, CheckoutRequest> */
    private array $opened = [];

    /** @var array<string, CheckoutSession> */
    private array $sessions = [];

    /** @var list<string> */
    private array $cancelled = [];

    private ?GatewayUnavailable $failure = null;

    public function __construct(private readonly string $key = 'self')
    {
        if (! in_array($key, ['self', 'whmcs'], true)) {
            throw new InvalidArgumentException("A gateway is 'self' or 'whmcs', not '{$key}'.");
        }
    }

    public static function install(string $key = 'self'): self
    {
        $gateway = new self($key);
        app()->instance(BillingGateway::class, $gateway);

        return $gateway;
    }

    #[\Override]
    public function key(): string
    {
        return $this->key;
    }

    #[\Override]
    public function ensureCustomer(BillingCustomer $customer): string
    {
        $this->failIfAsked();

        $this->customers[$customer->tenantUlid] = $customer;

        return 'fake-'.$customer->tenantUlid;
    }

    #[\Override]
    public function openCheckout(CheckoutRequest $request): CheckoutSession
    {
        $this->failIfAsked();

        if (in_array($request->checkoutUlid, $this->cancelled, true)) {
            throw new LogicException("Checkout {$request->checkoutUlid} was cancelled: a cancelled checkout is never opened again.");
        }

        $known = $this->opened[$request->checkoutUlid] ?? null;
        if ($known !== null) {
            if (self::money($known) !== self::money($request)) {
                throw new LogicException("Checkout {$request->checkoutUlid} was opened again with other money: an open checkout is never priced again.");
            }

            return $this->sessions[$request->checkoutUlid];
        }

        $session = $this->key === 'self'
            ? new CheckoutSession(null, null, $request->amountVnd > 0
                ? new TransferInstructions('970436', '0123456789', 'CONG TY THU NGHIEM', $request->amountVnd, $request->code)
                : null, $request->expiresAt)
            : new CheckoutSession('FAKE-'.$request->checkoutUlid, 'https://pay.example.test/'.$request->checkoutUlid, null, $request->expiresAt);

        $this->opened[$request->checkoutUlid] = $request;
        $this->sessions[$request->checkoutUlid] = $session;

        return $session;
    }

    #[\Override]
    public function cancelCheckout(string $checkoutUlid): void
    {
        $this->failIfAsked();

        if (! in_array($checkoutUlid, $this->cancelled, true)) {
            $this->cancelled[] = $checkoutUlid;
        }
    }

    /** The next ensureCustomer, openCheckout or cancelCheckout throws $failure (once). */
    public function failNext(GatewayUnavailable $failure): self
    {
        $this->failure = $failure;

        return $this;
    }

    /** @return array<string, CheckoutRequest> checkout ulid → the request it was first opened with */
    public function opened(): array
    {
        return $this->opened;
    }

    /** @return list<string> the checkout ulids asked to be cancelled, each once */
    public function cancelled(): array
    {
        return $this->cancelled;
    }

    private function failIfAsked(): void
    {
        $failure = $this->failure;
        $this->failure = null;
        if ($failure !== null) {
            throw $failure;
        }
    }

    /** @return array<string, mixed> what the customer is asked to pay, and for what, compared with === */
    private static function money(CheckoutRequest $request): array
    {
        return [
            'code' => $request->code, 'lines' => array_map(get_object_vars(...), $request->lines), 'vat' => array_map(get_object_vars(...), $request->vat),
            'net' => $request->netVnd, 'tax' => $request->vatVnd, 'amount' => $request->amountVnd,
        ];
    }
}
