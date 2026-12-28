<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Exceptions\CheckoutRefused;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PDOException;
use Throwable;

/**
 * The one place a database refusal of a billing write becomes a reason a person reads (in four languages,
 * through the exception's text()), instead of a raw error. Only PostgreSQL's first line is read for the
 * constraint's name or a guard's message, never the key values or the SQL after it.
 *
 *  - Opening (checkout()): 23505 on billing_checkouts_one_open_per_subscription: another checkout for the
 *    same subscription was opened at the same moment (open_exists). 23505 on subscriptions_one_plan_per_site:
 *    another plan for the website was written at the same moment; the row that won is read again, so a
 *    website that now pays for a plan hears already_subscribed and one whose plan waits for its checkout
 *    hears open_exists.
 *    The use of a promotion that stopped, or whose list lost the customer, while the order was being written
 *    («promotion … is not running for customer …»): the promotion is read again, so the customer hears what
 *    they would have heard a moment later (PromotionUses::whyNot()).
 *  - Paying (payment()): 23505 on billing_checkouts_gateway_ref_unique: the transfer's reference already
 *    paid another checkout (reference_taken). 23514 on billing_checkouts_paid_check only when the amount
 *    received is less than the amount due (underpaid): that CHECK also fails a paid row without its times
 *    or reference, a fault that stays a raw error so it is reported, never shown as a short payment.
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

    /**
     * What a failed write may be reported as: its kind, and of a broken rule PostgreSQL's first line, which names the
     * rule (and may name a transfer's bank reference). The lines after it quote the refused row, a customer's details with
     * it, so the error itself is not reported.
     */
    public static function kind(Throwable $e): string
    {
        $state = self::sqlState($e);

        return $e::class.' (SQLSTATE '.($state ?? 'none').')'.(str_starts_with((string) $state, '23') ? ': '.self::firstLine($e) : '');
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

    /**
     * The refusal a database error of opening a checkout for website $siteId stands for, or null when it is
     * none of those above. Called after the failed transaction rolled back: the plan subscription that won
     * the website's key is committed by then and read here.
     */
    public static function checkout(Throwable $e, int $siteId): ?CheckoutRefused
    {
        if (self::sqlState($e) === '23514' && preg_match('/billing: promotion (\d+) is not running for customer (\d+)/', self::firstLine($e), $m) === 1) {
            return new CheckoutRefused(PromotionUses::whyNot((int) $m[1], (int) $m[2]) ?? CheckoutRefused::PROMOTION_ENDED, $e);
        }
        $reason = match ([self::sqlState($e), self::constraint($e)]) {
            ['23505', 'billing_checkouts_one_open_per_subscription'] => CheckoutRefused::OPEN_EXISTS,
            ['23505', 'subscriptions_one_plan_per_site'] => in_array(DB::scalar(<<<'SQL'
                select status from subscriptions
                where site_id = ? and kind = 'plan' and status in ('pending', 'active', 'past_due')
                SQL, [$siteId]), ['active', 'past_due'], true) ? CheckoutRefused::ALREADY_SUBSCRIBED : CheckoutRefused::OPEN_EXISTS,
            default => null,
        };

        return $reason === null ? null : new CheckoutRefused($reason, $e);
    }

    /**
     * The refusal a database error of marking a checkout paid stands for ($receivedVnd received against
     * $amountVnd due), or null when it is none of those above.
     */
    public static function payment(Throwable $e, int $receivedVnd, int $amountVnd): ?CheckoutRefused
    {
        $reason = match ([self::sqlState($e), self::constraint($e)]) {
            ['23505', 'billing_checkouts_gateway_ref_unique'] => CheckoutRefused::REFERENCE_TAKEN,
            ['23514', 'billing_checkouts_paid_check'] => $receivedVnd < $amountVnd ? CheckoutRefused::UNDERPAID : null,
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
