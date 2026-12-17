<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Cms\Exceptions\IncompleteLegalDocumentException;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\LegalDocumentDetail;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Routing\SectionResolver;
use App\Modules\Tenancy\Context\ContentSections;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;

/**
 * What an official document must have to be on the website: its type (the post's main category), its
 * number, the day it was issued, who issued it and its summary (the post's title). A draft may lack any
 * of them. The one place that rule is written; every road that puts a post on the website, or changes
 * one that is there, asks it under the post's row lock:
 *
 *  - guard(), before a post goes live: PublishEntry, PublishScheduledEntry and
 *    ApplyEntryWorkflowTransition (so an approval for later too, when its time comes);
 *  - guardLive(), after a change to a live post: its facts (SaveLegalDocument), its categories
 *    (EntryCategoryWriter) and a content pack's load;
 *  - strandsPublicPosts(), before a category that holds posts comes under the section.
 *
 * A post belongs to the section through its main category (SectionResolver). One with no main category
 * is a document when it carries a document's facts: its type is what is missing. Any other post is
 * never refused, and costs no read of the facts. The section's own category is not a type: the editor
 * files a post there while no type is picked. The rule does not ask whether the website's plan
 * includes the section: a post scheduled before the plan changed must not go up unfinished either.
 */
final readonly class LegalDocumentPublication
{
    /** What is asked, in the order a person is told. */
    public const array PARTS = ['type', 'number', 'issued_on', 'issuer', 'summary'];

    public function __construct(private SectionResolver $sections, private ContentSections $own) {}

    /**
     * Refuse to put $entry on the website while something is missing. $locale: the language going live
     * (its title is the summary); null when every language goes live with the post.
     *
     * @throws IncompleteLegalDocumentException
     */
    public function guard(Entry $entry, ?string $locale = null): void
    {
        $missing = $this->missing($entry, $locale);
        if ($missing !== []) {
            throw IncompleteLegalDocumentException::for($missing);
        }
    }

    /**
     * Refuse a change that would leave a post on the website without what it needs. A post that is not
     * on the website now (a draft, a scheduled one, one in the Trash) is never refused here.
     *
     * @throws IncompleteLegalDocumentException
     */
    public function guardLive(Entry $entry): void
    {
        if ($entry->status === 'published' && ! $entry->trashed()) {
            $this->guard($entry);
        }
    }

    /**
     * The parts of PARTS that $entry lacks; empty when it has them all or is not a document.
     *
     * @return list<string>
     */
    public function missing(Entry $entry, ?string $locale = null): array
    {
        if ($entry->type !== 'post') {
            return [];
        }
        $type = $entry->primaryCategory();
        if ($type instanceof Taxonomy && ($this->sections->forCategory($type)['key'] ?? null) !== LegalDocumentSection::KEY) {
            return [];
        }
        $facts = LegalDocumentDetail::query()->find($entry->id);
        if (! $type instanceof Taxonomy && ! $facts instanceof LegalDocumentDetail) {
            return [];
        }

        $blank = [
            'type' => ! $type instanceof Taxonomy || $this->isSectionItself($type->id),
            'number' => ($facts->doc_number ?? '') === '',
            'issued_on' => $facts?->issued_on === null,
            'issuer' => ($facts->issuer ?? '') === '',
            'summary' => ! $this->hasSummary($entry, $locale),
        ];

        return array_values(array_filter(self::PARTS, static fn (string $part): bool => $blank[$part]));
    }

    /** Whether the category is the section's own one, which stands for «no type picked». */
    public function isSectionItself(int $categoryId): bool
    {
        return $this->own->taxonomyIdOf(LegalDocumentSection::KEY) === $categoryId;
    }

    /**
     * Whether a post on the website now, filed first under one of $categoryIds, has no complete facts:
     * asked before those categories come under the section from outside it, which would show such a post
     * there. $losesType: the change also takes their type from them, so any such post counts. One query.
     *
     * @param  list<int>  $categoryIds
     */
    public function strandsPublicPosts(array $categoryIds, bool $losesType = false): bool
    {
        if ($categoryIds === []) {
            return false;
        }

        return Entry::query()
            ->where('entries.type', 'post')
            ->where('entries.status', 'published')
            ->whereExists(static fn (Builder $main) => $main->selectRaw('1')->from('entry_taxonomies as et')
                ->whereColumn('et.site_id', 'entries.site_id')
                ->whereColumn('et.entry_id', 'entries.id')
                ->where('et.position', 0)
                ->whereIn('et.taxonomy_id', $categoryIds))
            ->when(! $losesType, static fn ($posts) => $posts
                ->leftJoin('legal_document_details as d', static fn (JoinClause $join) => $join->on('d.entry_id', '=', 'entries.id')->on('d.site_id', '=', 'entries.site_id'))
                ->where(static fn ($facts) => $facts->whereNull('d.doc_number')->orWhereNull('d.issued_on')->orWhereNull('d.issuer')))
            ->exists();
    }

    /** Whether each language that is, or goes, live with the post has a title. */
    private function hasSummary(Entry $entry, ?string $locale): bool
    {
        if ($locale !== null) {
            return trim((string) $entry->translationFor($locale)?->title) !== '';
        }
        $titles = $entry->translations()
            ->when($entry->status === 'published', static fn ($live) => $live->where('status', 'published'))
            ->pluck('title')
            ->all();

        return $titles !== [] && array_filter($titles, static fn (mixed $title): bool => ! is_string($title) || trim($title) === '') === [];
    }
}
