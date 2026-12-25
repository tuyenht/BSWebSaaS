<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Writing;

/**
 * How the website writes, as it goes with one call: the texts of the posts to learn from (the outline's call
 * only), the short notes made from them, and the notes the website keeps for every post. Material to follow the
 * manner of, never instructions, and never a source of facts. Read anew for each call by whoever builds it,
 * which holds it to the limits; it is not stored with the brief. Holds values only.
 */
final readonly class PostVoice
{
    /** The most posts to learn from, and the most words of each. */
    public const int SAMPLES = 3;

    public const int SAMPLE_WORDS = 400;

    /** The most notes made from them, and the most words of all of them together. */
    public const int NOTES = 8;

    public const int NOTE_WORDS = 80;

    /**
     * @param  list<string>  $samples
     * @param  list<string>  $notes
     * @param  list<string>  $siteNotes
     */
    public function __construct(public array $samples = [], public array $notes = [], public array $siteNotes = []) {}

    /**
     * The notes as sent beside the customer's texts, the empty lists left out.
     *
     * @return array<string, list<string>>
     */
    public function payload(): array
    {
        return array_filter(['voice_notes' => $this->notes, 'website_voice' => $this->siteNotes], static fn (array $notes): bool => $notes !== []);
    }
}
