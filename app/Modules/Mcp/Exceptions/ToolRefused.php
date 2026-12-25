<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Exceptions;

use App\Modules\Import\Exceptions\WpReadRefused;
use App\Modules\Mcp\Enums\ToolProblem;
use App\Modules\Mcp\Support\OldText;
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

    /** An old website that could not be read. Of what it said only the name of another host is told, never followed. */
    public static function reading(WpReadRefused $refused): self
    {
        $problem = ToolProblem::from($refused->problem->value);
        if ($problem !== ToolProblem::SourceMoved) {
            return new self($problem);
        }

        return $refused->host === null ? new self(ToolProblem::SourceMovedAway) : new self($problem, ['host' => (string) OldText::clean($refused->host, 253)]);
    }

    public function response(string $language): Response
    {
        $next = strtr($this->problem->next(), array_combine(array_map(static fn (string $word): string => ':'.$word, array_keys($this->words)), array_map(strval(...), array_values($this->words))));

        return Response::error($this->problem->code().': '.__('mcp.tool.'.$this->problem->value, $this->words, $language)."\nnext: ".$next);
    }
}
