<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Cms\Exceptions\IncompleteLegalDocumentException;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\LegalDocumentDetail;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Routing\SectionResolver;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\ContentSections;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * What an official document must have to be on the website: its type (the post's main category), its
 * number, the day it was issued, who issued it and its summary (the post's title). A draft may lack any
 * of them. The one place that rule is written; every road that puts a post on the website, or changes
 * one that is there, asks it under the post's row lock:
 *
 *  - guard(), before a post goes live: PublishEntry, PublishScheduledEntry and
 *    ApplyEntryWorkflowTransition (so an approval for later too, when its time comes);
 *  - guardLive(), after a change to a published post: its facts (SaveLegalDocument), its categories
 *    (EntryCategoryWriter) and a content pack's load;
 *  - unfinishedOnline() before and newlyUnfinished() after a change to the categories or the sections
 *    themselves, in its own transaction: DeleteTaxonomy, MoveTaxonomy and a content pack's load. They ask
 *    the rule about the result, so no road has to predict what it does to the posts it moves.
 *
 * What holds at all times: a post of the section stored as published is complete, in the Trash too. A
 * post keeps its status there and a restore puts it straight back on the website, asking nothing, so
 * guardLive() and the two counts take the posts in the Trash like the others.
 *
 * A post belongs to the section through its main category (SectionResolver). One with no main category
 * is a document when it carries a document's facts: its type is what is missing. So a document re-filed
 * to another section keeps its facts and is an ordinary post there, but cannot lose its last category
 * while it is published: it would be a document again, without a type (a facet or a tag is no category).
 * Any other post is never refused. A post with a main category in another section costs guard() no read
 * of the facts, and none of its categories when they are loaded (its roads load them once, under the
 * lock); one with no main category costs the one read of the facts. The section's own category is not a
 * type: the editor files a post there while no type is picked. The rule does not ask whether the
 * website's plan includes the section: a post scheduled before the plan changed must not go up
 * unfinished either.
 */
final readonly class LegalDocumentPublication
{
    /** What is asked, in the order a person is told. */
    public const array PARTS = ['type', 'number', 'issued_on', 'issuer', 'summary'];

    public function __construct(private SectionResolver $sections, private ContentSections $own, private CurrentSite $site) {}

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
     * Refuse a change that would leave a published post without what it needs, one in the Trash too (a
     * restore puts it back on the website as it is). A draft or a scheduled post is never refused here.
     *
     * @throws IncompleteLegalDocumentException
     */
    public function guardLive(Entry $entry): void
    {
        if ($entry->status === 'published') {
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
    private function isSectionItself(int $categoryId): bool
    {
        return $this->own->taxonomyIdOf(LegalDocumentSection::KEY) === $categoryId;
    }

    /**
     * The website's published posts (in the Trash too) that break the rule now, for newlyUnfinished() to
     * leave out: normally none.
     *
     * @return list<int>
     */
    public function unfinishedOnline(): array
    {
        $ids = $this->unfinished()?->pluck('id')->all() ?? [];

        return array_values(array_map(Cast::int(...), $ids));
    }

    /**
     * How many published posts (in the Trash too) break the rule now and did not before the change: those
     * not in $before, what unfinishedOnline() said then. Compared post by post, not as two totals, so a
     * change that finishes one document never hides that it spoils another; and a post that was already
     * wrong never stands in the way of an unrelated change.
     *
     * @param  list<int>  $before
     */
    public function newlyUnfinished(array $before): int
    {
        return $this->unfinished()
            ?->when($before !== [], static fn (Builder $posts) => $posts->whereRaw('id <> ALL (CAST(? AS bigint[]))', ['{'.implode(',', $before).'}']))
            ->count() ?? 0;
    }

    /**
     * Rows (id) of the published posts that break the rule: missing() for many posts at once, but for the
     * title, which no category or section changes. They are the posts filed first under a category of the
     * section that lack a fact or stand in the section's own category, and the posts with a document's
     * facts and no main category. So it reads the section's posts and the website's facts, never the
     * other posts. Null, after one query, on a website without the section (or whose section covers no
     * category yet).
     */
    private function unfinished(): ?Builder
    {
        $categories = $this->sections->categoriesOf(LegalDocumentSection::KEY);
        if ($categories === []) {
            return null;
        }
        $site = $this->site->id();
        $own = $this->own->taxonomyIdOf(LegalDocumentSection::KEY);

        $filed = DB::table('entry_taxonomies as et')
            ->join('entries as e', static fn (JoinClause $join) => $join->on('e.id', '=', 'et.entry_id')->on('e.site_id', '=', 'et.site_id'))
            ->leftJoin('legal_document_details as d', static fn (JoinClause $join) => $join->on('d.entry_id', '=', 'e.id')->on('d.site_id', '=', 'e.site_id'))
            ->where('et.site_id', $site)
            ->whereIntegerInRaw('et.taxonomy_id', $categories)
            ->where('et.position', 0)
            ->where('e.type', 'post')
            ->where('e.status', 'published')
            ->where(static fn (Builder $lacking) => $lacking->where('et.taxonomy_id', $own)
                ->orWhereNull('d.doc_number')->orWhereNull('d.issued_on')->orWhereNull('d.issuer'))
            ->select('e.id');
        $untyped = DB::table('legal_document_details as d')
            ->join('entries as e', static fn (JoinClause $join) => $join->on('e.id', '=', 'd.entry_id')->on('e.site_id', '=', 'd.site_id'))
            ->where('d.site_id', $site)
            ->where('e.type', 'post')
            ->where('e.status', 'published')
            // a scalar look-up, not NOT EXISTS: that becomes an anti join the planner may run over every post
            ->whereRaw('(select et.id from entry_taxonomies as et where et.site_id = ? and et.entry_id = d.entry_id and et.position = 0 limit 1) is null', [$site])
            ->select('e.id');

        return DB::query()->fromSub($filed->unionAll($untyped), 'unfinished');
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
