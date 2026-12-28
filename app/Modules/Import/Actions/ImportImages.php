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
 *  - Which file: the original first, whatever size the address names, and the address as given only when
 *    the old website has no such original (WpPicture), or refuses it without the size parameters it was
 *    written with, as a service that signs its addresses does. The row is kept under the address that was
 *    fetched, so every size of one picture finds the same file. A failure is kept under the original's.
 *  - Which order: pictures that failed in an earlier call are taken last, the one tried longest ago first,
 *    so that a few which fail every time never use up each call before the others had their turn. The
 *    answers stay in the caller's order. An address that failed is not downloaded again in the same call.
 *  - The same picture twice: known by its address it is not downloaded again; else the same content is one
 *    file (UploadMedia). Two calls at once: the second waits for the first's row (ImportLedger::claim) and
 *    finds the picture there.
 *  - A file in the Trash is reported, never brought back. One deleted for good is brought in again, as the
 *    member could upload it again. Both only for a member who may see the library: anyone else gets the
 *    answer of a picture that is still here. Who may see it but not restore the file is told to ask someone
 *    who may, as at an ordinary upload, and gets no name for the file.
 *  - A picture's address may be on any public host (many websites keep pictures elsewhere), on the default
 *    port of http or https, without a user name, at every redirect too.
 *  - Limits: SECONDS for one picture, all its requests together; no download is begun once the batch's
 *    `stopAt` has passed or when it could take the call past MAX_BYTES, whatever became of what was
 *    downloaded. The rest is answered as not reached. A name lookup cannot be cut short (SafeHttp), so a
 *    call may outlast stopAt by one picture and its lookups.
 *  - Whether to send the same call again: the report's `goesOn`, true when a limit ended this call with
 *    pictures left, and either this call brought one in, or it tried one for the first time and another
 *    without a failure on its row (one row for every size of a picture) is left, which the next call takes
 *    before those that have one. Both can happen only once for a picture, so a caller who sends the call
 *    again as long as `goesOn` is true comes to an end, however many pictures fail each time.
 *  - The copy on disk is gone when the picture is done. One left by a process that was killed is removed by
 *    a later call on the same machine.
 *  - No room left, the member's right taken away meanwhile, the website closed or the database connection
 *    lost ends the call: nothing more is downloaded.
 *  - A refusal is kept on the picture's row (status `failed`) with its sentence. No row is written for what
 *    was not tried: an address that is none, a picture not reached, any picture of a website that was full
 *    before the first download; nor for a member who lost the right, or when the connection was lost.
 *    Nothing of an address or of an answer goes to the log or the audit.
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

    /** Seconds for one picture, every address it is tried at included. */
    public const int SECONDS = 10;

    /** How the name of a picture's copy on disk begins. */
    private const string COPY = 'import-picture-';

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
                throw new AuthorizationException(self::noRight()->sentence);
            }
        }) ?? throw new RuntimeException('An import of pictures has a run.');

        $pictures = array_map(static fn (ImportedPicture $item): ?WpPicture => WpPicture::of($item->sourceUrl), $batch->items);
        $stopped = $shut = null;
        $here = $failed = $refused = [];
        try {
            [$shut, $here, $failed] = $this->context->asMember($siteId, $actor, fn (): array => $this->look($pictures, $run->id, $actor));
        } catch (SiteNotActive) {
            $stopped = ImportProblem::WebsiteClosed;
        } catch (Throwable $e) {
            $this->context->fault($e, self::about($siteId, $run, null));
            $stopped = ImportProblem::NotReached;
        }

        self::dropOldCopies();
        $results = $left = [];
        $taken = 0;
        // whether a limit ended the call; whether it brought a picture in; whether one failed for the first time
        $limit = $came = $firstFailure = false;
        foreach (self::order($pictures, $failed) as $index) {
            $item = $batch->items[$index];
            $position = $index + 1;
            $picture = $pictures[$index];
            // told even after the call stopped: it needs no download
            $known = $picture === null ? null : self::known($picture, $here);
            if ($known !== null) {
                $results[$index] = self::again($position, $item, $known);

                continue;
            }
            if ($stopped === null && ($batch->timeIsUp() || self::shareTaken($taken))) {
                $stopped = ImportProblem::NotReached;
                $limit = true;
            }
            if ($stopped !== null) {
                $left[$index] = $stopped;

                continue;
            }
            if ($picture === null) {
                $results[$index] = self::failed($position, $item, new DraftRefusal(ImportProblem::FieldsInvalid, (string) __('import.picture_address_invalid')));

                continue;
            }
            if ($shut !== null) {
                $results[$index] = self::failed($position, $item, $shut);
                $stopped = ImportProblem::NotReached;

                continue;
            }

            $address = $picture->candidates[0];
            $got = null;
            try {
                ['address' => $address, 'got' => $got] = $this->fetch($picture, $refused, $taken);
                if ($got === null) {
                    $left[$index] = $stopped = ImportProblem::NotReached;
                    $limit = true;

                    continue;
                }
                if (is_array($got)) {
                    $got = self::onDisk($got['bytes'], $got['filename'], $got['ext']);
                }
                $result = $this->context->asMember($siteId, $actor, fn (): ImportItemResult => $this->bring($position, $item, $picture, $address, $got, $actor, $run->id));
            } catch (Throwable $e) {
                [$result, $stopped] = $this->ended($e, $siteId, $position, $item, $run)
                    ?? $this->afterFault($siteId, $position, $item, $address['url'], $actor, $run);
            } finally {
                if ($got instanceof UploadedFile) {
                    @unlink($got->getPathname());
                }
            }
            $results[$index] = $result;
            if ($result->code === null || in_array($result->code, [ImportProblem::AlreadyHere, ImportProblem::FileInTrash], true)) {
                $here[$address['key']] = $result;
                $came = true;
            } else {
                // a fault or a refusal of the library; what the old website answered is kept by fetch()
                $refused[$address['url']] ??= ['why' => new DraftRefusal($result->code, (string) $result->problem), 'denied' => false];
                // only a failure that was written down is known to the next call
                if ($result->itemUlid !== null) {
                    $firstFailure = $firstFailure || self::place($picture, $failed) === 0;
                    $failed[$address['key']] = 1;
                }
            }
            if ($result->code === ImportProblem::StorageFull || $result->code === ImportProblem::Forbidden) {
                $stopped = ImportProblem::NotReached;
            }
        }

        $goesOn = $limit && $left !== []
            && ($came || ($firstFailure && array_any(array_keys($left), static fn (int $index): bool => self::place($pictures[$index], $failed) === 0)));
        foreach ($left as $index => $code) {
            $results[$index] = self::notReached($index + 1, $batch->items[$index], $code, $goesOn);
        }
        ksort($results);
        $withoutAlt = count(array_filter($batch->items, static fn (ImportedPicture $item): bool => ! $item->hasAlt()));

        return $this->runs->finish($siteId, $run, $actor, array_values($results), $batch->connection, $withoutAlt, $goesOn);
    }

    /**
     * The places of the pictures in the order they are taken: the caller's, with those that failed before
     * put last, in the order of $failed.
     *
     * @param  list<WpPicture|null>  $pictures
     * @param  array<string, int>  $failed  place by key
     * @return list<int>
     */
    private static function order(array $pictures, array $failed): array
    {
        $places = array_map(static fn (?WpPicture $picture): int => self::place($picture, $failed), $pictures);
        asort($places);

        return array_keys($places);
    }

    /**
     * The picture's place among those that failed, 0 when it never did.
     *
     * @param  array<string, int>  $failed  place by key
     */
    private static function place(?WpPicture $picture, array $failed): int
    {
        return max([0, ...array_map(static fn (array $address): int => $failed[$address['key']] ?? 0, $picture->candidates ?? [])]);
    }

    /** Whether one more download could take the call past what it may take, after $taken bytes. */
    private static function shareTaken(int $taken): bool
    {
        return $taken + self::MAX_FILE_BYTES > self::MAX_BYTES;
    }

    /**
     * Before any download: why no picture can be stored at all, if so (the right is gone, no room is left);
     * which of the pictures were brought in before, by key; which could not be, by key with the place in
     * the order to try them again. The same number of queries for any number of pictures.
     *
     * @param  list<WpPicture|null>  $pictures
     * @return array{0: DraftRefusal|null, 1: array<string, ImportItemResult>, 2: array<string, int>}
     */
    private function look(array $pictures, int $runId, User $actor): array
    {
        if (! self::mayAdd($actor)) {
            return [self::noRight(), [], []];
        }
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
                $settled[] = ['id' => $row->id, 'status' => 'created', 'problem' => null];
            }
        }
        $this->ledger->settle($runId, $settled);

        return [
            $this->storage->fits(1) ? null : PictureRefusal::storageFull(),
            $here,
            $keys === [] ? [] : $this->ledger->failedPictures(array_values($keys)),
        ];
    }

    /**
     * Download the picture: the first of its addresses the old website has a file at, and after one that is
     * denied the address as written, where that one says more. `got` is the file, or why there is none, or
     * null when the call's share ran out between two addresses; `address` is where it came from. A failure
     * is told of the original: that is the picture's one row. $refused holds why each address of this call
     * gave no file, by url: one in it is not asked again. $taken grows by every byte downloaded.
     *
     * @param  array<string, array{why: DraftRefusal, denied: bool}>  $refused
     * @return array{address: array{url: string, key: string}, got: array{bytes: string, url: string, filename: string, mime: string, ext: string}|DraftRefusal|null}
     */
    private function fetch(WpPicture $picture, array &$refused, int &$taken): array
    {
        $ends = hrtime(true) + self::SECONDS * 1_000_000_000;
        $why = PictureRefusal::of(new MediaRejectedException('fetch_unreachable'));
        $next = $picture->candidates;
        while (($address = array_shift($next)) !== null) {
            if (! isset($refused[$address['url']])) {
                $left = ($ends - hrtime(true)) / 1_000_000_000;
                if ($left <= 0) {
                    $why = PictureRefusal::of(new MediaRejectedException('fetch_unreachable'));

                    break;
                }
                if (self::shareTaken($taken)) {
                    return ['address' => $address, 'got' => null];
                }
                try {
                    $file = $this->fetcher->fetch($address['url'], $left, plain: true);
                    $taken += strlen($file['bytes']);

                    return ['address' => $address, 'got' => $file];
                } catch (MediaRejectedException $e) {
                    $taken += $e->taken;
                    $refused[$address['url']] = ['why' => PictureRefusal::of($e), 'denied' => PictureRefusal::denied($e)];
                }
            }
            ['why' => $why, 'denied' => $denied] = $refused[$address['url']];
            $next = match (true) {
                $why->code === ImportProblem::NotFound => $next,
                $denied && $picture->cut => array_slice($next, -1),
                default => [],
            };
        }

        return ['address' => $picture->candidates[0], 'got' => $why];
    }

    /** The picture as an upload of that name, ending as its real type does; a name nobody could read is replaced. */
    private static function onDisk(string $bytes, string $name, string $ext): UploadedFile
    {
        $name = SourceAddress::readable($name) ? Str::beforeLast($name, '.') : 'anh';
        $path = tempnam(sys_get_temp_dir(), self::COPY);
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
     * member's right comes before anything is read or told. $from is the address the file came from.
     *
     * @param  array{url: string, key: string}  $from
     */
    private function bring(int $position, ImportedPicture $item, WpPicture $picture, array $from, UploadedFile|DraftRefusal $got, User $actor, int $runId): ImportItemResult
    {
        if (! self::mayAdd($actor)) {
            return self::failed($position, $item, self::noRight());
        }
        [$row, $address, $file] = $this->claim($from['url'], $runId);
        $known = self::imported($position, $item->sourceUrl, $row, $file, $actor);
        if ($known !== null) {
            // another call brought it in while this one downloaded it
            $this->ledger->settle($runId, [['id' => $row->id, 'status' => 'created', 'problem' => null]]);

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
            ? new ImportItemResult($position, $item->sourceUrl, ImportOutcome::Created, null, $row->ulid, mediaUlid: self::maySee($actor) ? $file->ulid : null)
            : self::found($position, $item->sourceUrl, $row, $file, $actor, 'import.picture_same_file');
        // a file in the Trash is what the picture became, too: once restored, it is used
        $this->ledger->settle($runId, [[
            'id' => $row->id, 'status' => 'created', 'problem' => null, 'mediaId' => Cast::int($file->getKey()), 'address' => $address,
        ]]);
        $this->ledger->passOver($runId, array_values(array_diff(array_column($picture->candidates, 'key'), [$from['key']])));

        return $result;
    }

    /** Remove the copies a killed process left behind: no call works on a picture for an hour. */
    private static function dropOldCopies(): void
    {
        foreach (glob(sys_get_temp_dir().'/'.self::COPY.'*') ?: [] as $path) {
            if ((int) @filemtime($path) < time() - 3600) {
                @unlink($path);
            }
        }
    }

    /** The library's file with the same content that UploadMedia found in the Trash. */
    private function sameInTrash(UploadedFile $file): ?Media
    {
        return Media::onlyTrashed()->where('collection', 'library')->where('hash', (string) hash_file('sha256', $file->getPathname()))->first();
    }

    /**
     * Keep the refusal on the picture's row; one brought in before (and deleted since) stays known as such,
     * and the refusal beside it says that it failed since (ImportLedger::failedPictures).
     */
    private function refuse(int $position, ImportedPicture $item, DraftRefusal $refusal, ImportItem $row, SourceAddress $address, int $runId): ImportItemResult
    {
        $this->ledger->settle($runId, [[
            'id' => $row->id, 'status' => $row->status === 'created' ? 'created' : 'failed', 'problem' => $refusal->sentence, 'address' => $address,
        ]]);

        return self::failed($position, $item, $refusal, $row->ulid);
    }

    /**
     * The picture's row, held to the end of the transaction; the address as it was asked for, size included,
     * for the row to say where the file came from; and the file it became when that is still in the library
     * or its Trash.
     *
     * @return array{0: ImportItem, 1: SourceAddress, 2: Media|null}
     */
    private function claim(string $url, int $runId): array
    {
        $known = WpPicture::address($url);
        $address = SourceAddress::of($url);
        if ($known === null || $address === null) {
            throw new RuntimeException('A picture has an address.');
        }
        $row = $this->ledger->claim('media', $runId, [['locale' => '', 'address' => $known]])[0];
        $file = $row->media_id === null ? null : Media::withTrashed()->whereKey($row->media_id)->first();

        return [$row, $address, $file];
    }

    /**
     * The picture's answer when $e ends the whole call, with what the pictures after it are told: the
     * website was closed, or the connection to the database dropped. Null for any other fault. Logged,
     * but for a closed website.
     *
     * @return array{0: ImportItemResult, 1: ImportProblem}|null
     */
    private function ended(Throwable $e, int $siteId, int $position, ImportedPicture $item, ImportRun $run): ?array
    {
        if ($e instanceof SiteNotActive) {
            return [self::notReached($position, $item, ImportProblem::WebsiteClosed, false), ImportProblem::WebsiteClosed];
        }

        return $this->context->fault($e, self::about($siteId, $run, $position))
            ? [self::failed($position, $item, new DraftRefusal(ImportProblem::ConnectionLost, (string) __('import.connection_lost'))), ImportProblem::NotReached]
            : null;
    }

    /**
     * What is left of a picture a fault interrupted. Its transaction is gone, and the stored file with it,
     * except when the fault came after the commit: then the file is there and is reported. Otherwise its
     * row is written again as failed, so the next import tries it. With it, what the pictures after it are
     * told when the call ends here (ended()), else null.
     *
     * @return array{0: ImportItemResult, 1: ImportProblem|null}
     */
    private function afterFault(int $siteId, int $position, ImportedPicture $item, string $url, User $actor, ImportRun $run): array
    {
        $fault = new DraftRefusal(ImportProblem::Fault, (string) __('import.fault'));
        try {
            return [$this->context->asMember($siteId, $actor, function () use ($position, $item, $url, $actor, $run, $fault): ImportItemResult {
                if (! self::mayAdd($actor)) {
                    return self::failed($position, $item, self::noRight());
                }
                [$row, $address, $file] = $this->claim($url, $run->id);
                $known = self::imported($position, $item->sourceUrl, $row, $file, $actor);
                if ($known === null) {
                    return $this->refuse($position, $item, $fault, $row, $address, $run->id);
                }

                return $file !== null && ! $file->trashed() && $row->last_run_id === $run->id
                    ? new ImportItemResult($position, $item->sourceUrl, ImportOutcome::Created, null, $row->ulid, mediaUlid: $known->mediaUlid)
                    : $known;
            }), null];
        } catch (Throwable $e) {
            return $this->ended($e, $siteId, $position, $item, $run) ?? [self::failed($position, $item, $fault), null];
        }
    }

    /** Whether the member may add pictures to the website whose context is open. */
    public static function mayAdd(User $actor): bool
    {
        return Gate::forUser($actor)->allows('create', Media::class);
    }

    private static function noRight(): DraftRefusal
    {
        return new DraftRefusal(ImportProblem::Forbidden, (string) __('import.pictures_forbidden'));
    }

    /** Whether the member may be told what became of a file: still in the library, in its Trash, or deleted for good. */
    private static function maySee(User $actor): bool
    {
        return Gate::forUser($actor)->allows('viewAny', Media::class);
    }

    /** What is told of a picture brought in before; null when it is to be brought in (again). */
    private static function imported(int $position, string $source, ImportItem $row, ?Media $file, User $actor): ?ImportItemResult
    {
        return $row->status !== 'created' || ($file === null && self::maySee($actor))
            ? null
            : self::found($position, $source, $row, $file, $actor, 'import.already_here');
    }

    /**
     * A picture whose file was here before: usable as it is, or in the Trash, where a person has to decide.
     * One who may restore the file gets its ulid, one who may only see the library is told to ask. To a
     * member who may not see the library it is a file that is still here ($live says how).
     */
    private static function found(int $position, string $source, ImportItem $row, ?Media $file, User $actor, string $live): ImportItemResult
    {
        $shown = self::maySee($actor) ? $file : null;
        $trashed = $shown !== null && $shown->trashed();
        $theirs = $shown !== null && (! $trashed || Gate::forUser($actor)->allows('restore', $shown));

        return new ImportItemResult(
            $position,
            $source,
            $trashed ? ImportOutcome::Failed : ImportOutcome::Skipped,
            (string) __(match (true) {
                ! $trashed => $live,
                $theirs => 'import.picture_in_trash',
                default => 'media.err_in_trash',
            }),
            $row->ulid,
            code: $trashed ? ImportProblem::FileInTrash : ImportProblem::AlreadyHere,
            mediaUlid: $theirs ? $shown->ulid : null,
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

    /** $goesOn: whether the same call sent again gets further; the sentence says the same as the report. */
    private static function notReached(int $position, ImportedPicture $item, ImportProblem $code, bool $goesOn): ImportItemResult
    {
        return new ImportItemResult($position, $item->sourceUrl, ImportOutcome::NotReached, (string) __(match (true) {
            $code === ImportProblem::WebsiteClosed => 'import.website_closed',
            $goesOn => 'import.not_reached',
            default => 'import.picture_not_reached',
        }), code: $code);
    }

    /** @return array<string, int|string|null> */
    private static function about(int $siteId, ImportRun $run, ?int $position): array
    {
        return ['site_id' => $siteId, 'run' => $run->ulid, 'item' => $position];
    }
}
