<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Exceptions\CheckoutRefused;
use Illuminate\Database\QueryException;
use PDOException;
use Throwable;

/**
 * The one place a database refusal of a billing write becomes a reason a person reads (in four languages,
 * through the exception's text()), instead of a raw error. Only PostgreSQL's first line is read for the
 * constraint's name or a guard's message, never the key values or the SQL after it.
 *
 *  - 23505 on billing_checkouts_one_open_per_subscription or subscriptions_one_plan_per_site: another
 *    checkout for the same subscription or website was opened at the same moment (open_exists).
 *  - 23505 on billing_checkouts_gateway_ref_unique: the transfer's reference already paid another checkout
 *    (reference_taken).
 *  - 23514 on billing_checkouts_paid_check: the amount received is less than the amount due (underpaid).
 *  - The held-price guard's two messages («is held by a running subscription», «is held by a checkout»):
 *    a scheduled price a subscription or a checkout holds is not cancelled. Matched by the message, never
 *    by 23514 alone, which every other CHECK raises too.
 *
 * A 23505 on billing_checkouts_code_unique is no refusal: the opener draws another code.
 */
final class BillingRefusal
{
    public const string HELD_BY_SUBSCRIPTION = 'price_held_by_subscription';

    public const string HELD_BY_CHECKOUT = 'price_held_by_checkout';

    /** The SQLSTATE of $e or of the database error under it, or null. */
    public static function sqlState(Throwable $e): ?string
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof QueryException || $cause instanceof PDOException) {
                $state = $cause->errorInfo[0] ?? null;
                if (is_string($state) && $state !== '') {
                    return $state;
                }
            }
        }

        return null;
    }

    /** A deadlock PostgreSQL broke by failing this transaction (40P01): the whole transaction may run again. */
    public static function deadlock(Throwable $e): bool
    {
        return self::sqlState($e) === '40P01';
    }

    /** The constraint or unique index a 23505 or 23514 names, from the error's first line. */
    public static function constraint(Throwable $e): ?string
    {
        return preg_match('/(?:unique|check) constraint "([^"]+)"/', self::firstLine($e), $m) === 1 ? $m[1] : null;
    }

    /** The CatalogChangeRejected reason of a held-price refusal (HELD_BY_*), or null for anything else. */
    public static function heldPrice(Throwable $e): ?string
    {
        if (self::sqlState($e) !== '23514') {
            return null;
        }
        $line = self::firstLine($e);

        return match (true) {
            preg_match('/billing: price \d+ is held by a running subscription/', $line) === 1 => self::HELD_BY_SUBSCRIPTION,
            preg_match('/billing: price \d+ is held by a checkout/', $line) === 1 => self::HELD_BY_CHECKOUT,
            default => null,
        };
    }

    /** The checkout refusal a database error stands for, or null when it is none of those above. */
    public static function checkout(Throwable $e): ?CheckoutRefused
    {
        $reason = match ([self::sqlState($e), self::constraint($e)]) {
            ['23505', 'billing_checkouts_one_open_per_subscription'], ['23505', 'subscriptions_one_plan_per_site'] => CheckoutRefused::OPEN_EXISTS,
            ['23505', 'billing_checkouts_gateway_ref_unique'] => CheckoutRefused::REFERENCE_TAKEN,
            ['23514', 'billing_checkouts_paid_check'] => CheckoutRefused::UNDERPAID,
            default => null,
        };

        return $reason === null ? null : new CheckoutRefused($reason, $e);
    }

    /** PostgreSQL's first line of the error (SQLSTATE, then the message): never the values or SQL after it. */
    private static function firstLine(Throwable $e): string
    {
        $message = $e->getPrevious()?->getMessage() ?? $e->getMessage();

        return strtok($message, "\n") ?: '';
    }
}
