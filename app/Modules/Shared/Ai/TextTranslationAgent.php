<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai;

use App\Modules\Shared\Ai\Content\TranslationRules;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Promptable;
use Locale;

/**
 * The laravel/ai agent behind AnthropicTextTranslator: one call translates a JSON list of a page's
 * texts from one language to another and answers `{"translations": [...]}`, one string per text in
 * the same order (structured output). Built per call with its two languages and, when the caller
 * gives one, what the texts are (TranslationContext: what each text is, the brand, the kind of page,
 * a navigation page) and the usual labels for a navigation page's title (WebLabels, as preferred
 * wording); holds nothing else.
 */
final class TextTranslationAgent implements Agent, HasStructuredOutput
{
    use Promptable;

    /**
     * @param  array<string, string>  $labels  a navigation page's title → the usual label in the target language
     * @param  array<int, list<string>>  $fixes  a repair call: position in the list (from 0) → what the automatic check found wrong in an earlier answer
     */
    public function __construct(
        private readonly string $from,
        private readonly string $to,
        private readonly ?TranslationContext $context = null,
        private readonly array $labels = [],
        private readonly array $fixes = [],
    ) {}

    public function instructions(): string
    {
        $from = self::languageName($this->from);
        $to = self::languageName($this->to);
        $keep = TranslationRules::keepLines();
        $style = str_replace('{to}', $to, implode("\n", TranslationRules::STYLE));

        return <<<PROMPT
            You translate the text of a business website from {$from} ({$this->from}) into {$to} ({$this->to}).

            The user message is a JSON array of strings. Answer with `translations`: an array holding exactly one
            translation per input string, in the same order, nothing added and nothing left out. When a string
            should not change (a number, a code, a name), return it as it is.

            Keep exactly as they are:
            {$keep}

            {$style}
            PROMPT.$this->about($to).$this->repair();
    }

    /** The repair call's list of what to fix, by place in the list (the first string is 1): nothing in a first call. */
    private function repair(): string
    {
        if ($this->fixes === []) {
            return '';
        }
        $lines = ['', '', 'An earlier translation of these strings failed an automatic check. Translate them again and fix exactly what is listed:'];
        $fixes = $this->fixes;
        ksort($fixes);
        foreach ($fixes as $position => $problems) {
            $lines[] = '- '.($position + 1).': '.implode(' ', $problems);
        }

        return implode("\n", $lines);
    }

    /** What the texts are, from the caller's context: nothing without one. */
    private function about(string $to): string
    {
        $context = $this->context;
        if ($context === null) {
            return '';
        }
        $page = match ($context->kind) {
            'post' => 'post',
            'product' => 'product',
            default => 'page',
        };
        $lines = [];
        $site = 'The strings come from one '.$page.' of a website';
        if ($context->brand !== null && trim($context->brand) !== '') {
            $brand = self::quote($context->brand);
            $site .= $context->targetBrand !== null && trim($context->targetBrand) !== '' && $context->targetBrand !== $context->brand
                ? " whose brand is {$brand}: write the brand as ".self::quote($context->targetBrand)." in {$to}."
                : " whose brand is {$brand}: keep the brand as it is.";
        } else {
            $site .= '.';
        }
        $lines[] = $site;
        if ($context->roles !== []) {
            $lines[] = '';
            $lines[] = 'What the strings are, by their place in the list (the first string is 1); every string not listed is body text:';
            $roles = $context->roles;
            ksort($roles);
            // consecutive positions with the same roles share one line («5–15: …»)
            $runs = [];
            foreach ($roles as $position => $list) {
                $text = implode(', and ', array_map(fn (TranslationRole $role): string => $this->role($role, $page), $list));
                $last = array_key_last($runs);
                if ($last !== null && $runs[$last]['to'] === $position - 1 && $runs[$last]['text'] === $text) {
                    $runs[$last]['to'] = $position;

                    continue;
                }
                $runs[] = ['from' => $position, 'to' => $position, 'text' => $text];
            }
            foreach ($runs as $run) {
                $lines[] = '- '.($run['from'] + 1).($run['to'] > $run['from'] ? '–'.($run['to'] + 1) : '').': '.$run['text'].';';
            }
        }
        if ($context->navigation && $page === 'page' && $context->titles() !== []) {
            $lines[] = '';
            $lines[] = "This page is one of the website's navigation pages (in its menu or at the top of the site): translate its";
            $lines[] = "title as the label {$to} websites usually give that kind of page (about us, contact, careers, privacy policy…),";
            $lines[] = 'not word for word ("About Us", not "Introduction"). A Google title that repeats the page title uses the same label.';
            if ($this->labels !== []) {
                $lines[] = '';
                $lines[] = "Preferred {$to} labels for these titles (use them unless the page is clearly about something else):";
                foreach ($this->labels as $title => $label) {
                    $lines[] = '- '.self::quote($title).' → '.self::quote($label);
                }
            }
        }

        return "\n\n".implode("\n", $lines);
    }

    private function role(TranslationRole $role, string $page): string
    {
        return match ($role) {
            TranslationRole::Title => "the {$page} title",
            TranslationRole::Excerpt => "the {$page}'s short description (shown under its title and in lists)",
            TranslationRole::SeoTitle => 'the Google title (the title in search results: about 60 characters at most)',
            TranslationRole::SeoDescription => 'the Google description (the text in search results: about 160 characters at most)',
        };
    }

    /** A value inside the prompt, in double quotes (JSON string, letters kept as they are). */
    private static function quote(string $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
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
        $name = Locale::getDisplayLanguage($code, 'en');

        return is_string($name) && $name !== $code ? $name : $code;
    }
}
