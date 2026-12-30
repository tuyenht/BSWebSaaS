<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Library;

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Storefront\Legal\LegalDocumentFileViews;

/** The page of one document of the library: its name, its short description, its one file and a few of its group. */
final readonly class LibraryPost
{
    /** Documents of the same group listed beside it. */
    private const int SAME_GROUP = 3;

    public function __construct(private LibraryPages $pages, private LibraryReader $reader, private LegalDocumentFileViews $files) {}

    /**
     * What the layout prints, or null for a post that is no document of the library.
     *
     * @param  string  $path  the document's own address in $locale, unprefixed
     * @param  bool  $preview  the admin's preview, which gives the file no address
     * @return array{heading: string, name: string, view: array<string, mixed>}|null
     */
    public function read(Entry $entry, EntryTranslation $translation, ?Taxonomy $category, string $locale, string $path, bool $preview): ?array
    {
        if ($category === null || ! $this->pages->holdsEntry($entry)) {
            return null;
        }
        $files = $this->files->of($entry->id, $path, $locale, $translation->title, $preview);
        $attached = $files['file']['attached'] ?? 0;

        return [
            'heading' => $translation->title,
            'name' => $translation->title,
            'view' => [
                'lead' => trim((string) $translation->excerpt),
                'file' => $files['file'],
                // one file a document: another left on the post is none of its page
                'filesLd' => array_slice($files['filesLd'], 0, 1),
                'same' => $this->reader->sameGroup($locale, $category->id, $entry->id, self::SAME_GROUP),
                ...$this->reader->updated($entry, $translation, is_int($attached) ? $attached : 0, $locale),
            ],
        ];
    }
}
