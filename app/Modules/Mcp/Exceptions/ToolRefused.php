<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Exceptions;

use App\Modules\Mcp\Enums\ToolProblem;
use Laravel\Mcp\Response;
use RuntimeException;

/** A whole call of a tool refused, as `code: sentence for the person` and a line `next:` for the model. */
final class ToolRefused extends RuntimeException
{
    /** @param  array<string, int|string>  $words  what the sentence and the next step name */
    public function __construct(public readonly ToolProblem $problem, private readonly array $words = [])
    {
        parent::__construct($problem->value);
    }

    /** @param  list<string>  $fields */
    public static function fields(array $fields): self
    {
        return new self(ToolProblem::FieldsInvalid, ['fields' => implode(', ', $fields)]);
    }

    public function response(string $language): Response
    {
        $next = strtr($this->problem->next(), array_combine(array_map(static fn (string $word): string => ':'.$word, array_keys($this->words)), array_map(strval(...), array_values($this->words))));

        return Response::error($this->problem->value.': '.__('mcp.tool.'.$this->problem->value, $this->words, $language)."\nnext: ".$next);
    }
}
