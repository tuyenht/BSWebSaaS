<?php

declare(strict_types=1);

namespace App\Modules\Import\Support;

/**
 * Numbers that stand for texts, to look them up in an array: the same text gives the same number, another
 * text another one. PHP finds the place of a text in an array by a sum anybody can compute, and a list of
 * words chosen to share one sum makes each lookup go through all of them. These numbers start from one drawn
 * at random for each object, so nobody can choose such words, and only numbers of one object may be compared.
 */
final readonly class TextKeys
{
    private int $seed;

    public function __construct()
    {
        $this->seed = random_int(0, PHP_INT_MAX);
    }

    public function of(string $text): int
    {
        return (int) hexdec(substr(hash('xxh3', $text, options: ['seed' => $this->seed]), 1));
    }
}
