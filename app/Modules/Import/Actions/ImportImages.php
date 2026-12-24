<?php

declare(strict_types=1);

namespace App\Modules\Import\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Import\Data\ImportBatch;
use App\Modules\Import\Data\ImportedPicture;
use App\Modules\Import\Data\ImportItemResult;
use App\Modules\Import\Data\ImportReport;
use App\Modules\Import\Enums\ImportOutcome;
use App\Modules\Import\Enums\ImportProblem;
use App\Modules\Import\Models\ImportItem;
use App\Modules\Import\Models\ImportRun;
use App\Modules\Import\Support\DraftRefusal;
use App\Modules\Import\Support\ImportContext;
use App\Modules\Import\Support\ImportLedger;
use App\Modules\Import\Support\ImportRuns;
use App\Modules\Import\Support\PictureRefusal;
use App\Modules\Import\Support\SourceAddress;
use App\Modules\Import\WordPress\WpPicture;
use App\Modules\Media\Actions\UploadMedia;
use App\Modules\Media\Exceptions\MediaRejectedException;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Services\ExternalImageFetcher;
use App\Modules\Media\Support\MediaKey;
use App\Modules\Media\Support\MediaStorage;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Exceptions\SiteNotActive;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Brings up to MAX_ITEMS pictures of an old website into the library of website $siteId, for $actor: each
 * through UploadMedia, so with the checks, the storage limit and the opaque name of any upload.
 *
 * Call it outside any website context. What is already here is read in one short context; every download
 * then runs with no context and no transaction open, and each picture is stored with its import_items row
 * in a transaction of its own (ImportContext): one that is refused or fails leaves the others alone. One
 * file is held at a time, on disk between its download and its storing.
 *
 *  - Which file: the original of a WordPress size first, the address as given when the old website has no
 *    such original (WpPicture). The row is kept under the address that was fetched, so every size of one
 *    picture finds the same file.
 *  - The same picture twice: known by its address it is not downloaded again; else the same content is one
 *    file (UploadMedia). Two calls at once: the second waits for the first's row (ImportLedger::claim) and
 *    finds the picture there.
 *  - A file in the Trash is reported, never brought back. One deleted for good is brought in again, as the
 *    member could upload it again. Both only for a member who may see that: anyone else gets the answer of
 *    a picture that is still here.
 *  - A picture's address may be on any public host (many websites keep pictures elsewhere), on the default
 *    port of http or https, without a user name, at every redirect too.
 *  - Limits: SECONDS for one picture, all its requests together; no download is begun once the batch's
 *    `stopAt` has passed or when it could take the call past MAX_BYTES. The rest is answered as not
 *    reached, and the same call goes on. A name lookup cannot be cut short (SafeHttp), so a call may
 *    outlast stopAt by one picture and its lookups.
 *  - No room left, or the member's right taken away meanwhile, ends the call.
 *  - A refusal is kept on the picture's row (status `failed`) with its sentence. Nothing of an address or
 *    of an answer goes to the log or the audit.
 *
 * Refused as a whole before anything is written: ValidationException (no picture, more than MAX_ITEMS, a
 * host that is not one), SiteNotActive, AuthorizationException (the member may not upload here). There is
 * no trial: it would download everything and throw it away. Holds no state.
 */
