<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Promptable;
use Locale;
use Stringable;

/**
 * The laravel/ai agent behind AnthropicTextTranslator: one call translates a JSON list of a page's
 * texts from one language to another and answers `{"translations": [...]}`, one string per text in
 * the same order (structured output). Built per call with its two languages; holds nothing else.
 */
final class TextTranslationAgent implements Agent, HasStructuredOutput
{
    use Promptable;

    public function __construct(private readonly string $from, private readonly string $to) {}

    public function instructions(): Stringable|string
    {
        $from = self::languageName($this->from);
        $to = self::languageName($this->to);

        return <<<PROMPT
            You translate the text of a business website from {$from} ({$this->from}) into {$to} ({$this->to}).

            The user message is a JSON array of strings. Answer with `translations`: an array holding exactly one
            translation per input string, in the same order, nothing added and nothing left out. When a string
            should not change (a number, a code, a name), return it as it is.

            Keep exactly as they are:
            - every HTML tag and attribute, in the same order (translate only the text between tags);
            - placeholders such as :name, {name}, {{ name }}, %s and %d;
            - web addresses, email addresses, phone numbers, numbers, prices and units;
            - brand, company, product and personal names.

            Write natural {$to} for a website visitor, keeping the meaning, tone and length of the source.
            Never add explanations, notes or quotation marks around a translation.
            PROMPT;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'translations' => $schema->array()->items($schema->string())->required(),
        ];
    }

    /** The language's English name (`Vietnamese`), or its code when the system has no name for it. */
    private static function languageName(string $code): string
    {
        $name = class_exists(Locale::class) ? Locale::getDisplayLanguage($code, 'en') : '';

        return $name !== '' && $name !== $code ? $name : $code;
    }
}
