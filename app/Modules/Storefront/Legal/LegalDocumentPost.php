<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Legal;

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\LegalDocumentDetail;
use App\Modules\Cms\Models\Taxonomy;

/**
 * The page of one official document: a post filed under the «Văn bản» section that carries a document's
 * facts. Any other post (null) is drawn as an ordinary one.
 */
final readonly class LegalDocumentPost
{
    /** Documents of the same kind listed beside it. */
    private const int SAME_KIND = 2;

    public function __construct(
        private LegalDocumentPages $pages,
        private LegalDocumentReader $reader,
        private LegalDocumentPresenter $presenter,
        private LegalDocumentFileViews $files,
    ) {}

    /**
     * `heading`: the page's h1; `name`: its name for search results; `view`: what the layout prints.
     *
     * @param  string  $path  the document's own address in $locale, unprefixed
     * @param  bool  $preview  the admin's preview, which the edge never keeps
     * @return array{heading: string, name: string, view: array<string, mixed>}|null
     */
    public function read(Entry $entry, EntryTranslation $translation, ?Taxonomy $category, string $locale, string $path, bool $preview): ?array
    {
        $facts = $this->factsOf($entry, $category);
        if ($category === null || $facts === null) {
            return null;
        }
        if (! $preview) {
            $this->presenter->keepUntilChange([$facts], $entry->expires_at);
        }

        $root = $this->pages->root();
        $kind = $category->id === $root ? '' : (string) $category->translationFor($locale)?->name;
        $view = [...$this->presenter->facts($facts, $locale), 'kind' => $kind, 'same' => []];
        if ($kind !== '') {
            foreach ($this->reader->sameKind($locale, $category->id, $entry->id, self::SAME_KIND) as $other) {
                $view['same'][] = [...$this->presenter->row($other, $locale, [], $root), 'kind' => $kind];
            }
        }

        // a draft may lack its number or its kind: the heading is then what it has
        $words = ['kind' => $kind, 'number' => $view['number'], 'summary' => $translation->title];
        $whole = $kind !== '' && $view['number'] !== '';

        $heading = $whole ? __('storefront.legal_documents.heading', $words) : $translation->title;
        $view += $this->files->of($entry->id, $path, $locale, $heading, $preview);

        return [
            'heading' => $heading,
            'name' => $whole ? __('storefront.legal_documents.page_title', $words) : $translation->title,
            'view' => $view,
        ];
    }

    /** The facts of $entry when it is an official document of the section, else null: the one rule of its page and its files. */
    public function factsOf(Entry $entry, ?Taxonomy $category): ?LegalDocumentDetail
    {
        if ($category === null || ! $this->pages->holdsEntry($entry, $category)) {
            return null;
        }

        return $entry->legalDocument()->first(['entry_id', 'site_id', 'doc_number', 'issued_on', 'effective_on', 'issuer', 'validity']);
    }
}
