<?php

namespace App\Modules\Media\Http\Controllers;

use App\Modules\Media\Actions\PresignMediaUpload;
use App\Modules\Media\Actions\RegisterMediaUpload;
use App\Modules\Media\Actions\UploadMedia;
use App\Modules\Media\Exceptions\MediaRejectedException;
use App\Modules\Media\Jobs\DeleteLargeMediaFolder;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Models\MediaFolder;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteDirectory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Direct-to-R2 upload endpoints for the DAM (P1). `presign` issues a short-lived R2 PUT URL; the
 * browser PUTs straight to R2 (no PHP upload limit / Livewire-temp / proxy); `register` validates +
 * records the row. `upload` is the local-disk fallback (dev) that proxies the file through Laravel.
 * All sit in the tenant admin group (auth + SetCurrentSite → RLS) and re-gate media.upload.
 *
 * These are a fetch()/JSON API for the Uppy island, so validation + domain errors are returned as
 * JSON 422 here — the app renders framework ValidationExceptions as JSON only for api/* (see
 * bootstrap/app.php), and a redirect-back would be meaningless to a fetch client. Only a refusal
 * (MediaRejectedException) is shown as it is, in the admin's language, with its `reason` key so a
 * screen may word it for itself; any other failure is logged
 * and answered with a plain "try again" (500) — a storage SDK's message can name buckets and paths.
 */
final class MediaUploadController
{
    private const string CONTACT_ICON = 'contact_icon';

    public function presign(Request $request, PresignMediaUpload $presign, CurrentSite $current, SiteDirectory $sites): JsonResponse
    {
        try {
            $request->validate([
                'filename' => ['required', 'string', 'max:255'],
                'mime' => ['required', 'string', 'max:100'],
                'size' => ['required', 'integer', 'min:1'],
                'replaces' => ['nullable', 'string', 'max:26'],
            ]);

            $result = $presign->handle(
                (string) $request->string('filename'),
                (string) $request->string('mime'),
                $request->integer('size'),
                $sites->nameOfCurrent($current),
                $this->replacedSize($request),
            );
        } catch (ValidationException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => $e->errors()], 422);
        } catch (MediaRejectedException $e) {
            return response()->json(['message' => $e->userMessage(), 'reason' => $e->reason], 422);
        } catch (RuntimeException $e) {
            return $this->unexpected($e);
        }

        return response()->json($result);
    }

    public function register(Request $request, RegisterMediaUpload $register): JsonResponse
    {
        try {
            $request->validate([
                'tempKey' => ['required', 'string', 'max:255'],
                'filename' => ['required', 'string', 'max:255'],
                'folder' => ['nullable', 'string', 'max:255'],
            ]);

            $media = $register->handle(
                (string) $request->string('tempKey'),
                (string) $request->string('filename'),
                $this->actorId(),
                mayRestore: $this->mayRestore(),
                folderId: $this->folderId($request),
            );
        } catch (ValidationException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => $e->errors()], 422);
        } catch (MediaRejectedException $e) {
            return response()->json(['message' => $e->userMessage(), 'reason' => $e->reason], 422);
        } catch (RuntimeException $e) {
            return $this->unexpected($e);
        }

        return response()->json(['ulid' => $media->ulid]);
    }

    /**
     * `purpose=contact_icon`: the file is to be a contact channel's icon, uploaded by the screen «Nút
     * liên hệ nổi», whose own right is asked too. Only then may an SVG come in (UploadMedia's check
     * decides); a file of another type goes the ordinary way. Any other purpose is refused.
     */
    public function upload(Request $request, UploadMedia $upload, CurrentSite $current, SiteDirectory $sites): JsonResponse
    {
        try {
            $request->validate(['purpose' => ['sometimes', 'string', 'in:'.self::CONTACT_ICON]]);
            $icon = $request->has('purpose');
            if ($icon) {
                Gate::authorize('settings.manage');
            }
            $sent = $request->file('file');
            $svgIcon = $icon && $sent instanceof UploadedFile && $sent->isValid() && ! isset(UploadMedia::MIME_EXT[(string) $sent->getMimeType()]);
            $request->validate([
                'file' => ['required', 'file', $svgIcon ? 'extensions:svg' : 'mimes:jpg,jpeg,png,webp,gif,pdf', 'max:'.UploadMedia::MAX_KB],
                'folder' => ['nullable', 'string', 'max:255'],
            ]);

            $file = $request->file('file');
            if (! $file instanceof UploadedFile) {
                return response()->json(['message' => __('media.err_file_invalid')], 422);
            }

            $media = $upload->handle($file, 'library', $this->actorId(), $this->mayRestore(), $this->folderId($request), svgIcon: $svgIcon);
        } catch (ValidationException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => $e->errors()], 422);
        } catch (MediaRejectedException $e) {
            return response()->json(['message' => $e->userMessage(), 'reason' => $e->reason], 422);
        } catch (RuntimeException $e) {
            return $this->unexpected($e);
        }

        return response()->json(['ulid' => $media->ulid]);
    }

    /** A failure the person uploading cannot act on: logged for the operator, a plain "try again" for them. */
    private function unexpected(RuntimeException $e): JsonResponse
    {
        report($e);

        return response()->json(['message' => __('media.err_unexpected')], 500);
    }

    /**
     * Re-uploading a file that sits in the Trash takes it back out, whoever uploaded or trashed it:
     * the media.delete.any right (media.delete.own may restore only what it trashed itself, which a
     * re-upload of the same bytes cannot tell).
     */
    private function mayRestore(): bool
    {
        return Gate::allows('media.delete.any');
    }

    /**
     * The folder the library was showing when the file was added (its slug, as the page names
     * folders): filing a file there is the media.upload right these endpoints already hold, as moving
     * files into a folder is. Looked up through the folder's site scope, so another site's slug finds
     * nothing; a folder gone meanwhile or being deleted in the background leaves the file unsorted.
     */
    private function folderId(Request $request): ?int
    {
        $slug = trim((string) $request->string('folder'));
        if ($slug === '') {
            return null;
        }
        $folder = MediaFolder::query()->where('slug', $slug)->first(['id']);
        if ($folder === null || DeleteLargeMediaFolder::pending(app(CurrentSite::class)->id(), $folder->id)) {
            return null;
        }

        return $folder->id;
    }

    /**
     * The size of the live file «Thay tệp» is uploading for (its ulid), read through the site scope:
     * another website's file, a trashed or an unknown one counts as none. It only decides the early
     * «out of room» answer; the replace itself checks the row and its rights again.
     */
    private function replacedSize(Request $request): int
    {
        $ulid = (string) $request->string('replaces');

        return Str::isUlid($ulid) ? Cast::int(Media::query()->where('ulid', $ulid)->value('size')) : 0;
    }

    private function actorId(): ?int
    {
        $id = Auth::id();

        return is_int($id) ? $id : null;
    }
}
