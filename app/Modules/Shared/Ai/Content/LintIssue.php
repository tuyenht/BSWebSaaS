<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Content;

/**
 * One finding of TranslationLint about the text at $index of a list: a stable $code, its $severity and
 * a short English $detail that quotes at most 40 characters of the offending token and nothing else of
 * the content (it may be logged).
 */
final readonly class LintIssue
{
    public function __construct(
        public int $index,
        public string $code,
        public LintSeverity $severity,
        public string $detail,
    ) {}

    public function isBlock(): bool
    {
        return $this->severity === LintSeverity::Block;
    }
}
