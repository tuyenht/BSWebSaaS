<?php

declare(strict_types=1);

namespace Tests\Fixtures;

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
     * Every template: key, label and the Vietnamese body.
     *
     * @return list<array{key: string, label: string, body: list<array<string, mixed>>}>
     */
    public static function all(): array
    {
        /** @var array{items: list<array{key: string, label: string, body: array{vi: list<array<string, mixed>>}}>} $file */
        $file = self::json('templates.json');

        return array_map(static fn (array $item): array => ['key' => $item['key'], 'label' => $item['label'], 'body' => $item['body']['vi']], $file['items']);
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
        /** @var array{slots: list<array{slot: string, file: string, alt: array{vi: string}}>} $file */
        $file = self::json('media.json');
        $rows = [];
        foreach ($file['slots'] as $slot) {
            $path = database_path('page-templates/'.$slot['file']);
            $size = getimagesize($path);
            $ext = pathinfo($slot['file'], PATHINFO_EXTENSION);
            $rows[$slot['slot']] = Media::query()->create([
                'collection' => 'library', 'slug' => $slot['slot'], 'hash' => (string) hash_file('sha256', $path),
                'storage_key' => 's/library/'.$slot['slot'].'.'.$ext,
                'mime' => $size !== false ? $size['mime'] : 'image/jpeg', 'size' => (int) filesize($path),
                'width' => $size !== false ? $size[0] : 1600, 'height' => $size !== false ? $size[1] : 900,
                'alt' => $slot['alt']['vi'] !== '' ? ['vi' => $slot['alt']['vi']] : [],
            ]);
        }

        return $rows;
    }

    /**
     * A template body as applied: brand name in, every media slot replaced by its row id.
     *
     * @param  list<array<string, mixed>>  $body
     * @param  array<string, Media>  $media
     * @return list<array<string, mixed>>
     */
    public static function applied(array $body, array $media): array
    {
        $brand = (string) config('admin.brand.name');
        $resolve = static function (mixed $value) use (&$resolve, $media, $brand): mixed {
            if (is_string($value)) {
                return str_replace(':brand', $brand, $value);
            }
            if (! is_array($value)) {
                return $value;
            }
            if (count($value) === 1 && is_string($value['media'] ?? null)) {
                return isset($media[$value['media']]) ? $media[$value['media']]->id : null;
            }

            return array_map($resolve, $value);
        };

        /** @var list<array<string, mixed>> */
        return $resolve($body);
    }

    /** @return array<string, mixed> */
    private static function json(string $name): array
    {
        $decoded = json_decode((string) file_get_contents(database_path('page-templates/'.$name)), true);
        if (! is_array($decoded)) {
            throw new RuntimeException("database/page-templates/{$name} is not JSON");
        }

        return $decoded;
    }
}
