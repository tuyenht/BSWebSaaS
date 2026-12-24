<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use App\Modules\Admin\Support\Builder\PageTemplateLibrary;
use App\Modules\Media\Models\Media;
use RuntimeException;

/**
 * The page template library (database/page-templates) as a website gets it when a template is applied:
 * `:brand` becomes the configured brand name and every `{"media": "<slot>"}` the id of a library row for
 * the slot's file, as the builder's template step stores an image prop. Each template is published at
 * its own path so the storefront renders it through the normal page route. Media rows are written
 * inside the site's tenant context; their keys sit under `s/library/` so tests can map them back to the
 * template's own files.
 */
final class PageTemplates
{
    /**
     * Every template the library lists: key, label and the Vietnamese body (brand name already in).
     *
     * @return list<array{key: string, label: string, body: list<array{type: string, props: array<string, mixed>}>}>
     */
    public static function all(): array
    {
        $library = app(PageTemplateLibrary::class);

        return array_map(static function (array $card) use ($library): array {
            $template = $library->template($card['key']) ?? throw new RuntimeException("no template {$card['key']}");

            return ['key' => $card['key'], 'label' => $card['label'], 'body' => $template['blocks']];
        }, $library->templates());
    }

    /** The storefront path a template is published at in tests: `/mau-<slug>`. */
    public static function path(string $key): string
    {
        return '/mau-'.str_replace('template:', '', $key);
    }

    /**
     * One library row per media slot (inside the tenant context), slot => row.
     *
     * @return array<string, Media>
     */
    public static function media(): array
    {
        $rows = [];
        foreach (app(PageTemplateLibrary::class)->slots() as $slot => $file) {
            $size = getimagesize($file['path']);
            $rows[$slot] = Media::query()->create([
                'collection' => 'library', 'slug' => $slot, 'hash' => (string) hash_file('sha256', $file['path']),
                'storage_key' => 's/library/'.$slot.'.'.pathinfo($file['name'], PATHINFO_EXTENSION),
                'mime' => $size !== false ? $size['mime'] : 'image/jpeg', 'size' => (int) filesize($file['path']),
                'width' => $size !== false ? $size[0] : 1600, 'height' => $size !== false ? $size[1] : 900,
                'alt' => $file['alt'] !== '' ? ['vi' => $file['alt']] : [],
            ]);
        }

        return $rows;
    }

    /**
     * A template body as applied: every media slot replaced by its row id.
     *
     * @param  list<array<string, mixed>>  $body
     * @param  array<string, Media>  $media
     * @return list<array<string, mixed>>
     */
    public static function applied(array $body, array $media): array
    {
        $resolve = static function (mixed $value) use (&$resolve, $media): mixed {
            if (! is_array($value)) {
                return $value;
            }
            if (count($value) === 1 && is_string($value['media'] ?? null)) {
                return ($media[$value['media']] ?? throw new RuntimeException("no picture for the slot {$value['media']}"))->id;
            }

            return array_map($resolve, $value);
        };

        /** @var list<array<string, mixed>> */
        return $resolve($body);
    }
}
