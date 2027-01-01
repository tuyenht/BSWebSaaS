<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Cms\Actions\SaveEntryDraft;
use App\Modules\Cms\Exceptions\IncompleteLegalDocumentException;
use App\Modules\Cms\Exceptions\LegalDocumentRejectedException;
use App\Modules\Cms\Exceptions\SectionReadOnlyException;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Routing\SectionResolver;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Models\Mediable;
use App\Modules\Media\Support\MediaKey;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The files of an official document: library files attached to a post of the «Văn bản» section
 * (`mediables`, owner the entry, collection `document_file`), in the order of sort_order 0, 1, 2…: the
 * first is the main file, the others are its annexes.
 *
 * sync() writes the whole ordered list (add, remove, reorder and «make it the main file» are one call),
 * under the rules of SaveLegalDocument: the section on, the post's row locked first, the right to change
 * the post (EntryPolicy::update), a scheduled post written only by a member it is not locked for
 * (SaveEntryDraft::scheduleLock), a post filed under the section, one transaction. It takes PDF, JPEG,
 * PNG and WebP files of the current website that are not in the Trash, at most MAX_BYTES each, each once,
 * at most MAX_FILES; anything else refuses the whole call. A file the document already has is not judged
 * again by type and size, so one the library replaced since never blocks a save. A list that is already
 * what of() reads writes nothing.
 *
 * A file sent to the Trash keeps its row (the library still counts it as used) but of() leaves it out,
 * so the next one is the main file; taken back out, it is where it was, unless the list was changed
 * meanwhile. A file deleted for good takes its rows along (MediaObserver), and so does a post purged for
 * good (EntryObserver). A post moved out of the section keeps its rows.
 *
 * A post of the document library (DocumentLibrary) carries one such file, under the same checks and in the
 * same rows: attachOne(), where a second one takes the place of the first.
 *
 * of() reads no plan feature, no section and no right: the caller gates first, and asks only for posts
 * that are filed under one of the two sections now, since the rows of a post outside it are not its document files.
 *
 * Holds no state, so it is Octane-safe.
 */
