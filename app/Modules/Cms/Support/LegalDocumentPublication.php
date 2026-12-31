<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Cms\Exceptions\IncompleteLegalDocumentException;
use App\Modules\Cms\Exceptions\SectionChangedMeanwhileException;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\LegalDocumentDetail;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Routing\SectionResolver;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\ContentSections;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\PermalinkConfig;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * What an official document must have to be on the website: its type (the post's main category), its
 * number, the day it was issued, who issued it and its summary (the post's title). A post of the document
 * library (DocumentLibrary) must have one thing, its file (FILE): one in the Trash is none. A draft may
 * lack any of them. The one place that rule is written; every road that puts a post on the website, or changes
 * one that is there, asks it under the post's row lock:
 *
 *  - guard(), before a post goes live: PublishEntry, PublishScheduledEntry and
 *    ApplyEntryWorkflowTransition (so an approval for later too, when its time comes);
 *  - guardTime(), before a time to go live is set (the library's file alone): TransitionEntryStatus and
 *    ApproveEntryForLater;
 *  - guardLive(), after a change to a published post: its facts (SaveLegalDocument), the library's file
 *    (LegalDocumentFiles::attachOne), its categories
 *    (EntryCategoryWriter) and a content pack's load;
 *  - unfinishedOnline() before and newlyUnfinished() after a change to the categories or the sections
 *    themselves, in its own transaction: DeleteTaxonomy, MoveTaxonomy and a content pack's load. They ask
 *    the rule about the result, so no road has to predict what it does to the posts it moves.
 *
 * What holds at all times: a post of the section stored as published is complete, in the Trash too. A
 * post keeps its status there and a restore puts it straight back on the website, so
 * guardLive() and the two counts take the posts in the Trash like the others. A library file is the
 * exception: it stays out of the media Trash while its published post is on the website
 * (PublishedLibraryFiles), but may go once that post is in the Trash itself, so a restore asks
 * lacksFileOnline() and brings such a post back as a draft (TransitionEntryStatus::restore()).
 *
 * The library's file is read under a shared lock (LegalDocumentFiles::holdAny), so guard(), guardLive(),
 * guardTime() and lacksFileOnline() are for a write in a transaction, never for a page being drawn.
 *
 * The section of a post must stay what the rule read until the write is done: a category that comes into a section
 * meanwhile would bring the post along unasked. So the rule is asked under a lock of the website's sections shared
 * by all who ask it (holdSections()), and a change that brings categories into one, takes them out or gives their
 * posts other addresses takes the same lock alone (changeSections()): it waits for the writes under way and then
 * reads what they left, and a write that comes later waits for the change. The order of the locks: the posts, their files, this lock, the files again (those of
 * a post that went live while the change waited), the rows of the categories. A load of a content pack then still
 * locks the posts it writes itself: someone publishing one of those at that very moment may meet it, and one of
 * the two is taken back whole and tried again.
 * A category deleted takes no such lock: the posts it moves are locked one by one.
 *
 * The section is read once the lock is held, from the database: what the request remembers may be older. When it
 * is, the request forgets it, and a post about to go live, to get a time to go live or to be re-filed while live is
 * refused (SectionChangedMeanwhileException): its address and its approval flow were taken from the section it is
 * no longer in. The next try judges the new one. So is a post about to go live whose category has another category
 * above it than the one the request read, where the address holds them all (guardPlace()).
 *
 * A post belongs to the section through its main category (SectionResolver). One with no main category
 * is a document when it carries a document's facts: its type is what is missing. So a document re-filed
 * to another section keeps its facts and is an ordinary post there, but cannot lose its last category
 * while it is published: it would be a document again, without a type (a facet or a tag is no category).
 * Any other post lacks nothing. A post with a main category in another section costs guard() the lock and one
 * read of its section, no read of the facts, and none of its categories when they are loaded (its roads load
 * them once, under the post's lock); one with no main category costs the one read of the facts. The section's own category is not a
 * type: the editor files a post there while no type is picked. The rule does not ask whether the
 * website's plan includes the section: a post scheduled before the plan changed must not go up
 * unfinished either.
 */
final readonly class LegalDocumentPublication
{
    /** What is asked, in the order a person is told. */
    public const array PARTS = ['type', 'number', 'issued_on', 'issuer', 'summary'];

    /** What a post of the document library must have. */
    public const string FILE = 'file';

    public function __construct(private SectionResolver $sections, private ContentSections $own, private CurrentSite $site, private PermalinkConfig $permalinks) {}

    /**
     * Until the transaction ends, no category changes section by a change that takes changeSections(). Taken
     * after the post's row, and before the first write to a category: a change holds the lock while it waits for
     * those. Many hold it together, so posts never wait for each other here.
     */
    public static function holdSections(): void
    {
        DB::select('select pg_advisory_xact_lock_shared(hashtextextended(?, 0))', [self::sectionsLock()]);
    }

    /**
     * For a change that gives categories another section, or their posts other addresses: wait for every write that
     * holds holdSections(), and keep the next ones waiting until the transaction ends. Taken after the posts and files
     * the change locks, and before it writes a category. From then on it locks no post of its own accord: a post's
     * write holds its row while it waits here. A change into the document library holds the files of the posts once
     * more (LegalDocumentFiles::holdPublishedFiles()).
     */
    public static function changeSections(): void
    {
        DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [self::sectionsLock()]);
    }

    private static function sectionsLock(): string
    {
        return 'document_sections:'.app(CurrentSite::class)->id();
    }

    /**
     * Refuse to put $entry on the website while something is missing, or in a section its road has not judged it
     * by. $locale: the language going live (its title is the summary); null when every language goes live with
     * the post.
     *
     * @throws IncompleteLegalDocumentException
     * @throws SectionChangedMeanwhileException its category went to another section, or its address changed with it, while this waited: nothing is missing, try again
     */
    public function guard(Entry $entry, ?string $locale = null): void
    {
        $this->accept($this->judge($entry, $locale));
        $this->guardPlace($entry);
    }

    /**
     * After judge(), under its lock: refuse a post whose main category was read before the wait and stands under
     * another one now, where the address holds every category above the post. One more read there, none elsewhere; a
     * category not loaded yet is read when the address is written, and those above it always are.
     *
     * @throws SectionChangedMeanwhileException
     */
    private function guardPlace(Entry $entry): void
    {
        $type = $entry->type === 'post' && $entry->relationLoaded('taxonomies') ? $entry->primaryCategory() : null;
        $section = $type === null ? null : $this->sections->forCategory($type);
        if ($type === null || $section === null || $this->permalinks->pattern($section['key'], $section['type']) !== 'category_path') {
            return;
        }
        $parent = DB::table('taxonomies')->where('site_id', $this->site->id())->where('id', $type->id)->value('parent_id');
        if (($parent === null ? null : Cast::int($parent)) !== $type->parent_id) {
            throw new SectionChangedMeanwhileException;
        }
    }

    /**
     * Refuse a change that would leave a published post without what it needs, one in the Trash too (a
     * restore puts it back on the website as it is). A draft or a scheduled post is never refused here.
     *
     * @param  bool  $refiled  the change gives the post another main category: its address follows that one's section, which must be the one remembered
     *
     * @throws IncompleteLegalDocumentException
     * @throws SectionChangedMeanwhileException as guard(), for a post that was re-filed
     */
    public function guardLive(Entry $entry, bool $refiled = false): void
    {
        if ($entry->status === 'published') {
            $judged = $this->judge($entry, null);
            $this->accept(['lacks' => $judged['lacks'], 'moved' => $refiled && $judged['moved']]);
        }
    }

    /**
     * Refuse a publishing time for a post of the document library without its file, as guard() refuses the
     * publish itself. An official document is not asked here: what it lacks is named when it goes live.
     *
     * @throws IncompleteLegalDocumentException
     * @throws SectionChangedMeanwhileException as guard()
     */
    public function guardTime(Entry $entry): void
    {
        $judged = $this->judge($entry, null);
        $this->accept(['lacks' => $judged['lacks'] === [self::FILE] ? [self::FILE] : [], 'moved' => $judged['moved']]);
    }

    /** Whether $entry is a post of the document library stored as published while its file is gone. */
    public function lacksFileOnline(Entry $entry): bool
    {
        return $entry->status === 'published' && $this->judge($entry, null)['lacks'] === [self::FILE];
    }

    /**
     * How many published posts (in the Trash too) filed first under one of these categories have no file outside
     * the Trash: what newlyUnfinished() would count once they are categories of the document library. Holds nothing.
     *
     * @param  list<int>  $categories
     */
    public function withoutFileUnder(array $categories): int
    {
        return $categories === [] ? 0 : $this->withoutFile($categories)->count();
    }

    /**
     * @param  array{lacks: list<string>, moved: bool}  $judged
     *
     * @throws IncompleteLegalDocumentException
     * @throws SectionChangedMeanwhileException
     */
    private function accept(array $judged): void
    {
        if ($judged['lacks'] !== []) {
            throw IncompleteLegalDocumentException::for($judged['lacks']);
        }
        if ($judged['moved']) {
            throw new SectionChangedMeanwhileException;
        }
    }

    /**
     * lacks: the parts of PARTS that $entry lacks, or FILE alone for a post of the document library; empty when
     * it has them all or is neither. moved: the section of its main category is not the one the request
     * remembered, which is forgotten then.
     *
     * The section is read once holdSections() is held, from the database, so it stays so until the write is done.
     *
     * @return array{lacks: list<string>, moved: bool}
     */
    private function judge(Entry $entry, ?string $locale): array
    {
        if ($entry->type !== 'post') {
            return ['lacks' => [], 'moved' => false];
        }
        $type = $entry->primaryCategory();
        if (! $type instanceof Taxonomy) {
            return ['lacks' => $this->factsLacking($entry, null, $locale), 'moved' => false];
        }
        self::holdSections();
        $section = $this->sections->storedKeyOf($type->id);

        return [
            'lacks' => match (true) {
                DocumentLibrary::is($section) => LegalDocumentFiles::holdAny($entry) ? [] : [self::FILE],
                $section === LegalDocumentSection::KEY => $this->factsLacking($entry, $type, $locale),
                default => [],
            },
            'moved' => $this->sections->forgetIfChanged($type->id, $section),
        ];
    }

    /** @return list<string> the parts an official document of $type (null: none picked) lacks; none for a post with neither a type nor facts */
    private function factsLacking(Entry $entry, ?Taxonomy $type, ?string $locale): array
    {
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
     * After newlyUnfinished() refused a change: whether every post it spoils is one of the document library
     * without a file, for the refusal to say so.
     *
     * @param  list<int>  $before
     */
    public function onlyFilesLack(array $before): bool
    {
        return $this->unfinished()
            ?->when($before !== [], static fn (Builder $posts) => $posts->whereRaw('id <> ALL (CAST(? AS bigint[]))', ['{'.implode(',', $before).'}']))
            ->where('lacks_file', false)
            ->doesntExist() ?? false;
    }

    /**
     * Rows (id, lacks_file) of the published posts that break the rule: guard() for many posts at once, but for the
     * title, which no category or section changes. They are the posts filed first under a category of the
     * section that lack a fact or stand in the section's own category, and the posts with a document's
     * facts and no main category; and the posts filed first under a category of the document library that
     * have no file outside the Trash. So it reads the posts of the two sections and the website's facts,
     * never the other posts. Null, after one query, on a website without either section (or whose sections
     * cover no category yet).
     */
    private function unfinished(): ?Builder
    {
        $covered = $this->sections->categoriesIn([LegalDocumentSection::KEY, DocumentLibrary::KEY]);
        $categories = array_keys($covered, LegalDocumentSection::KEY, true);
        $groups = array_keys($covered, DocumentLibrary::KEY, true);
        if ($categories === []) {
            return $groups === [] ? null : DB::query()->fromSub($this->withoutFile($groups), 'unfinished');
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
            ->selectRaw('e.id, false as lacks_file');
        $untyped = DB::table('legal_document_details as d')
            ->join('entries as e', static fn (JoinClause $join) => $join->on('e.id', '=', 'd.entry_id')->on('e.site_id', '=', 'd.site_id'))
            ->where('d.site_id', $site)
            ->where('e.type', 'post')
            ->where('e.status', 'published')
            // a scalar look-up, not NOT EXISTS: that becomes an anti join the planner may run over every post
            ->whereRaw('(select et.id from entry_taxonomies as et where et.site_id = ? and et.entry_id = d.entry_id and et.position = 0 limit 1) is null', [$site])
            ->selectRaw('e.id, false as lacks_file');
        $all = $filed->unionAll($untyped);
        if ($groups !== []) {
            $all->unionAll($this->withoutFile($groups));
        }

        return DB::query()->fromSub($all, 'unfinished');
    }

    /**
     * The published posts filed first under one of these categories of the document library that have no file
     * outside the Trash, as unfinished() rows.
     *
     * @param  non-empty-list<int>  $groups
     */
    private function withoutFile(array $groups): Builder
    {
        return DB::table('entry_taxonomies as et')
            ->join('entries as e', static fn (JoinClause $join) => $join->on('e.id', '=', 'et.entry_id')->on('e.site_id', '=', 'et.site_id'))
            ->where('et.site_id', $this->site->id())
            ->whereIntegerInRaw('et.taxonomy_id', $groups)
            ->where('et.position', 0)
            ->where('e.type', 'post')
            ->where('e.status', 'published')
            ->whereNotExists(static fn (Builder $file) => $file->selectRaw('1')->from('mediables as mb')
                ->join('media as m', static fn (JoinClause $join) => $join->on('m.id', '=', 'mb.media_id')->on('m.site_id', '=', 'mb.site_id'))
                ->whereColumn('mb.site_id', 'e.site_id')
                ->where('mb.mediable_type', 'entry')
                ->whereColumn('mb.mediable_id', 'e.id')
                ->where('mb.collection', LegalDocumentFiles::COLLECTION)
                ->whereNull('m.deleted_at'))
            ->selectRaw('e.id, true as lacks_file');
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
