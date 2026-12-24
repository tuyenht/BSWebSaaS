<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Database;

use Illuminate\Contracts\Database\LostConnectionDetector;
use Illuminate\Database\LostConnectionException;
use Illuminate\Database\QueryException;
use PDOException;
use Throwable;

/**
 * Tells whether a failure means the database connection itself is gone or could not be made. Only the
 * database's own exceptions are asked, so a missing file or a mail host that refuses never reads as one;
 * and Laravel's word list is asked only about the driver's message, never a failed query's, which holds
 * the values sent. PostgreSQL also answers 08P01 to a statement sent with the wrong number of values, the
 * connection being fine: a caller that would stop everything asks the connection first (Tenancy::eachSite).
 */
final class LostConnection
{
    /** SQLSTATE class 08 (connection) and the server ending the session. */
    private const string STATES = '/\ASQLSTATE\[(?:08...|57P0[1-3])\]/';

    public static function is(Throwable $e): bool
    {
        for ($at = $e; $at !== null; $at = $at->getPrevious()) {
            if ($at instanceof LostConnectionException) {
                return true;
            }
            if (! $at instanceof PDOException) {
                continue;
            }
            if (preg_match(self::STATES, $at->getMessage()) === 1) {
                return true;
            }
            // HY000: the driver's own word, the server gave no state
            if (! $at instanceof QueryException && str_starts_with($at->getMessage(), 'SQLSTATE[HY000]')
                && app(LostConnectionDetector::class)->causedByLostConnection($at)) {
                return true;
            }
        }

        return false;
    }
}
