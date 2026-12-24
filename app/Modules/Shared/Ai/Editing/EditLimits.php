<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Editing;

use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Support\Cast;

/** The most one request may hold (config `bs-ai.<job>.limits`). Over a limit is refused, never shortened. */
final readonly class EditLimits
{
    /** The most characters of a keyword, a question or the title of a source. */
    public const int LINE = 300;

    public function __construct(
        /** the words one call may write */
        public int $words = 800,
        public int $passages = 200,
        /** questions, and sources */
        public int $lines = 20,
        /** everything sent, tags included */
        public int $characters = 24000,
    ) {}

    public static function configured(AiTask $task): self
    {
        $limits = Cast::arr(config("bs-ai.{$task->value}.limits"));
        $of = static fn (string $key, int $default): int => max(1, Cast::int($limits[$key] ?? null, $default));

        return new self($of('words', 800), $of('passages', 200), $of('lines', 20), $of('characters', 24000));
    }

    /**
     * What is wrong with what every request holds: the language and the passages.
     *
     * @param  list<Passage>  $passages
     */
    public function passagesFault(string $language, array $passages): ?EditRequestFault
    {
        $numbers = array_map(static fn (Passage $passage): int => $passage->number, $passages);

        return match (true) {
            // the code goes into the instructions, so nothing but a language code may stand there
            preg_match('/\A[a-z]{2,3}(?:-[A-Za-z]{2,4})?\z/', $language) !== 1 => EditRequestFault::Language,
            $passages === [],
            count($passages) > $this->passages,
            count(array_unique($numbers)) !== count($numbers),
            array_filter($numbers, static fn (int $number): bool => $number < 1) !== [],
            array_filter($passages, static fn (Passage $passage): bool => EditText::words($passage->text) > 0) === [] => EditRequestFault::Passages,
            default => null,
        };
    }

    /**
     * Whether a list of short texts holds too many of them or one too long.
     *
     * @param  list<string>  $lines
     */
    public function overLines(array $lines): bool
    {
        return count($lines) > $this->lines || array_filter($lines, static fn (string $line): bool => mb_strlen($line) > self::LINE) !== [];
    }

    /** @param  list<string>  $texts */
    public function overCharacters(array $texts): bool
    {
        return mb_strlen(implode('', $texts)) > $this->characters;
    }
}
