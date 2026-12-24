<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai;

/**
 * The jobs the platform asks an AI model to do (docs/notes/ai-platform.md §2.1): a fixed list in code,
 * each with the capability its model needs and the book its use is counted in. Adding a job means a
 * case, its contract and its tests; choosing the provider and model of a job is configuration (P0:
 * `.env` through config/bs-ai.php; P1: the platform console's tables).
 *
 * Translate, SeoPair and WritePost (switched off by default, no screen yet) are wired in P0
 * (AiGateway::enabled()); the others are named so the routes, the
 * usage events and the console of later phases share one vocabulary.
 */
enum AiTask: string
{
    case Translate = 'translate';
    case SeoPair = 'seo_pair';
    case Label = 'label';
    case Rewrite = 'rewrite';
    case EmailTemplate = 'email_template';
    case WritePost = 'write_post';
    case Research = 'research';
    case ImageGenerate = 'image_generate';

    /** What the model of this job must be able to do: text, text_long, web_search or image_gen. */
    public function capability(): string
    {
        return match ($this) {
            self::Translate, self::SeoPair, self::Label, self::Rewrite, self::EmailTemplate => 'text',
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
}
