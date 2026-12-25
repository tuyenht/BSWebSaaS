<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Shared\Ai\Editing\EditInstruction;
use App\Modules\Shared\Support\Cast;

/**
 * One job of a run: an instruction and what it needs, made by the server. Its name outside is key(); a run holds
 * each instruction once.
 */
final readonly class AiTextJob
{
    /**
     * @param  int  $words  the words wanted, for an instruction that needs them (EditInstruction::needsWords)
     * @param  list<string>  $places  the passages it is for (Checks\Passage::$place); none: those AiTextPlan picks
     * @param  list<string>  $questions
     * @param  list<string>  $sources  the titles of the customer's own links
     * @param  string  $material  what the customer says of the business
     */
    public function __construct(
        public EditInstruction $instruction,
        public int $words = 0,
        public array $places = [],
        public string $keyword = '',
        public array $questions = [],
        public array $sources = [],
        public string $material = '',
        public ?string $brand = null,
    ) {}

    public function key(): string
    {
        return $this->instruction->value;
    }

    /** @return array<string, mixed> */
    public function toStorage(): array
    {
        return [
            'instruction' => $this->instruction->value, 'words' => $this->words, 'places' => $this->places, 'keyword' => $this->keyword,
            'questions' => $this->questions, 'sources' => $this->sources, 'material' => $this->material, 'brand' => $this->brand,
        ];
    }

    /** @param  array<array-key, mixed>  $stored */
    public static function fromStorage(array $stored): ?self
    {
        $instruction = EditInstruction::tryFrom(Cast::string($stored['instruction'] ?? null));
        $lines = static fn (string $key): array => array_values(array_map(static fn (mixed $line): string => Cast::string($line), Cast::arr($stored[$key] ?? null)));

        return $instruction === null ? null : new self(
            $instruction, Cast::int($stored['words'] ?? null), $lines('places'), Cast::string($stored['keyword'] ?? null),
            $lines('questions'), $lines('sources'), Cast::string($stored['material'] ?? null), isset($stored['brand']) ? Cast::string($stored['brand']) : null,
        );
    }
}
