<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Cms\Actions\SaveEntryDraft;
use App\Modules\Cms\Exceptions\LegalDocumentRejectedException;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Routing\SectionResolver;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Models\Mediable;
use App\Modules\Shared\Support\Cast;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\JoinClause;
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
 * of() reads no plan feature, no section and no right: the caller gates first, and asks only for posts
 * that are filed under the section now, since the rows of a post outside it are not its document files.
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
            if ($entry->type !== 'post' || ($this->sections->forEntry($entry)['key'] ?? null) !== LegalDocumentSection::KEY) {
                throw new LegalDocumentRejectedException('not_in_section');
            }

            $this->write($entry, $this->accepted($entry, $mediaUlids));
        });
    }

    /**
     * The files of each of these posts, the main one first, in one query whatever their number. A post
     * without files has no key. The ids are the caller's own (a page of documents); no file carries one.
     *
     * @param  list<int>  $entryIds
     * @return array<int, list<array{ulid: string, name: string, mime: string, size: int, key: string, width: int|null, height: int|null, alt: array<string, string>}>>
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
            ->get(['media.ulid', 'media.slug', 'media.original_filename', 'media.mime', 'media.size', 'media.storage_key', 'media.width', 'media.height', 'media.alt', 'mediables.mediable_id']);

        $files = [];
        foreach ($rows as $media) {
            $files[Cast::int($media->getAttribute('mediable_id'))][] = [
                'ulid' => $media->ulid,
                'name' => $media->downloadName(),
                'mime' => $media->mime,
                'size' => $media->size,
                'key' => $media->storage_key,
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
        $attached = self::rowsOf($entry)->pluck('media_id')->all();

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
        $shown = self::rowsOf($entry)->whereIn('media_id', Media::query()->select('id'))->orderBy('sort_order')->orderBy('id')->pluck('media_id')->all();
        if (array_map(Cast::int(...), $shown) === $mediaIds) {
            return;
        }

        self::rowsOf($entry)->when($mediaIds !== [], static fn (Builder $query) => $query->where(
            static fn (Builder $gone) => $gone->whereNull('media_id')->orWhereNotIn('media_id', $mediaIds),
        ))->delete();

        $kept = self::rowsOf($entry)->get(['id', 'media_id', 'sort_order'])->keyBy('media_id');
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

    /** @return Builder<Mediable> the post's stored document rows */
    private static function rowsOf(Entry $entry): Builder
    {
        return Mediable::query()
            ->where('mediable_type', 'entry')
            ->where('mediable_id', $entry->id)
            ->where('collection', self::COLLECTION);
    }
}
