<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use App\Modules\Shared\Billing\EInvoiceRequest;
use App\Modules\Shared\Billing\EInvoiceResult;
use App\Modules\Shared\Billing\EInvoiceStatus;
use App\Modules\Shared\Contracts\EInvoiceIssuer;
use LogicException;

/**
 * An e-invoice issuer for tests: answers Requested, like phase 1's manual issuer, unless issueNext()
 * scripted the next answer (Issued or Failed, like an API issuer). Idempotent per invoice ulid: a
 * Requested or Issued answer is given again for the same ulid, and the same ulid asked again for other
 * money is refused (LogicException, compared strictly); a Failed answer is not kept, so the invoice can be asked again.
 * Every request is recorded. Bind it with install() (or app()->instance()).
 */
final class FakeEInvoiceIssuer implements EInvoiceIssuer
{
    /** @var list<EInvoiceResult> */
    private array $scripted = [];

    /** @var array<string, array{request: EInvoiceRequest, result: EInvoiceResult}> */
    private array $answered = [];

    /** @var list<EInvoiceRequest> */
    private array $requests = [];

    public static function install(): self
    {
        $issuer = new self;
        app()->instance(EInvoiceIssuer::class, $issuer);

        return $issuer;
    }

    #[\Override]
    public function provider(): string
    {
        return 'bkav';
    }

    #[\Override]
    public function issue(EInvoiceRequest $request): EInvoiceResult
    {
        $this->requests[] = $request;

        $known = $this->answered[$request->einvoiceUlid] ?? null;
        if ($known !== null) {
            if (self::money($known['request']) !== self::money($request)) {
                throw new LogicException("Invoice {$request->einvoiceUlid} was asked again for other money.");
            }

            return $known['result'];
        }

        $result = array_shift($this->scripted) ?? new EInvoiceResult(EInvoiceStatus::Requested);
        if ($result->status !== EInvoiceStatus::Failed) {
            $this->answered[$request->einvoiceUlid] = ['request' => $request, 'result' => $result];
        }

        return $result;
    }

    /** The next new invoice gets $result instead of Requested (in the order scripted). */
    public function issueNext(EInvoiceResult $result): self
    {
        $this->scripted[] = $result;

        return $this;
    }

    /** @return list<EInvoiceRequest> every request, repeats included, in order */
    public function requests(): array
    {
        return $this->requests;
    }

    /** @return array<string, mixed> what the invoice bills, and what it is, compared with === */
    private static function money(EInvoiceRequest $request): array
    {
        return [
            'checkout' => $request->checkoutCode, 'kind' => $request->kind, 'replaces' => [$request->replacesSeries, $request->replacesNumber],
            'lines' => array_map(get_object_vars(...), $request->lines), 'vat' => array_map(get_object_vars(...), $request->vat), 'amount' => $request->amountVnd,
            'adjust' => [$request->adjustNetVnd, $request->adjustVatVnd],
        ];
    }
}
