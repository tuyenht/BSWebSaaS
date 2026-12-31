<?php

declare(strict_types=1);

namespace App\Modules\Shared\Contracts;

use App\Modules\Shared\Ai\AiHold;

/**
 * The book a website's AI use is counted in, pooled per subscription (owner decision 1, issue #1260:
 * every website of one customer shares one quota), as Shared\Ai\AiGateway uses it: hold before the
 * AI call, settle once the result is written, release on failure or cancel. Admin implements it on
 * the database ledger (Admin\Support\Ai\AiQuotaBook); Shared depends on no module, so the website is
 * the current tenant context, never a parameter.
 *
 *  - hold() commits at once, on its own, before the AI call: every worker sees it while the AI works
 *    and the month's own row is not locked by it. A hold expires by itself (AiHold::$seconds): a
 *    worker that dies mid-call never keeps the units past that.
 *  - settle() runs inside the caller's transaction (the savepoint that writes the result), so the
 *    charge and the result commit or roll back together. It is the only money write, recorded once
 *    per attempt.
 *  - release() lets a hold go at once; when it cannot, the hold's expiry does it.
 */
interface AiUsageBook
{
    /** The quota period running now: the first day (Y-m-d) of the month the subscription's quota counts. */
    public function period(): string;

    /**
     * What the current website's subscription has used of $book in $period, and what its live holds
     * hold now.
     *
     * @return array{used: int, held: int}
     */
    public function pool(string $book, string $period): array;

    /**
     * Holds $hold's units when used + held + them fit in its limit: the units left after, or null when
     * they do not fit (nothing held). Throws when the book cannot answer (the caller refuses as busy).
     */
    public function hold(AiHold $hold): ?int;

    /**
     * Why hold() just refused $hold: true when its units do not fit only because some of the bought units
     * run out before the hold would end (hold() counts the ones that outlive it), false when they would not
     * fit with those either. Read-only: holds and charges nothing. Throws as hold() does.
     */
    public function refusedByExpiry(AiHold $hold): bool;

    /**
     * Records one attempt of the part that holds $hold — $status `ok`, `failed` or `skipped` — and
     * charges $units of its book (at most the held units), letting the hold go: the subscription's
     * used units after, or null when the charge was refused because the hold ran out (nothing
     * written). Inside the caller's transaction; a replay of $attemptUlid changes nothing. The tokens
     * of every provider call of the attempt and their cost (micro-USD) are recorded with it, whatever
     * $status is: the provider billed them even when nothing was charged. $inputTokens counts all the
     * input tokens; $cacheReadTokens and $cacheWriteTokens the part of them read from and written to
     * the prompt cache (priced on their own in $costMicroUsd). $channelId: the catalog channel the calls went
     * through, and $keyId: the stored key they used; null when none was, or it is not known for certain.
     */
    public function settle(
        AiHold $hold,
        string $attemptUlid,
        string $status,
        int $units,
        ?string $errorCode = null,
        ?int $latencyMs = null,
        int $inputTokens = 0,
        int $outputTokens = 0,
        int $costMicroUsd = 0,
        int $cacheReadTokens = 0,
        int $cacheWriteTokens = 0,
        ?int $channelId = null,
        ?int $keyId = null,
    ): ?int;

    /** Lets $hold go at once (never throws: a failure is reported and left to the hold's expiry). */
    public function release(AiHold $hold): void;
}
