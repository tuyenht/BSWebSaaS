<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai;

/**
 * The jobs the platform asks an AI model to do (docs/notes/ai-platform.md §2.1): a fixed list in code,
 * each with the capability its model needs and the book its use is counted in. Adding a job means a
 * case, its contract and its tests; choosing the provider and model of a job is configuration (P0:
 * `.env` through config/bs-ai.php; P1: the platform console's tables).
 *
 * Translate, SeoPair, WritePost, Rewrite, Check and LearnVoice (the last four switched off by default) are wired in
 * P0 (AiGateway::enabled()); the others are named so the routes, the usage events and the console of later phases
 * share one vocabulary.
 *
 * Check, the one question a text's quality check asks a model, and LearnVoice, the reading of a website's posts for
 * their manner of writing, have settings, slots and a pause of their own, but no name in the ledgers: their calls are
 * recorded as Rewrite's and WritePost's (recordedAs()).
 */
enum AiTask: string
{
    case Translate = 'translate';
    case SeoPair = 'seo_pair';
    case Label = 'label';
    case Rewrite = 'rewrite';
    case Check = 'check';
    case LearnVoice = 'learn_voice';
    case EmailTemplate = 'email_template';
    case WritePost = 'write_post';
    case Research = 'research';
    case ImageGenerate = 'image_generate';

    /** What the model of this job must be able to do: text, text_long, web_search or image_gen. */
    public function capability(): string
    {
        return match ($this) {
            self::Translate, self::SeoPair, self::Label, self::Rewrite, self::Check, self::LearnVoice, self::EmailTemplate => 'text',
            self::WritePost => 'text_long',
            self::Research => 'web_search',
            self::ImageGenerate => 'image_gen',
        };
    }

    /** The book a website's use of this job is counted in: AI words, or image runs. */
    public function book(): string
    {
        return $this === self::ImageGenerate ? 'images' : 'words';
    }

    /** The job's name in the usage ledgers, one their CHECKs know. */
    public function recordedAs(): string
    {
        return match ($this) {
            self::Check => self::Rewrite->value,
            self::LearnVoice => self::WritePost->value,
            default => $this->value,
        };
    }

    /**
     * Whether a part of this job runs inside a web request, whose worker waits for it (AiGateway::acquire() then
     * takes one of the WaitingPlaces): translations and the search title suggestion do; writing, editing and
     * checking a text and learning a manner run on the queue. A job nothing runs yet counts as one that waits.
     */
    public function waitsInRequest(): bool
    {
        return ! in_array($this, [self::WritePost, self::Rewrite, self::Check, self::LearnVoice], true);
    }

    /** Whether a part of this job may cost the customer nothing: a post's titles, the question of a check, a website's manner. */
    public function mayBeFree(): bool
    {
        return in_array($this, [self::WritePost, self::Check, self::LearnVoice], true);
    }
}
