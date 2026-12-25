<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Enums;

/** Why a tool refused a whole call: the word the application reads, and what it should do about it. */
enum ToolProblem: string
{
    case Busy = 'busy';
    case FieldsInvalid = 'fields_invalid';
    case WebsiteClosed = 'website_closed';
    case Fault = 'fault';

    /** For the model, in English. Each may hold the same :words as the sentence for the person (mcp.tool.*). */
    public function next(): string
    {
        return match ($this) {
            self::Busy => 'wait :seconds seconds, then send the same call again.',
            self::FieldsInvalid => 'correct these fields, or leave out those without a value, and call again. Leave cursor out to start from the first page.',
            self::WebsiteClosed => 'stop and tell the person.',
            self::Fault => 'send the same call again later; after three times, stop and tell the person.',
        };
    }
}
