<?php

declare(strict_types=1);

namespace App\Modules\Shared\Contracts;

/**
 * An e-invoice issuer whose invoices staff issue by hand (phase 1: Bkav's site): asking it sends nothing
 * anywhere and it answers Requested every time, so asking it again changes nothing. The
 * `billing:issue-invoices` sweep asks such an issuer nothing; the one ask after a payment still runs. An
 * issuer that calls a provider never implements this.
 */
interface ManualEInvoiceIssuer extends EInvoiceIssuer {}
