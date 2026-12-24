<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Writing;

/**
 * What a post is: the writing panel's closed list, with what the panel offers and starts from for each
 * kind. The panel's ninth choice, «Chỉ tiêu đề & mô tả SEO», writes no post: it belongs to
 * Shared\Contracts\SeoSuggester and is no case here.
 */
enum PostKind: string
{
    case Guide = 'guide';
    case News = 'news';
    case Product = 'product';
    case Page = 'page';
    case Landing = 'landing';
    case Blog = 'blog';
    case Social = 'social';
    case Deep = 'deep';

    /** How many words a length means for this kind. */
    public function words(PostLength $length): int
    {
        [$short, $medium, $long] = match ($this) {
            self::Guide => [600, 1200, 2000],
            self::News => [300, 500, 800],
            self::Product => [500, 800, 1200],
            self::Page => [500, 900, 1500],
            self::Landing => [400, 600, 900],
            self::Blog => [500, 900, 1500],
            self::Social => [150, 300, 600],
            self::Deep => [1500, 2500, 4000],
        };

        return match ($length) {
            PostLength::Short => $short,
            PostLength::Medium => $medium,
            PostLength::Long => $long,
        };
    }

    /**
     * The parts ticked at the start for this kind.
     *
     * @return list<PostExtra>
     */
    public function defaultExtras(): array
    {
        return match ($this) {
            self::Guide, self::Deep => [PostExtra::Summary, PostExtra::ShortAnswer, PostExtra::Table, PostExtra::Checklist, PostExtra::Questions, PostExtra::KeyPoints, PostExtra::Sources],
            self::News => [PostExtra::Summary, PostExtra::ShortAnswer, PostExtra::Sources],
            self::Product => [PostExtra::ShortAnswer, PostExtra::Table, PostExtra::Checklist, PostExtra::Questions, PostExtra::CallToAction],
            self::Page => [PostExtra::ShortAnswer, PostExtra::Questions, PostExtra::KeyPoints, PostExtra::CallToAction],
            self::Landing => [PostExtra::ShortAnswer, PostExtra::Checklist, PostExtra::Questions, PostExtra::CallToAction],
            self::Blog => [PostExtra::Summary, PostExtra::ShortAnswer, PostExtra::KeyPoints],
            self::Social => [PostExtra::ShortAnswer],
        };
    }

    /**
     * The further parts a customer may tick for this kind; any other is not offered.
     *
     * @return list<PostExtra>
     */
    public function optionalExtras(): array
    {
        return match ($this) {
            self::Guide, self::Deep => [PostExtra::CallToAction],
            self::News => [PostExtra::KeyPoints],
            self::Product => [PostExtra::Summary, PostExtra::KeyPoints],
            self::Page => [PostExtra::Summary, PostExtra::Table],
            self::Landing => [PostExtra::Summary],
            self::Blog => [PostExtra::Checklist, PostExtra::Questions, PostExtra::Sources, PostExtra::CallToAction],
            self::Social => [PostExtra::KeyPoints, PostExtra::CallToAction],
        };
    }

    /** Whether the panel offers this part for this kind. */
    public function offers(PostExtra $extra): bool
    {
        return in_array($extra, $this->defaultExtras(), true) || in_array($extra, $this->optionalExtras(), true);
    }

    public function defaultAudience(): PostAudience
    {
        return match ($this) {
            self::Page => PostAudience::Business,
            self::Deep => PostAudience::Expert,
            default => PostAudience::Retail,
        };
    }

    public function defaultTone(): PostTone
    {
        return match ($this) {
            self::Guide, self::Page => PostTone::Professional,
            self::News, self::Deep => PostTone::Plain,
            self::Product, self::Landing => PostTone::Selling,
            self::Blog, self::Social => PostTone::Warm,
        };
    }

    public function defaultLength(): PostLength
    {
        return $this === self::Social ? PostLength::Short : PostLength::Medium;
    }

    /**
     * The style rules ticked at the start for this kind.
     *
     * @return list<StyleRule>
     */
    public function defaultRules(): array
    {
        return match ($this) {
            self::Guide, self::News, self::Deep => [StyleRule::NoCliche, StyleRule::NoHype, StyleRule::SourcedFigures, StyleRule::VariedSentences, StyleRule::ShortParagraphs],
            self::Product, self::Page => StyleRule::cases(),
            self::Landing, self::Blog => [StyleRule::NoCliche, StyleRule::NoHype, StyleRule::VariedSentences, StyleRule::ShortParagraphs, StyleRule::WeAndYou],
            self::Social => [StyleRule::NoCliche, StyleRule::NoHype, StyleRule::VariedSentences, StyleRule::WeAndYou],
        };
    }

    /** The kind as the instructions name it. */
    public function guidance(): string
    {
        return match ($this) {
            self::Guide => 'a guide: explains step by step, for someone who searches "how to"',
            self::News => 'a news item: short, only what the material says happened, when and to whom',
            self::Product => 'a product description: what it does for the buyer, its specifications, when to choose it and when not to',
            self::Page => 'an introduction or service page: steady voice, ends with an invitation to get in touch',
            self::Landing => 'a landing page: selling blocks in short sentences, leading to one action',
            self::Blog => 'a blog post sharing experience: a real voice, opens with something concrete rather than a definition; tell no event the material does not',
            self::Social => 'a social media post: short, a first line that holds the reader, one invitation',
            self::Deep => 'an in-depth article: long, precise, every claim tied to the material given',
        };
    }
}
