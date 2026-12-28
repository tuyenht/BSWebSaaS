<?php

declare(strict_types=1);

namespace App\Modules\Shared\Support;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * For code that reports a failure and goes on inside a transaction somebody else opened. A lost connection
 * takes that transaction with it: Laravel counts it as ended, all it changed is undone, and each statement
 * after it would connect again and be saved on its own. Going on is then never right.
 */
final readonly class OpenTransaction
{
    private function __construct(private int $level) {}

    /** The transaction open now, before the work that may fail. */
    public static function now(): self
    {
        return new self(DB::transactionLevel());
    }

    /** Throws $e on when that transaction is no longer open; does nothing outside any transaction. */
    public function goneThrows(Throwable $e): void
    {
        if (DB::transactionLevel() < $this->level) {
            throw $e;
        }
    }
}
