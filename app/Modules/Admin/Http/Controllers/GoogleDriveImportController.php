<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Support\Media\ImportSlots;
use App\Modules\Admin\Support\Media\PickState;
use App\Modules\Admin\Support\Media\PickTicket;
use App\Modules\Admin\Support\Media\PickTickets;
use App\Modules\Admin\Support\Media\PictureSources;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Media\Actions\ImportDriveFile;
use App\Modules\Media\Actions\UploadMedia;
use App\Modules\Media\Exceptions\DriveFileRefusedException;
use App\Modules\Media\Exceptions\MediaRejectedException;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Services\GoogleDriveFiles;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use RuntimeException;

/**
 * What came of a pick in Google Drive (GoogleDrivePickController), for the picker that began it: how it
 * stands, the chosen files, each of them brought into the library, and its end. A JSON API for fetch(),
 * whose import answers as the upload endpoints do (MediaUploadController). A large picture may come to the
 * browser instead, in parts (picture()), which sends up a smaller one by those endpoints.
 *
 * The browser sends the pick code, in the body, and the place of a file in the list; never an address, a
 * Drive id or a name. What it may reach is what the ticket of this member, website and session holds
 * (PickTickets). An unknown pick, somebody else's and one that is over get the same answer.
 */
final readonly class GoogleDriveImportController
{
    /** How long one file may take, what Google says of it included, in seconds. */
    private const float SECONDS = 20;

    /** The part of SECONDS that asking Google about the file may take. */
    private const float DESCRIBE_SECONDS = 5;

    /** What the bytes of a file show and another try cannot change: kept in the ticket, so they are fetched once. */
    private const array OF_THE_BYTES = ['unsupported_type', 'too_large'];

    /** When a browser told «busy» may try again, in seconds. */
    private const int RETRY_AFTER = 2;

    /** The header of picture() that says how heavy the whole picture is, in bytes; media-picker-gdrive.js reads it. */
    private const string WHOLE_SIZE = 'X-Picture-Size';

    public function __construct(
        private PickTickets $tickets,
        private PictureSources $sources,
        private GoogleDriveFiles $drive,
        private ImportDriveFile $importFile,
        private ImportSlots $slots,
        private SupportSession $support,
    ) {}

    /** How the pick stands. Google is not asked and nothing is written. */
    public function status(Request $request): JsonResponse
    {
        $ticket = $this->ticket($request);

        return $ticket === null ? self::expired(200) : self::standing($ticket);
    }

    /**
     * The chosen files in the order they were chosen. What Google said of a file is kept in the ticket; only a
     * file it could not be asked about is asked about again.
     */
    public function files(Request $request): JsonResponse
    {
        $ticket = $this->ready($request);
        if ($ticket instanceof JsonResponse) {
            return $ticket;
        }
        $files = $ticket->files;
        $unknown = array_diff_key($ticket->ids, $files);
        if ($unknown !== []) {
            try {
                $said = $this->slots->run(app(CurrentSite::class)->id(), Cast::int(Auth::id()), fn (): array => $this->drive->describe(Cast::string($ticket->accessToken), $unknown));
            } catch (DriveFileRefusedException $e) {
                if ($e->reason === DriveFileRefusedException::BUSY) {
                    return self::refused($e);
                }
                $this->tickets->forget($ticket); // the token is dead, and the pick with it

                return self::expired();
            }
            $this->keep($ticket, $said);
            $files += $said;
        }

        $list = [];
        foreach (array_keys($ticket->ids) as $place) {
            ['name' => $name, 'size' => $size, 'mime' => $mime, 'error' => $error] = $files[$place];
            $list[] = [
                'index' => $place, 'name' => $name, 'size' => $size, 'mime' => $mime,
                ...(GoogleDriveFiles::isLarge($files[$place]) ? ['large' => true] : []),
                ...($error === null ? [] : ['error' => $error]),
            ];
        }

        return response()->json(['files' => $list]);
    }

    /** Brings the file at one place of the list into the library; one that already came answers with the same file. */
    public function import(Request $request): JsonResponse|Response
    {
        return $this->ofFile($request, function (PickTicket $ticket, int $place, string $id) use ($request): JsonResponse {
            $ulid = $this->alreadyHere($ticket, $place)
                ?? $this->slots->run(app(CurrentSite::class)->id(), Cast::int(Auth::id()), fn (): string => $this->bring($ticket, $place, $id, self::sent($request, 'pictures') === true));

            return response()->json(['ulid' => $ulid]);
        });
    }

    /**
     * One part of a large picture, for the browser to make the picture smaller before it goes into the library as
     * an upload from the computer does. Nothing is stored. The places are given back once the part is here, before
     * it is sent: the browser asks for the next part as soon as it has this one, and would find its own place taken.
     */
    public function picture(Request $request): JsonResponse|Response
    {
        return $this->ofFile($request, function (PickTicket $ticket, int $place, string $id) use ($request): Response {
            $part = self::sent($request, 'part');
            if (! is_int($part)) {
                throw new MediaRejectedException('file_invalid');
            }
            ['bytes' => $bytes, 'whole' => $whole] = $this->slots->run(app(CurrentSite::class)->id(), Cast::int(Auth::id()), fn (): array => $this->part($ticket, $place, $id, $part));

            return response($bytes, 200, [
                'Content-Type' => 'application/octet-stream',
                'Content-Disposition' => 'attachment',
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'no-store, private',
                self::WHOLE_SIZE => (string) $whole,
            ]);
        });
    }

    /**
     * The answer $work makes of the file the request names by its place in the list, or why it has none.
     *
     * @param  callable(PickTicket, int, string): (JsonResponse|Response)  $work  given the ticket, the place and the file's id
     */
    private function ofFile(Request $request, callable $work): JsonResponse|Response
    {
        $ticket = $this->ready($request);
        if ($ticket instanceof JsonResponse) {
            return $ticket;
        }

        try {
            $place = self::sent($request, 'index');
            $id = is_int($place) ? $ticket->idAt($place) : null;
            if (! is_int($place) || $id === null) {
                throw new MediaRejectedException('file_invalid');
            }

            return $work($ticket, $place, $id);
        } catch (MediaRejectedException $e) {
            return response()->json(['message' => $e->userMessage(), 'reason' => $e->reason], 422);
        } catch (DriveFileRefusedException $e) {
            if ($e->reason === DriveFileRefusedException::PICK_EXPIRED) {
                $this->tickets->forget($ticket);
            }

            return self::refused($e);
        } catch (RuntimeException $e) {
            report($e);

            return response()->json(['message' => __('media.err_unexpected')], 500);
        }
    }

    /** The picker is done with the pick, or gives it up: the access token goes now, not when the ticket ends. */
    public function forget(Request $request): JsonResponse|Response
    {
        $ticket = $this->ticket($request);
        if ($ticket === null) {
            return self::expired();
        }
        $this->tickets->forget($ticket);

        return response()->noContent();
    }

    /**
     * @param  bool  $picturesOnly  the file is for a picture field, which takes no PDF
     * @return string the ulid of the library file
     */
    private function bring(PickTicket $ticket, int $place, string $id, bool $picturesOnly): string
    {
        $started = hrtime(true);
        $file = $this->described($ticket, $place, $id);
        if ($file['size'] > UploadMedia::MAX_KB * 1024) {
            throw new MediaRejectedException('too_large'); // a large picture, which comes in smaller or not at all
        }
        if ($picturesOnly && ! str_starts_with($file['mime'], 'image/')) {
            throw new MediaRejectedException('unsupported_type');
        }
        try {
            $media = $this->importFile->handle(
                Cast::string($ticket->accessToken), $id, $file['name'], $file['size'], self::SECONDS - (hrtime(true) - $started) / 1e9,
                Cast::int(Auth::id()), mayRestore: Gate::allows('media.delete.any'), folderId: $ticket->folderId,
                picturesOnly: $picturesOnly,
            );
        } catch (MediaRejectedException $e) {
            if (in_array($e->reason, self::OF_THE_BYTES, true)) {
                $this->keep($ticket, [$place => [...$file, 'error' => $e->reason]]);
            }

            throw $e;
        }
        $this->tickets->imported($ticket, $place, $media->ulid);

        return $media->ulid;
    }

    /** @return array{bytes: string, whole: int} */
    private function part(PickTicket $ticket, int $place, string $id, int $part): array
    {
        $started = hrtime(true);
        $file = $this->described($ticket, $place, $id);
        if (! GoogleDriveFiles::isLarge($file) || ($file['size'] !== null && $part * GoogleDriveFiles::PART >= $file['size'])) {
            throw new MediaRejectedException('file_invalid');
        }

        return $this->drive->part(Cast::string($ticket->accessToken), $id, $part, self::SECONDS - (hrtime(true) - $started) / 1e9);
    }

    /**
     * What Google said of a file that can come, asked now when the ticket does not have it.
     *
     * @return array{name: string, size: int|null, mime: string, width: int|null, height: int|null, error: string|null}
     */
    private function described(PickTicket $ticket, int $place, string $id): array
    {
        $file = $ticket->files[$place] ?? null;
        if ($file === null) {
            $said = $this->drive->describe(Cast::string($ticket->accessToken), [$place => $id], self::DESCRIBE_SECONDS);
            $this->keep($ticket, $said);
            $file = $said[$place];
        }
        if ($file['error'] !== null) {
            throw in_array($file['error'], MediaRejectedException::REASONS, true) && $file['error'] !== DriveFileRefusedException::FETCH_FAILED
                ? new MediaRejectedException($file['error'])
                : new DriveFileRefusedException($file['error']);
        }

        return $file;
    }

    /** The library file this place of the list became in this pick, while it is still in the library. */
    private function alreadyHere(PickTicket $ticket, int $place): ?string
    {
        $ulid = $ticket->imported[$place] ?? null;

        return $ulid !== null && Media::query()->where('ulid', $ulid)->exists() ? $ulid : null;
    }

    /**
     * Keeps what is known of these files, save for one Google could not be asked about.
     *
     * @param  array<int, array{name: string, size: int|null, mime: string, width: int|null, height: int|null, error: string|null}>  $said
     */
    private function keep(PickTicket $ticket, array $said): void
    {
        $this->tickets->describe($ticket, array_filter($said, static fn (array $file): bool => $file['error'] !== DriveFileRefusedException::FETCH_FAILED));
    }

    private function ticket(Request $request): ?PickTicket
    {
        // the files are in the Google account of the person who chose them
        $this->support->forbid();
        $ticket = $this->tickets->ofCode($request, self::sent($request, 'pick'));

        return $ticket !== null && $ticket->source === PictureSources::DRIVE ? $ticket : null;
    }

    /** A value of the body, never of the address: a pick code there would stay in logs and histories. */
    private static function sent(Request $request, string $name): mixed
    {
        return $request->request->all()[$name] ?? null;
    }

    /** The ticket whose files can be fetched, or the answer to a pick that has none; none either once the source is switched off. */
    private function ready(Request $request): PickTicket|JsonResponse
    {
        $ticket = $this->ticket($request);
        if ($ticket === null || ! $this->sources->driveReady()) {
            return self::expired();
        }

        return $ticket->state === PickState::Ready ? $ticket : self::standing($ticket, 409);
    }

    private static function standing(PickTicket $ticket, int $status = 200): JsonResponse
    {
        return response()->json([
            'state' => $ticket->state->value,
            ...($ticket->reason === null ? [] : ['reason' => $ticket->reason]),
            ...($ticket->chosen > 0 ? ['count' => $ticket->chosen] : []),
        ], $status);
    }

    /** «Busy» passes by itself, and says when to try again. */
    private static function refused(DriveFileRefusedException $e): JsonResponse
    {
        $busy = $e->reason === DriveFileRefusedException::BUSY;

        return response()->json(['message' => $e->userMessage(), 'reason' => $e->reason], $busy ? 429 : 422, $busy ? ['Retry-After' => (string) self::RETRY_AFTER] : []);
    }

    /** Status says it as any other state; what needs a pick says that there is none. */
    private static function expired(int $status = 410): JsonResponse
    {
        return response()->json(['state' => 'expired'], $status);
    }
}
