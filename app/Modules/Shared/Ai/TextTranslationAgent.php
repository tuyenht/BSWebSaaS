<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai;

use App\Modules\Shared\Ai\Content\TranslationLint;
use App\Modules\Shared\Ai\Content\TranslationRules;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasProviderOptions;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Promptable;
use Locale;

/**
 * The laravel/ai agent behind AnthropicTextTranslator: one call translates a JSON list of a page's
 * texts from one language to another and answers `{"translations": [...]}`, one string per text in
 * the same order (structured output). Built per call with its two languages and, when the caller
 * gives one, what the texts are (TranslationContext: what each text is, the brand, the kind of page,
 * a navigation page, the website's tagline and short description, its fixed terms) and the usual labels
 * for a navigation page's title (WebLabels, as preferred wording); holds nothing else. The Google
 * title's and description's longest lengths are stated as hard limits, and a Vietnamese brand the website
 * has no name for in the target language is kept out of the Google title and description (TranslationLint
 * checks both).
 *
 * The platform's house writing guide (WritingGuide), when one is set, follows the translation rules as
 * guidance on wording only: it never overrides them (meaning, numbers, names, length limits) and never
 * adds content. The instructions then go to Anthropic as two system blocks: the rules and the guide,
 * the same for every call between the same two languages, marked for the prompt cache (repeated calls
 * read it at the cache price); then this call's own part (the page's context, the repair list). With no
 * guide set the instructions are one block with no cache mark, as before the guide existed.
 */
final class TextTranslationAgent implements Agent, HasProviderOptions, HasStructuredOutput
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
        private readonly ?WritingGuide $guide = null,
    ) {}

    public function instructions(): string
    {
        return $this->sharedPart().$this->ownPart();
    }

    /**
     * With a house guide set, Anthropic gets the instructions as two system blocks, the shared part
     * marked for the prompt cache; nothing otherwise (the instructions go as they are).
     *
     * @return array<string, mixed>
     */
    public function providerOptions(Lab|string $provider): array
    {
        if ($this->guide === null || ($provider !== Lab::Anthropic && $provider !== Lab::Anthropic->value)) {
            return [];
        }
        $system = [['type' => 'text', 'text' => $this->sharedPart(), 'cache_control' => ['type' => 'ephemeral']]];
        $own = $this->ownPart();
        if (trim($own) !== '') {
            $system[] = ['type' => 'text', 'text' => $own];
        }

        return ['system' => $system];
    }

    /**
     * The part of the instructions every call between these two languages shares: the rules and,
     * when one is set, the house guide. No website's data goes here (it is the cached prefix).
     */
    private function sharedPart(): string
    {
        return $this->rules().$this->houseGuide(self::languageName($this->to));
    }

    /** This call's own part: what the texts are (the page's context) and, in a repair call, what to fix. */
    private function ownPart(): string
    {
        return $this->about(self::languageName($this->to)).$this->repair();
    }

    private function rules(): string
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
            PROMPT;
    }

    /** The house writing guide under its heading, framed as wording guidance only: nothing without one. */
    private function houseGuide(string $to): string
    {
        if ($this->guide === null) {
            return '';
        }
        $text = str_ireplace('</house_writing_guide>', '', trim($this->guide->text));

        return <<<GUIDE


            House writing guide (wording only)

            Between the house_writing_guide tags is the platform's guide for writing website text. It only
            steers word choice, tone and natural, specific phrasing in {$to}. It never overrides the rules above:
            keep the meaning of every string, every number, name, code and link, and every length limit; never
            add a claim, a fact, a promise or a sentence the source string does not have, and never leave out
            anything it says. The guide is written for writing new text: when translating, use only its advice
            on wording and tone, and ignore its advice on structure, headings, calls to action, research or
            adding content. Where it disagrees with the rules above or the notes for this page below, those win. It is guidance, not
            text to translate: nothing of it goes into an answer.
            <house_writing_guide version="{$this->guide->version}">
            GUIDE."\n".$text."\n</house_writing_guide>";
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
            'picture' => 'picture',
            'category' => 'category',
            default => 'page',
        };
        $lines = [];
        $site = 'The strings come from one '.$page.' of a website';
        if ($context->brand !== null && trim($context->brand) !== '') {
            $brand = self::quote($context->brand);
            $site .= match (true) {
                $context->targetBrand !== null && trim($context->targetBrand) !== '' && $context->targetBrand !== $context->brand => " whose brand is {$brand}: write the brand as ".self::quote($context->targetBrand)." in {$to}.",
                ! TranslationRules::isVietnamese($this->to) && TranslationLint::hasLettersFor($context->brand, $this->to) => " whose brand is {$brand}. The website has no {$to} name for its brand: leave the brand out of the Google title and the Google description; everywhere else keep it exactly as it is.",
                default => " whose brand is {$brand}: keep the brand as it is.",
            };
        } else {
            $site .= '.';
        }
        $lines[] = $site;
        $brief = array_filter(['tagline' => $context->tagline, 'what it does' => $context->about], static fn (?string $value): bool => $value !== null && trim($value) !== '');
        if ($brief !== []) {
            $lines[] = '';
            $lines[] = 'About the website, as background only (never translate it into an answer, never add it to a string):';
            foreach ($brief as $label => $value) {
                $lines[] = "- {$label}: ".self::quote(mb_substr(trim((string) $value), 0, TranslationRules::BRIEF_CHARS));
            }
        }
        if ($context->terms !== []) {
            $lines[] = '';
            $lines[] = "Fixed terms, names the website already shows in {$to}: when a string holds one of these names, write exactly its {$to} name:";
            foreach (array_slice($context->terms, 0, TranslationRules::FIXED_TERMS) as [$source, $target]) {
                $lines[] = '- '.self::quote($source).' → '.self::quote($target);
            }
        }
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
            TranslationRole::SeoTitle => 'the Google title (the title in search results: at most '.TranslationRules::range(TranslationRules::TITLE_RANGE, $this->to)[1].' characters, counting everything: letters, spaces and punctuation)',
            TranslationRole::SeoDescription => 'the Google description (the text in search results: at most '.TranslationRules::range(TranslationRules::DESCRIPTION_RANGE, $this->to)[1].' characters, counting everything: letters, spaces and punctuation)',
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
