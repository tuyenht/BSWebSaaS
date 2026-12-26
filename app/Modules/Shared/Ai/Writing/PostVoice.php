<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Writing;

/**
 * How the website writes, as it goes with one call: the texts of the posts to learn from (the outline's call
 * only), the choices made from them, the notes the website keeps for every post, and the choices once made from the
 * posts it named for all of them, which come last. The posts and the notes are the customer's texts and go in the user message, to follow the manner of and never as a source of facts; the
 * choices are the platform's own words (VoiceManner::guidance) and go in the instructions. Read anew for each call
 * by whoever builds it, which holds it to the limits; it is not stored with the brief. Holds values only.
 */
final readonly class PostVoice
{
    /** The most posts to learn from, and the most words of each. */
    public const int SAMPLES = 3;

    public const int SAMPLE_WORDS = 400;

    /**
     * @param  list<string>  $samples
     * @param  list<VoiceManner>  $manner
     * @param  list<string>  $siteNotes
     * @param  list<VoiceManner>  $siteManner  none of an axis $manner has
     */
    public function __construct(public array $samples = [], public array $manner = [], public array $siteNotes = [], public array $siteManner = []) {}

    /**
     * The website's notes as sent beside the customer's texts, nothing without any.
     *
     * @return array<string, list<string>>
     */
    public function payload(): array
    {
        return $this->siteNotes === [] ? [] : ['website_voice' => $this->siteNotes];
    }
}
