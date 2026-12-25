<?php

declare(strict_types=1);

namespace App\Modules\Import\Exceptions;

use Illuminate\Database\QueryException;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * A database or programming fault met while importing, as it may be logged: what failed and where, never
 * the failure's own message. A failed query's message carries its values, and here those are the pages of
 * a customer's old website, so the original is not kept as the previous exception either.
 */
final class ImportFault extends RuntimeException
{
    /** SQLSTATE class 08 (connection) and the server shutting the session down. */
    private const string LOST = '/\A(?:08...|57P0[1-3])\z/';

    /** @param  array<string, int|string|null>  $about  the run and the item's place, for the log */
    public function __construct(Throwable $cause, private readonly array $about)
    {
        parent::__construct(sprintf('Import failed: %s%s at %s', $cause::class, self::state($cause), self::place($cause)));
    }

    /** @return array<string, int|string|null> read by Laravel's exception handler */
    public function context(): array
    {
        return $this->about;
    }

    /**
     * Whether the database connection itself dropped. The message of a query the server answered with an
     * error of its own (any SQLSTATE but the driver's general HY000) is left out, and so is a failed
     * query's: they hold the page's text, which could name the very words looked for.
     *
     * @param  callable(Throwable): bool  $detector
     */
    public static function lostConnection(Throwable $cause, callable $detector): bool
    {
        for ($at = $cause; $at !== null; $at = $at->getPrevious()) {
            $answered = $at instanceof PDOException && preg_match('/\A[0-9A-Z]{5}\z/', (string) $at->getCode()) === 1 && $at->getCode() !== 'HY000';
            if ($answered && preg_match(self::LOST, (string) $at->getCode()) === 1) {
                return true;
            }
            if (! $answered && ! $at instanceof QueryException && $detector($at)) {
                return true;
            }
        }

        return false;
    }

    private static function state(Throwable $cause): string
    {
        for ($at = $cause; $at !== null; $at = $at->getPrevious()) {
            if ($at instanceof PDOException && preg_match('/\A[0-9A-Z]{5}\z/', (string) $at->getCode()) === 1) {
                return ' ['.$at->getCode().']';
            }
        }

        return '';
    }

    /**
     * The first place in our own code the failure passed through, the connection class every statement
     * passes left out, else where it was thrown.
     */
    private static function place(Throwable $cause): string
    {
        foreach ([['file' => $cause->getFile(), 'line' => $cause->getLine()], ...$cause->getTrace()] as $frame) {
            $file = $frame['file'] ?? '';
            $at = strpos($file, '/app/Modules/');
            if ($at !== false && ! str_contains($file, '/Tenancy/Database/')) {
                return substr($file, $at + 1).':'.($frame['line'] ?? 0);
            }
        }

        return basename($cause->getFile()).':'.$cause->getLine();
    }
}
