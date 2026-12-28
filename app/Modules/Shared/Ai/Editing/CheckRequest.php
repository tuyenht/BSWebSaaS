<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Editing;

/** A text to be judged against the questions it should answer. All of it but the language is data, never an instruction. */
final readonly class CheckRequest
{
    /**
     * @param  list<Passage>  $passages  the whole text, in order
     * @param  list<string>  $questions  what it should answer: the questions of its outline, or its headings
     * @param  string  $material  what the customer says of the business: the services a call to action may name
     */
    public function __construct(public array $passages, public array $questions, public string $language, public string $material = '') {}

    /** What is wrong with it, null when it may be sent. */
    public function fault(EditLimits $limits): ?EditRequestFault
    {
        return $limits->passagesFault($this->language, $this->passages) ?? match (true) {
            $limits->overLines($this->questions) => EditRequestFault::Questions,
            $limits->overCharacters([...array_map(static fn (Passage $passage): string => $passage->text, $this->passages), ...$this->questions, $this->material]) => EditRequestFault::TooLong,
            default => null,
        };
    }

    /** @return array<string, mixed> */
    public function payload(): array
    {
        $questions = [];
        foreach ($this->questions as $i => $question) {
            $questions[] = ['number' => $i + 1, 'question' => $question];
        }

        return [
            'text' => array_map(static fn (Passage $passage): array => ['number' => $passage->number, 'kind' => $passage->kind->value, 'text' => EditText::plain($passage->text)], $this->passages),
            'questions' => $questions,
            ...(trim($this->material) === '' ? [] : ['material' => trim($this->material)]),
        ];
    }
}
