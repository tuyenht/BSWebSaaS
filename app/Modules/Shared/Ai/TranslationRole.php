<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai;

/**
 * What one text sent to a TextTranslator is, beside body text (a text with no role): a field of a
 * post or page, named as it is stored (a product's name is its title, its summary its short description).
 */
enum TranslationRole: string
{
    case Title = 'title';
    case Excerpt = 'excerpt';
    case SeoTitle = 'seo_title';
    case SeoDescription = 'seo_description';
}
