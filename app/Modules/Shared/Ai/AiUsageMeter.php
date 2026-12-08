<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai;

/**
 * The provider calls one running part made and the tokens they used, added up: the first call, a
 * retry and a repair call all count (the provider bills each). The translator adds every call it can
 * read the usage of (an answer in the wrong shape included); a call that threw before it answered
 * reports nothing, so nothing is added for it. AiGateway::settle() records the sum and its cost.
 *
 * One part's object (AiSlot::$usage), never shared between requests.
 */
final class AiUsageMeter
{
    private int $calls = 0;

    private int $input = 0;

    private int $output = 0;

    /** One more provider call answered, with the tokens it used (a negative count is read as 0). */
    public function add(int $inputTokens, int $outputTokens): void
    {
        $this->calls++;
        $this->input += max(0, $inputTokens);
        $this->output += max(0, $outputTokens);
    }

    /** How many provider calls answered. */
    public function calls(): int
    {
        return $this->calls;
    }

    public function inputTokens(): int
    {
        return $this->input;
    }

    public function outputTokens(): int
    {
        return $this->output;
    }
}
