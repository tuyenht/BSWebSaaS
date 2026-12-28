<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Billing;

use App\Modules\Billing\Actions\SaveBillingAccount;
use Closure;
use Illuminate\Validation\ValidationException;

/**
 * The form of who an invoice is made out to (partials/buyer-fields), for the details of a customer and for the buyer
 * of one invoice alike: what it opens with, and what it sends.
 */
final class BuyerForm
{
    /**
     * Every field of the form, filled with what is stored; a buyer of no kind yet is a person.
     *
     * @param  array<string, mixed>|null  $stored
     * @return array<string, string>
     */
    public static function filled(?array $stored): array
    {
        $buyer = [];
        foreach (SaveBillingAccount::FIELDS as $field) {
            $value = $stored[$field] ?? null;
            $buyer[$field] = is_string($value) ? $value : ($field === 'buyer_kind' ? 'person' : '');
        }

        return $buyer;
    }

    /**
     * What is sent of the form $typed. A person's invoice needs no tax code or address and the form does not ask for
     * them: those of a company are left out, and those stored for a person are kept while they can be read.
     *
     * @param  array<array-key, mixed>  $typed
     * @param  array<string, mixed>|null  $stored
     * @param  Closure(array<string, string|null>): mixed  $check  throws ValidationException naming the fields it refuses
     * @return array<string, string|null>
     */
    public static function sent(array $typed, ?array $stored, Closure $check): array
    {
        $input = [];
        foreach (SaveBillingAccount::FIELDS as $field) {
            $value = $typed[$field] ?? null;
            $input[$field] = is_string($value) ? $value : null;
        }
        if ($input['buyer_kind'] === 'company') {
            return $input;
        }
        $kept = $stored !== null && ($stored['buyer_kind'] ?? null) === 'person' ? $stored : [];
        foreach (['tax_code', 'address'] as $field) {
            $value = $kept[$field] ?? null;
            $input[$field] = is_string($value) ? $value : null;
        }
        try {
            $check($input);
        } catch (ValidationException $e) {
            foreach (['tax_code', 'address'] as $field) {
                $input[$field] = $e->validator->errors()->has($field) ? null : $input[$field];
            }
        }

        return $input;
    }
}
