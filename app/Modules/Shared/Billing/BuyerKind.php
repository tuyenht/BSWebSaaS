<?php

declare(strict_types=1);

namespace App\Modules\Shared\Billing;

/** Who an invoice is made out to (billing_accounts.buyer_kind): a person, or a company with a tax code and address. */
enum BuyerKind: string
{
    case Person = 'person';
    case Company = 'company';
}
