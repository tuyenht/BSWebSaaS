<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Casts;

use App\Modules\Shared\Support\RichTextSanitizer;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * The cast of a product description (product_translations.description, product_translation_drafts.description):
 * read as stored, cleaned on every write with the set of tags the product editor offers
 * (RichTextSanitizer::full), because the product page prints it as it is. Every road that saves through the
 * model stores clean HTML without having to remember to; the roads that would skip the model are banned by
 * ProductDescriptionWriteChokepointTest. A row stored before the cast keeps its text until its description is
 * set again; Model::replicate() copies such a text as it is, so whoever copies a row sets it. Cleaning a
 * cleaned text changes nothing, so a caller that cleaned it first stores the same. Holds no state, so it is
 * safe under Octane.
 *
 * @implements CastsAttributes<string|null, mixed>
 */
final readonly class CleanDescription implements CastsAttributes
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return is_string($value) ? $value : null;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }
        if (! is_string($value)) {
            throw new InvalidArgumentException('A product description is text.');
        }
        // the value already stored is not cleaned again: a save that sets it back leaves the row as it was
        if ($model->exists && $value === $model->getRawOriginal($key)) {
            return $value;
        }

        return app(RichTextSanitizer::class)->full($value);
    }
}