final readonly class LegalDocumentFiles
{
    public const string COLLECTION = 'document_file';

    /** The most files one document takes. */
    public const int MAX_FILES = 20;

    /** The largest file a document takes. */
    public const int MAX_BYTES = 10 * 1024 * 1024;

    /** The most ids one statement names: a longer list goes in lots, lowest ids first. */
    private const int LOT = 1000;

    /** The latest time of a replacement taken as real: the start of the year 2100 (Unix time). */
    private const string LATEST = '4102444800';

    /** @var list<string> */
    public const array MIMES = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'];

    public function __construct(private LegalDocumentSection $section, private SectionResolver $sections, private SaveEntryDraft $changes) {}

    /**
     * @param  list<string>  $mediaUlids  every file of the document, the main one first; empty takes them all off
     *
     * @throws LegalDocumentRejectedException off · not_in_section · too_many_files · file_twice · file_missing · file_type · file_size
     * @throws AuthorizationException the member may not change this post, or not while it is scheduled
     * @throws ModelNotFoundException the post left meanwhile (purged), or is another website's
     */
    public function sync(Entry $entry, array $mediaUlids, User $actor): void
    {
        if (! $this->section->enabled()) {
            throw new LegalDocumentRejectedException('off');
        }

        DB::transaction(function () use ($entry, $mediaUlids, $actor): void {
            $this->hold($entry, $actor);
            $this->assertIn(LegalDocumentSection::KEY, $entry);
            $this->write($entry, $this->accepted($entry, $mediaUlids));
        });
    }

    /**
     * Give a post of the document library its one file, in the place of the one it has, or take it off
     * (null). $withEntry, when given, writes the post's own fields under the same lock and transaction: the
     * file stands first, so a live post may be filed under the section in the same save. The post must be
     * in the section once that is done, and a live one must keep a file (LegalDocumentPublication).
     *
     * @param  (Closure(Entry): void)|null  $withEntry
     *
     * @throws LegalDocumentRejectedException not_in_section · file_missing · file_type · file_size
     * @throws IncompleteLegalDocumentException the post is on the website and would have no file there
     * @throws SectionReadOnlyException the website's plan does not give the section
     * @throws AuthorizationException the member may not change this post, or not while it is scheduled
     * @throws ModelNotFoundException the post left meanwhile (purged), or is another website's
     */
    public function attachOne(Entry $entry, ?string $mediaUlid, User $actor, ?Closure $withEntry = null): void
    {
        DB::transaction(function () use ($entry, $mediaUlid, $actor, $withEntry): void {
            $this->hold($entry, $actor);
            if ($withEntry === null) {
                $this->assertIn(DocumentLibrary::KEY, $entry);
            }
            $this->write($entry, $this->accepted($entry, $mediaUlid === null ? [] : [$mediaUlid]));
            if ($withEntry !== null) {
                $withEntry($entry);
                $entry->unsetRelation('taxonomies'); // its categories may have changed: read the main one again
                $this->assertIn(DocumentLibrary::KEY, $entry);
            }
            app(SectionWrites::class)->guard($entry);
            app(LegalDocumentPublication::class)->guardLive($entry);
        });
    }

    /**
     * Whether the post has a file visitors can be given now: one in the Trash is none. For a write that
     * holds the post's row lock: the files are read FOR KEY SHARE, as accepted() reads them, so a move to
     * the Trash under way is waited for, and one that comes later sees what this write decided.
     */
    public static function holdAny(Entry $entry): bool
    {
        return self::holdAll([$entry]);
    }

    /**
     * holdAny() for several posts at once: whether one of them has such a file. A run over many posts calls it
     * for each lot of posts it locks, before the first of them, so that their files are locked in the order of
     * the ids, as a move to the Trash locks them, and not post by post.
     *
     * When one of the posts has such a file, their files in the Trash are held too, though they do not count: one
     * taken back out later could be sent there again. For those nothing is waited for, and one that somebody holds
     * at that moment (it is being taken back out, or deleted for good) is passed over: a delete for good may itself
     * wait for the post that has the file as its cover.
     *
     * @param  list<Entry>  $entries
     */
    public static function holdAll(array $entries): bool
    {
        $posts = array_values(array_map(static fn (Entry $entry): int => $entry->id, array_filter($entries, static fn (Entry $entry): bool => $entry->type === 'post')));

        return $posts !== [] && self::holdFiles([self::rowsOf(...$posts)->select('media_id')]);
    }

    /**
     * Hold these files, those outside the Trash first and then those in it, each time in the order of the ids.
     *
     * @param  list<Builder<Mediable>|list<int>>  $files  which files: a query of their ids, or lots of them, the lowest first
     * @param  list<Builder<Mediable>|list<int>>|null  $trashed  which of the files in the Trash are held, also when there is no other: for a caller that counts the files later on; null: those of $files, when one of them is outside the Trash
     */
    private static function holdFiles(array $files, ?array $trashed = null): bool
    {
        $live = false;
        foreach ($files as $which) {
            $live = self::among(Media::query(), $which)->orderBy('id')->lock('for key share')->pluck('id')->all() !== [] || $live;
        }
        foreach ($trashed ?? ($live ? $files : []) as $which) {
            self::among(Media::onlyTrashed(), $which)->orderBy('id')->lock('for key share skip locked')->pluck('id');
        }

        return $live;
    }

    /**
     * @param  Builder<Media>  $files
     * @param  Builder<Mediable>|list<int>  $which
     * @return Builder<Media>
     */
    private static function among(Builder $files, Builder|array $which): Builder
    {
        return is_array($which) ? $files->whereIntegerInRaw('id', $which) : $files->whereIn('id', clone $which);
    }

    /**
     * For a change that gives categories another section, or their posts other addresses, and so can turn posts on the
     * website into documents of the library: the published posts with a stored document (in the Trash too) are locked
     * in the order of their ids, then their files as holdAll() holds them. A file on its way to the Trash is waited
     * for, so a change into the library then counts its post as one without a file. One that lies in the Trash is held
     * there until the change is done, also when the post has no other: taken out and sent back meanwhile, it could be
     * counted as a file the post no longer has. One that somebody is taking back out at that very moment is not held
     * (holdAll() says why nothing is waited for): sent back before the change is done, it can still be counted so. A
     * post without a stored document has no file to lose. The caller asks before it writes a category: a save holds
     * its post first, then its categories.
     *
     * The posts, then their files, are read first and locked by their ids, each in a statement of its own, here and in
     * holdPublishedFiles(). Asked in one statement, they made the database go through every document once more for each
     * post and each file while it did not know yet how many a website has (one just filled): seconds for a hundred
     * posts, with nobody able to publish. The files are asked for anew once the posts are locked, so those of a post
     * that came meanwhile are held too, though the post is not locked.
     *
     * @param  list<int>|null  $categories  only the posts filed first under one of these; null: every one
     * @param  list<string>  $also  storage keys of other files the change goes on to hold: locked together with these, in one order; none when there is no post
     * @param  bool  $everyPost  lock the posts without a stored document too: for a change that goes on to write them
     */
    public static function holdPublished(?array $categories = null, array $also = [], bool $everyPost = false): void
    {
        $held = false;
        if ($everyPost) {
            foreach ($categories === null ? [null] : array_chunk(self::filed($categories, first: true), self::LOT) as $posts) {
                // locked inside the count: their ids are not needed here
                $held = DB::query()->fromSub(self::published($posts)->select('id')->orderBy('id')->lockForUpdate(), 'held')->count() > 0 || $held;
            }
        } else {
            foreach (array_chunk(self::withDocument($categories), self::LOT) as $posts) {
                $held = self::published($posts)->orderBy('id')->lockForUpdate()->pluck('id')->all() !== [] || $held;
            }
        }
        if ($held) {
            self::holdPublishedFiles($categories, $also);
        }
    }

    /**
     * The files of holdPublished() alone, for the time after LegalDocumentPublication::changeSections(): those of a
     * post that went live while the change waited there are held too. No post is locked, since a post's write holds
     * its row while it waits for that lock; none has to be: a write that takes the file off a live post asks the rule
     * under that lock before it is done, and is refused if the post is in the library by then.
     *
     * @param  list<int>|null  $categories  as holdPublished()
     * @param  list<string>  $also  as holdPublished(), but held without a post too
     */
    public static function holdPublishedFiles(?array $categories = null, array $also = []): void
    {
        $posts = [];
        foreach (array_chunk($categories === null ? self::withDocument(null) : self::filed($categories, first: true), self::LOT) as $lot) {
            array_push($posts, ...self::ids(self::published($lot)->orderBy('id')->pluck('id')));
        }
        self::holdFilesOf($posts, $also);
    }

    /**
     * The published posts, in the Trash too.
     *
     * @param  list<int>|null  $posts  only those among these; null: every one
     * @return Builder<Entry>
     */
    private static function published(?array $posts): Builder
    {
        return Entry::query()->withTrashed()->where('type', 'post')->where('status', 'published')
            ->when($posts !== null, static fn (Builder $entries) => $entries->whereIntegerInRaw('id', $posts ?? []));
    }

    /**
     * holdPublished() for a change that goes on to lock every post filed under these categories, in the order of
     * their ids: all of them are locked here, in that same order, then the files of theirs. (A post filed there
     * after this read is locked by the change itself.) The published posts filed first under $liveUnder, whose
     * addresses the change writes again, are locked among them: two rounds, each in order, could cross a run over
     * many posts.
     *
     * @param  list<int>  $categories
     * @param  list<int>  $liveUnder
     */
    public static function holdFiled(array $categories, array $liveUnder = []): void
    {
        $held = false;
        foreach (self::lots(self::filedOrLive($categories, $liveUnder)) as $posts) {
            $held = Entry::query()->withTrashed()->whereIntegerInRaw('id', $posts)->orderBy('id')->lockForUpdate()->pluck('id')->all() !== [] || $held;
        }
        if ($held) {
            self::holdFilesOf(self::filedOrLive($categories, $liveUnder));   // asked again, as holdPublished() does
        }
    }

    /**
     * @param  list<int>  $categories
     * @param  list<int>  $liveUnder
     * @return list<int> the ids of the posts filed under $categories, then of the published ones (in the Trash too) filed first under $liveUnder
     */
    private static function filedOrLive(array $categories, array $liveUnder): array
    {
        $posts = self::filed($categories);
        foreach ($liveUnder === [] ? [] : array_chunk(self::filed($liveUnder, first: true), self::LOT) as $lot) {
            array_push($posts, ...self::ids(self::published($lot)->pluck('id')));
        }

        return $posts;
    }

    /**
     * Hold every stored file of these posts, and the files outside the Trash that $also names, all in one order.
     *
     * @param  list<int>  $posts
     * @param  list<string>  $also
     */
    private static function holdFilesOf(array $posts, array $also = []): void
    {
        $files = [];
        foreach (array_chunk($posts, self::LOT) as $lot) {
            array_push($files, ...self::ids(self::rows()->whereIntegerInRaw('mediable_id', $lot)->whereNotNull('media_id')->pluck('media_id')));
        }
        $named = $files;
        foreach (array_chunk($also, self::LOT) as $keys) {
            array_push($named, ...self::ids(Media::query()->whereIn('storage_key', $keys)->pluck('id')));
        }
        self::holdFiles(self::lots($named), trashed: self::lots($files));
    }

    /**
     * The posts with a stored document, whatever became of its file.
     *
     * @param  list<int>|null  $categories  only those filed first under one of these; null: every one
     * @return list<int> their ids, in order
     */
    private static function withDocument(?array $categories): array
    {
        $rows = static fn (): Builder => self::rows()->distinct()->orderBy('mediable_id');
        if ($categories === null) {
            return self::ids($rows()->pluck('mediable_id'));
        }
        $posts = [];
        foreach (array_chunk(self::filed($categories, first: true), self::LOT) as $lot) {
            array_push($posts, ...self::ids($rows()->whereIntegerInRaw('mediable_id', $lot)->pluck('mediable_id')));
        }

        return $posts;
    }

    /**
     * @param  list<int>  $categories
     * @param  bool  $first  only the posts whose main category is one of them
     * @return list<int> the ids of the posts filed under them, in order
     */
    private static function filed(array $categories, bool $first = false): array
    {
        return self::ids(DB::table('entry_taxonomies')->where('site_id', app(CurrentSite::class)->id())
            ->whereIntegerInRaw('taxonomy_id', $categories)
            ->when($first, static fn (QueryBuilder $filed) => $filed->where('position', 0))
            ->distinct()->orderBy('entry_id')->pluck('entry_id'));
    }

    /**
     * @param  Collection<array-key, mixed>  $ids
     * @return list<int>
     */
    private static function ids(Collection $ids): array
    {
        return array_values(array_map(Cast::int(...), $ids->all()));
    }

    /**
     * @param  list<int>  $ids
     * @return list<list<int>> each once, in order, at most LOT together
     */
    private static function lots(array $ids): array
    {
        $ids = array_unique($ids);
        sort($ids);

        return array_chunk($ids, self::LOT);
    }

    /**
     * holdAll() for a run in one transaction that locks its posts one by one, or in several lots: all of them are
     * locked first (in the Trash too), in the order of their ids, as the lists lock theirs, then their files. So does
     * a run without a stored document: a move of a category locks the live posts of its branch in that same order.
     * Pages are left out: a move of theirs locks the page tree first.
     *
     * @param  list<Entry>  $entries
     */
    public static function holdRun(array $entries): void
    {
        $ids = array_values(array_map(static fn (Entry $entry): int => $entry->id, array_filter($entries, static fn (Entry $entry): bool => $entry->type === 'post')));
        if (count($ids) < 2) {
            return;
        }
        self::holdAll(array_values(Entry::withTrashed()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id', 'type'])->all()));
    }

    /**
     * Lock the post's row and judge the member on it as it stands now.
     *
     * @throws AuthorizationException
     * @throws ModelNotFoundException
     */
    private function hold(Entry $entry, User $actor): void
    {
        $locked = Entry::query()->whereKey($entry->id)->lockForUpdate()->first()
            ?? throw (new ModelNotFoundException)->setModel(Entry::class, [$entry->id]);
        $entry->setRawAttributes($locked->getAttributes(), true);
        $entry->unsetRelation('taxonomies'); // categories loaded before the lock may be stale

        if (! Gate::forUser($actor)->allows('update', $entry)) {
            throw new AuthorizationException(__('entries.err_update_forbidden'));
        }
        $lock = $this->changes->scheduleLock($entry, $actor);
        if ($lock !== null) {
            throw new AuthorizationException(__('entries.err_'.$lock));
        }
    }

    /** @throws LegalDocumentRejectedException not_in_section */
    private function assertIn(string $sectionKey, Entry $entry): void
    {
        if ($entry->type !== 'post' || ($this->sections->forEntry($entry)['key'] ?? null) !== $sectionKey) {
            throw new LegalDocumentRejectedException('not_in_section');
        }
    }

    /**
     * The files of each of these posts, the main one first, in one query whatever their number. A post
     * without files has no key. The ids are the caller's own (a page of documents); no file carries one.
     * `hash`: the fingerprint of the file's content; `changed`: when it was put on the post,
     * or its content was last replaced in the media library, whichever is later (Unix time).
     *
     * @param  list<int>  $entryIds
     * @return array<int, list<array{ulid: string, name: string, mime: string, size: int, key: string, hash: string, changed: int, width: int|null, height: int|null, alt: array<string, string>}>>
     */
    public function of(array $entryIds): array
    {
        if ($entryIds === []) {
            return [];
        }

        // the models' scopes leave out other websites' files and those in the Trash
        $rows = Media::query()
            ->join('mediables', static fn (JoinClause $join) => $join->on('mediables.media_id', '=', 'media.id')->on('mediables.site_id', '=', 'media.site_id'))
            ->where('mediables.mediable_type', 'entry')
            ->whereIn('mediables.mediable_id', $entryIds)
            ->where('mediables.collection', self::COLLECTION)
            ->orderBy('mediables.mediable_id')
            ->orderBy('mediables.sort_order')
            ->orderBy('mediables.id')
            ->get(['media.ulid', 'media.slug', 'media.original_filename', 'media.mime', 'media.size', 'media.storage_key', 'media.hash', 'media.width', 'media.height', 'media.alt', 'mediables.mediable_id', DB::raw(self::changedSql().' as changed')]);

        $files = [];
        foreach ($rows as $media) {
            $files[Cast::int($media->getAttribute('mediable_id'))][] = [
                'ulid' => $media->ulid,
                'name' => $media->downloadName(),
                'mime' => $media->mime,
                'size' => $media->size,
                'key' => $media->storage_key,
                'hash' => $media->hash,
                'changed' => Cast::int($media->getAttribute('changed') ?? 0),
                'width' => $media->width,
                'height' => $media->height,
                'alt' => array_filter($media->alt ?? [], is_string(...)),
            ];
        }

        return $files;
    }

    /**
     * The ids of the files named, in the order named; type and size are asked of the files the post does
     * not have yet. Their rows are held FOR KEY SHARE until the transaction ends, so a move to the Trash
     * or a delete for good (both take the file's row FOR UPDATE) waits for this write, and one that came
     * first is seen here.
     *
     * @param  list<string>  $ulids
     * @return list<int>
     *
     * @throws LegalDocumentRejectedException
     */
    private function accepted(Entry $entry, array $ulids): array
    {
        if (count($ulids) > self::MAX_FILES) {
            throw new LegalDocumentRejectedException('too_many_files');
        }
        if (count(array_unique($ulids)) !== count($ulids)) {
            throw new LegalDocumentRejectedException('file_twice');
        }
        if ($ulids === []) {
            return [];
        }

        $found = Media::query()->whereIn('ulid', $ulids)->orderBy('id')->lock('for key share')
            ->get(['id', 'ulid', 'mime', 'size'])->keyBy('ulid');
        $attached = self::rowsOf($entry->id)->pluck('media_id')->all();

        $ids = [];
        foreach ($ulids as $ulid) {
            $media = $found->get($ulid) ?? throw new LegalDocumentRejectedException('file_missing');
            if (! in_array($media->id, $attached, true)) {
                if (! in_array($media->mime, self::MIMES, true)) {
                    throw new LegalDocumentRejectedException('file_type');
                }
                if ($media->size > self::MAX_BYTES) {
                    throw new LegalDocumentRejectedException('file_size');
                }
            }
            $ids[] = Cast::int($media->id);
        }

        return $ids;
    }

    /** @param  list<int>  $mediaIds */
    private function write(Entry $entry, array $mediaIds): void
    {
        // what of() reads now: the rows of files that are not in the Trash
        $shown = self::rowsOf($entry->id)->whereIn('media_id', Media::query()->select('id'))->orderBy('sort_order')->orderBy('id')->pluck('media_id')->all();
        if (array_map(Cast::int(...), $shown) === $mediaIds) {
            return;
        }

        self::rowsOf($entry->id)->when($mediaIds !== [], static fn (Builder $query) => $query->where(
            static fn (Builder $gone) => $gone->whereNull('media_id')->orWhereNotIn('media_id', $mediaIds),
        ))->delete();

        $kept = self::rowsOf($entry->id)->get(['id', 'media_id', 'sort_order'])->keyBy('media_id');
        foreach ($mediaIds as $position => $mediaId) {
            $row = $kept->get($mediaId);
            if ($row === null) {
                Mediable::query()->create([
                    'media_id' => $mediaId,
                    'mediable_type' => 'entry',
                    'mediable_id' => $entry->id,
                    'site_id' => $entry->site_id,
                    'collection' => self::COLLECTION,
                    'sort_order' => $position,
                ]);
            } elseif ($row->sort_order !== $position) {
                $row->sort_order = $position;
                $row->save();
            }
        }
    }

    /**
     * SQL: when a file was put on its post, or its content last replaced in the media library, whichever is
     * later (Unix time), over the tables `mediables` and `media`. A stored time of a replacement that is no
     * number, or none between 1970 and LATEST, counts as none.
     *
     * @return literal-string
     */
    public static function changedSql(): string
    {
        $at = "media.meta #>> '{".MediaKey::PREVIOUS_KEYS.",-1,at}'";

        // one CASE inside the other: the number is read only once it is known to be one
        return "greatest(extract(epoch from mediables.created_at), case when jsonb_typeof(media.meta #> '{".MediaKey::PREVIOUS_KEYS.",-1,at}') = 'number'
            then case when ({$at})::numeric between 0 and ".self::LATEST." then ({$at})::numeric end end)::bigint";
    }

    /** @return Builder<Mediable> the posts' stored document rows */
    private static function rowsOf(int ...$posts): Builder
    {
        return self::rows()->whereIn('mediable_id', $posts);
    }

    /** @return Builder<Mediable> the stored document rows of every post */
    private static function rows(): Builder
    {
        return Mediable::query()->where('mediable_type', 'entry')->where('collection', self::COLLECTION);
    }
}
