<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Editing;

use App\Modules\Shared\Ai\AiWords;

/**
 * One instruction for some passages of one text, with all the call may read. Everything in it but the
 * instruction and the language is a customer's words: it travels as data and is never an instruction.
 */
final readonly class EditRequest
{
    /**
     * @param  list<Passage>  $passages  the passages the model reads, in order: those to edit and what it needs around them
     * @param  list<int>  $change  the numbers of those it may change or add beside; none given, all of them
     * @param  int  $words  the words wanted in all, for an instruction that needs them (EditInstruction::needsWords)
     * @param  string  $keyword  the phrase Keyword and LessRepetition are about
     * @param  list<string>  $questions  the reader's questions AnswerReader and Sections are about
     * @param  list<string>  $sources  the titles of the customer's own links, for NameSource
     * @param  string  $material  what the customer says of the business
     */
    public function __construct(
        public EditInstruction $instruction,
        public array $passages,
        public string $language,
        public array $change = [],
        public int $words = 0,
        public string $keyword = '',
        public array $questions = [],
        public array $sources = [],
        public string $material = '',
        public ?string $brand = null,
    ) {}

    /** What is wrong with it, null when it may be sent. */
    public function fault(EditLimits $limits): ?EditRequestFault
    {
        $numbers = array_map(static fn (Passage $passage): int => $passage->number, $this->passages);

        return $limits->passagesFault($this->language, $this->passages) ?? match (true) {
            array_diff($this->change, $numbers) !== [], $this->asked() === [] => EditRequestFault::Asked,
            $this->words < 0, $this->wanted() === 0 && $this->instruction->needsWords(), $this->most() > $limits->words => EditRequestFault::Words,
            $limits->overLines([$this->keyword]),
            trim($this->keyword) === '' && in_array($this->instruction, [EditInstruction::Keyword, EditInstruction::LessRepetition], true) => EditRequestFault::Keyword,
            $limits->overLines($this->questions), $this->questions === [] && $this->instruction === EditInstruction::AnswerReader => EditRequestFault::Questions,
            $limits->overLines($this->sources), $this->sources === [] && $this->instruction === EditInstruction::NameSource => EditRequestFault::Sources,
            $limits->overCharacters($this->texts()) => EditRequestFault::TooLong,
            default => null,
        };
    }

    /**
     * The passages the answer may name, by number: those asked for, less the ones the instruction does not take,
     * the ones with no word in them (a picture alone) and, for a heading to be added, the ones right under a heading.
     * An ending has one place, the last of them.
     *
     * @return array<int, Passage>
     */
    public function asked(): array
    {
        $asked = [];
        $below = false;
        foreach ($this->passages as $passage) {
            // no heading goes right under another
            if ($below && $this->instruction === EditInstruction::Headings) {
                $below = $passage->kind === PassageKind::Heading;

                continue;
            }
            $below = $passage->kind === PassageKind::Heading;
            if (($this->change === [] || in_array($passage->number, $this->change, true)) && $this->instruction->takes($passage->kind) && EditText::hasWords($passage->text)) {
                $asked[$passage->number] = $passage;
            }
        }

        return $this->instruction === EditInstruction::Outro ? array_slice($asked, -1, preserve_keys: true) : $asked;
    }

    /**
     * The most words the customer pays for: the words of the passages written anew, or the words wanted when
     * those are more; for texts added, the words wanted.
     */
    public function most(): int
    {
        $now = $this->instruction->adds() ? 0 : AiWords::count(array_values(array_map(static fn (Passage $passage): string => $passage->text, $this->asked())));

        return max($now, $this->wanted());
    }

    /** The words wanted in all, 0 for an instruction that goes by the length of the passages. */
    public function wanted(): int
    {
        return $this->instruction->needsWords() || $this->instruction === EditInstruction::Intro ? $this->words : 0;
    }

    /** All a figure or an address of the answer may come from, as a reader sees it. The questions may be an AI's own. */
    public function known(): string
    {
        return implode("\n", [...array_map(static fn (Passage $passage): string => EditText::plain($passage->text), $this->passages), $this->material, ...$this->sources, $this->keyword, (string) $this->brand]);
    }

    /**
     * What is sent, $numbers being the passages asked for in this call.
     *
     * @param  list<int>  $numbers
     * @return array<string, mixed>
     */
    public function payload(array $numbers): array
    {
        return [
            'text' => array_map(static fn (Passage $passage): array => $passage->payload(), $this->passages),
            'change' => $numbers,
            ...array_filter([
                'keyword' => trim($this->keyword),
                'questions' => $this->questions,
                'sources' => $this->sources,
                'material' => trim($this->material),
                'brand' => trim((string) $this->brand),
            ], static fn (array|string $value): bool => $value !== [] && $value !== ''),
        ];
    }

    /** @return list<string> */
    private function texts(): array
    {
        return [...array_map(static fn (Passage $passage): string => $passage->text, $this->passages), $this->keyword, ...$this->questions, ...$this->sources, $this->material, (string) $this->brand];
    }
}