final readonly class ImportImages
{
    public const int MAX_ITEMS = 20;

    /** The most one call downloads. */
    public const int MAX_BYTES = 60 * 1024 * 1024;

    /** The most one picture may weigh: what the library takes. */
    public const int MAX_FILE_BYTES = UploadMedia::MAX_KB * 1024;

    /** Seconds for one picture, the try for its original included. */
    public const int SECONDS = 10;

    public function __construct(
        private ImportContext $context,
        private ImportRuns $runs,
        private ImportLedger $ledger,
        private ExternalImageFetcher $fetcher,
        private UploadMedia $upload,
        private MediaStorage $storage,
    ) {}

    /**
     * @param  ImportBatch<ImportedPicture>  $batch
     *
     * @throws ValidationException
     * @throws SiteNotActive
     * @throws AuthorizationException
     */
    public function handle(int $siteId, ImportBatch $batch, User $actor): ImportReport
    {
        if ($batch->trial) {
            throw new InvalidArgumentException('Pictures have no trial.');
        }
        MediaKey::assertConfigured();
        $run = $this->runs->start($siteId, $batch, self::MAX_ITEMS, $actor, static function () use ($actor): void {
            if (! self::mayAdd($actor)) {
                throw new AuthorizationException((string) __('import.pictures_forbidden'));
            }
        }) ?? throw new RuntimeException('An import of pictures has a run.');

        $pictures = array_map(static fn (ImportedPicture $item): ?WpPicture => WpPicture::of($item->sourceUrl), $batch->items);
        $stopped = null;
        $room = true;
        $here = [];
        try {
            [$room, $here] = $this->context->asMember($siteId, $actor, fn (): array => $this->look($pictures, $run->id, $actor));
        } catch (SiteNotActive) {
            $stopped = ImportProblem::WebsiteClosed;
        } catch (Throwable $e) {
            $this->context->fault($e, self::about($siteId, $run, null));
            $stopped = ImportProblem::NotReached;
        }

        $results = [];
        $taken = 0;
        foreach ($batch->items as $index => $item) {
            $position = $index + 1;
            $picture = $pictures[$index];
            // told even after the call stopped: it needs no download
            $known = $picture === null ? null : self::known($picture, $here);
            if ($known !== null) {
                $results[] = self::again($position, $item, $known);

                continue;
            }
            $stopped ??= $batch->timeIsUp() || $taken + self::MAX_FILE_BYTES > self::MAX_BYTES ? ImportProblem::NotReached : null;
            if ($stopped !== null) {
                $results[] = self::notReached($position, $item, $stopped);

                continue;
            }
            if ($picture === null) {
                $results[] = self::failed($position, $item, new DraftRefusal(ImportProblem::FieldsInvalid, (string) __('import.picture_address_invalid')));

                continue;
            }
            if (! $room) {
                $results[] = self::failed($position, $item, PictureRefusal::storageFull());
                $stopped = ImportProblem::NotReached;

                continue;
            }

            $address = $picture->candidates[0];
            $got = null;
            try {
                ['address' => $address, 'got' => $got, 'taken' => $bytes] = $this->fetch($picture);
                $taken += $bytes;
                $result = $this->context->asMember($siteId, $actor, fn (): ImportItemResult => $this->bring($position, $item, $address['url'], $got, $actor, $run->id));
            } catch (SiteNotActive) {
                $stopped = ImportProblem::WebsiteClosed;
                $result = self::notReached($position, $item, $stopped);
            } catch (Throwable $e) {
                $lost = $this->context->fault($e, self::about($siteId, $run, $position));
                $stopped = $lost ? ImportProblem::NotReached : null;
                $result = $lost
                    ? self::failed($position, $item, new DraftRefusal(ImportProblem::ConnectionLost, (string) __('import.connection_lost')))
                    : $this->afterFault($siteId, $position, $item, $address['url'], $actor, $run);
            } finally {
                if ($got instanceof UploadedFile) {
                    @unlink($got->getPathname());
                }
            }
            $results[] = $result;
            if (in_array($result->code, [null, ImportProblem::AlreadyHere, ImportProblem::FileInTrash], true)) {
                $here[$address['key']] = $result;
            }
            if ($result->code === ImportProblem::StorageFull || $result->code === ImportProblem::Forbidden) {
                $stopped = ImportProblem::NotReached;
            }
        }

        $withoutAlt = count(array_filter($batch->items, static fn (ImportedPicture $item): bool => ! $item->hasAlt()));

        return $this->runs->finish($siteId, $run, $actor, $results, $batch->connection, $withoutAlt);
    }

    /**
     * Before any download: whether there is room for more, and which of the pictures were brought in
     * before, by key. The same number of queries for any number of pictures.
     *
     * @param  list<WpPicture|null>  $pictures
     * @return array{0: bool, 1: array<string, ImportItemResult>}
     */
    private function look(array $pictures, int $runId, User $actor): array
    {
        $keys = [];
        foreach (array_filter($pictures) as $picture) {
            foreach ($picture->candidates as $address) {
                $keys[$address['key']] = $address['key'];
            }
        }
        $rows = $keys === [] ? [] : $this->ledger->importedPictures(array_values($keys));
        $ids = array_values(array_filter(array_map(static fn (ImportItem $row): ?int => $row->media_id, $rows)));
        $files = [];
        foreach ($ids === [] ? [] : Media::withTrashed()->whereIn('id', $ids)->get(['id', 'ulid', 'site_id', 'created_by', 'deleted_by', 'deleted_at']) as $file) {
            $files[Cast::int($file->getKey())] = $file;
        }

        $here = $settled = [];
        foreach ($rows as $key => $row) {
            $known = self::imported(0, '', $row, $files[$row->media_id ?? 0] ?? null, $actor);
            if ($known !== null) {
                $here[$key] = $known;
                $settled[] = ['id' => $row->id, 'status' => 'created', 'problem' => $known->problem];
            }
        }
        $this->ledger->settle($runId, $settled);

        return [$this->storage->fits(1), $here];
    }

    /**
     * Download the picture: the first of its addresses the old website has a file at. `got` is a temporary
     * file the caller deletes, or why there is none; `address` is where it came from. A failure is told of
     * the original: that is the picture's one row.
     *
     * @return array{address: array{url: string, key: string}, got: UploadedFile|DraftRefusal, taken: int}
     */
    private function fetch(WpPicture $picture): array
    {
        $ends = hrtime(true) + self::SECONDS * 1_000_000_000;
        $taken = 0;
        $refused = new MediaRejectedException('fetch_unreachable');
        foreach ($picture->candidates as $address) {
            $left = ($ends - hrtime(true)) / 1_000_000_000;
            if ($left <= 0) {
                $refused = new MediaRejectedException('fetch_unreachable');

                break;
            }
            try {
                $file = $this->fetcher->fetch($address['url'], $left, plain: true);

                return ['address' => $address, 'got' => self::onDisk($file['bytes'], $file['filename'], $file['ext']), 'taken' => $taken + strlen($file['bytes'])];
            } catch (MediaRejectedException $e) {
                $refused = $e;
                $taken += $e->taken;
                if (! in_array($e->status(), PictureRefusal::GONE, true)) {
                    break;
                }
            }
        }

        return ['address' => $picture->candidates[0], 'got' => PictureRefusal::of($refused), 'taken' => $taken];
    }

    /** The picture as an upload of that name, ending as its real type does; a name nobody could read is replaced. */
    private static function onDisk(string $bytes, string $name, string $ext): UploadedFile
    {
        $name = SourceAddress::readable($name) ? Str::beforeLast($name, '.') : 'anh';
        $path = tempnam(sys_get_temp_dir(), 'import-');
        if ($path === false) {
            throw new RuntimeException('A downloaded picture has no place on disk.');
        }
        if (@file_put_contents($path, $bytes) !== strlen($bytes)) {
            @unlink($path);

            throw new RuntimeException('A downloaded picture could not be written to disk.');
        }

        return new UploadedFile($path, $name.'.'.$ext, null, null, true);
    }

    /**
     * One picture, inside the website's context: its row taken, then the file stored, or why not. The
     * member's right comes before anything is read or told.
     */
    private function bring(int $position, ImportedPicture $item, string $url, UploadedFile|DraftRefusal $got, User $actor, int $runId): ImportItemResult
    {
        if (! self::mayAdd($actor)) {
            return self::failed($position, $item, new DraftRefusal(ImportProblem::Forbidden, (string) __('import.pictures_forbidden')));
        }
        [$row, $address, $file] = $this->claim($url, $runId);
        $known = self::imported($position, $item->sourceUrl, $row, $file, $actor);
        if ($known !== null) {
            // another call brought it in while this one downloaded it
            $this->ledger->settle($runId, [['id' => $row->id, 'status' => 'created', 'problem' => $known->problem]]);

            return $known;
        }
        if ($got instanceof DraftRefusal) {
            return $this->refuse($position, $item, $got, $row, $address, $runId);
        }

        try {
            $file = $this->upload->handle($got, createdBy: $actor->id);
        } catch (MediaRejectedException $e) {
            $file = $e->reason === 'in_trash' ? $this->sameInTrash($got) : null;
            if ($file === null) {
                return $this->refuse($position, $item, PictureRefusal::of($e), $row, $address, $runId);
            }
        }

        $result = $file->wasRecentlyCreated
            ? new ImportItemResult($position, $item->sourceUrl, ImportOutcome::Created, null, $row->ulid, mediaUlid: self::seen($file, $actor) ? $file->ulid : null)
            : self::found($position, $item->sourceUrl, $row, $file, $actor, 'import.picture_same_file');
        // a file in the Trash is what the picture became, too: once restored, it is used
        $this->ledger->settle($runId, [[
            'id' => $row->id, 'status' => 'created', 'problem' => $result->problem, 'mediaId' => Cast::int($file->getKey()), 'address' => $address,
        ]]);

        return $result;
    }

    /** The library's file with the same content that UploadMedia found in the Trash. */
    private function sameInTrash(UploadedFile $file): ?Media
    {
        return Media::onlyTrashed()->where('collection', 'library')->where('hash', (string) hash_file('sha256', $file->getPathname()))->first();
    }

    /** Keep the refusal on the picture's row; one brought in before (and deleted since) stays known as such. */
    private function refuse(int $position, ImportedPicture $item, DraftRefusal $refusal, ImportItem $row, SourceAddress $address, int $runId): ImportItemResult
    {
        $this->ledger->settle($runId, [[
            'id' => $row->id, 'status' => $row->status === 'created' ? 'created' : 'failed', 'problem' => $refusal->sentence, 'address' => $address,
        ]]);

        return self::failed($position, $item, $refusal, $row->ulid);
    }

    /**
     * The picture's row, held to the end of the transaction, its address, and the file it became when that
     * is still in the library or its Trash.
     *
     * @return array{0: ImportItem, 1: SourceAddress, 2: Media|null}
     */
    private function claim(string $url, int $runId): array
    {
        $address = WpPicture::address($url) ?? throw new RuntimeException('A picture has an address.');
        $row = $this->ledger->claim('media', $runId, [['locale' => '', 'address' => $address]])[0];
        $file = $row->media_id === null ? null : Media::withTrashed()->whereKey($row->media_id)->first();

        return [$row, $address, $file];
    }

    /**
     * What is left of a picture a fault interrupted. Its transaction is gone, and the stored file with it,
     * except when the fault came after the commit: then the file is there and is reported. Otherwise its
     * row is written again as failed, so the next import tries it.
     */
    private function afterFault(int $siteId, int $position, ImportedPicture $item, string $url, User $actor, ImportRun $run): ImportItemResult
    {
        $fault = new DraftRefusal(ImportProblem::Fault, (string) __('import.fault'));
        try {
            return $this->context->asMember($siteId, $actor, function () use ($position, $item, $url, $actor, $run, $fault): ImportItemResult {
                [$row, $address, $file] = $this->claim($url, $run->id);
                $known = self::imported($position, $item->sourceUrl, $row, $file, $actor);
                if ($known === null) {
                    return $this->refuse($position, $item, $fault, $row, $address, $run->id);
                }

                return $file !== null && ! $file->trashed() && $row->last_run_id === $run->id
                    ? new ImportItemResult($position, $item->sourceUrl, ImportOutcome::Created, null, $row->ulid, mediaUlid: $known->mediaUlid)
                    : $known;
            });
        } catch (Throwable $e) {
            $this->context->fault($e, self::about($siteId, $run, $position));

            return self::failed($position, $item, $fault);
        }
    }

    private static function mayAdd(User $actor): bool
    {
        return Gate::forUser($actor)->allows('create', Media::class);
    }

    /** Whether the member may be told of the file: one in the library, in its Trash, or (null) deleted for good. */
    private static function seen(?Media $file, User $actor): bool
    {
        $gate = Gate::forUser($actor);

        return $file !== null && $file->trashed() ? $gate->allows('restore', $file) : $gate->allows('viewAny', Media::class);
    }

    /** What is told of a picture brought in before; null when it is to be brought in (again). */
    private static function imported(int $position, string $source, ImportItem $row, ?Media $file, User $actor): ?ImportItemResult
    {
        return $row->status !== 'created' || ($file === null && self::seen(null, $actor))
            ? null
            : self::found($position, $source, $row, $file, $actor, 'import.already_here');
    }

    /**
     * A picture whose file was here before: usable as it is, or in the Trash, where a person has to decide.
     * To a member who may not see what became of the file it is one that is still here ($live says how).
     */
    private static function found(int $position, string $source, ImportItem $row, ?Media $file, User $actor, string $live): ImportItemResult
    {
        $shown = self::seen($file, $actor) ? $file : null;
        $trashed = $shown !== null && $shown->trashed();

        return new ImportItemResult(
            $position,
            $source,
            $trashed ? ImportOutcome::Failed : ImportOutcome::Skipped,
            (string) __($trashed ? 'import.picture_in_trash' : $live),
            $row->ulid,
            code: $trashed ? ImportProblem::FileInTrash : ImportProblem::AlreadyHere,
            mediaUlid: $shown?->ulid,
        );
    }

    /**
     * The picture among those that are here, the original first.
     *
     * @param  array<string, ImportItemResult>  $here
     */
    private static function known(WpPicture $picture, array $here): ?ImportItemResult
    {
        foreach ($picture->candidates as $address) {
            if (isset($here[$address['key']])) {
                return $here[$address['key']];
            }
        }

        return null;
    }

    /** What was found once, told of another item of the call; one this call brought in is here already by now. */
    private static function again(int $position, ImportedPicture $item, ImportItemResult $known): ImportItemResult
    {
        $failed = $known->outcome === ImportOutcome::Failed;

        return new ImportItemResult(
            $position,
            $item->sourceUrl,
            $failed ? $known->outcome : ImportOutcome::Skipped,
            $failed ? $known->problem : (string) __('import.already_here'),
            $known->itemUlid,
            code: $failed ? $known->code : ImportProblem::AlreadyHere,
            mediaUlid: $known->mediaUlid,
        );
    }

    private static function failed(int $position, ImportedPicture $item, DraftRefusal $refusal, ?string $itemUlid = null): ImportItemResult
    {
        return new ImportItemResult($position, $item->sourceUrl, ImportOutcome::Failed, $refusal->sentence, $itemUlid, code: $refusal->code);
    }

    private static function notReached(int $position, ImportedPicture $item, ImportProblem $code): ImportItemResult
    {
        return new ImportItemResult($position, $item->sourceUrl, ImportOutcome::NotReached,
            (string) __($code === ImportProblem::WebsiteClosed ? 'import.website_closed' : 'import.not_reached'), code: $code);
    }

    /** @return array<string, int|string|null> */
    private static function about(int $siteId, ImportRun $run, ?int $position): array
    {
        return ['site_id' => $siteId, 'run' => $run->ulid, 'item' => $position];
    }
}
