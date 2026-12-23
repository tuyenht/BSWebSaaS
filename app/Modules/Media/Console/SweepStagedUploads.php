<?php

declare(strict_types=1);

namespace App\Modules\Media\Console;

use App\Modules\Media\Support\MediaKey;
use Illuminate\Console\Command;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use LogicException;

/**
 * Deletes the uploads that were sent to the staging folder and never became a library file: a browser
 * closed on the way, a file that was refused, a link preview nobody inserted. The storage takes a
 * file of any size on an address handed out for an upload (its size is checked when the file is
 * registered), so what is left there goes within hours, not with the bucket's own one-day rule
 * (media:set-incoming-lifecycle), which stays as the second net.
 *
 * Only files under `_incoming/` are listed, and only those older than GRACE_SECONDS go: an upload can
 * be registered for 5 minutes and a link preview inserted for 30, so nothing older is waited for.
 * The folder holds no library file and no row names one, whichever website it was meant for; no
 * website's data is read. The listing is lazy (the bucket pages it). A file that could not be
 * deleted is counted in the log and tried again by the next run. A key with an empty segment (`//`,
 * no longer handed out) cannot be named through the disk, so it is left to the one-day rule. Scheduled hourly.
 */
final class SweepStagedUploads extends Command
{
    /** Longer than any staged file can still be used (the claims in PresignMediaUpload and ExternalImageFetcher). */
    public const int GRACE_SECONDS = 3600;

    #[\Override]
    protected $signature = 'media:sweep-staged';

    #[\Override]
    protected $description = 'Delete the staged uploads that never became a library file, once over an hour old';

    public function handle(): int
    {
        MediaKey::assertConfigured();
        $disk = Storage::disk(MediaKey::disk());
        if (! $disk instanceof FilesystemAdapter) {
            throw new LogicException('Media storage must be a Flysystem-backed disk to list the staged uploads.');
        }

        $before = now()->getTimestamp() - self::GRACE_SECONDS;
        $deleted = 0;
        $kept = 0;
        foreach ($disk->getDriver()->listContents(MediaKey::STAGING_SEGMENT.'/', true) as $item) {
            if (! $item->isFile() || str_contains($item->path(), '//') || ($item->lastModified() ?? $disk->lastModified($item->path())) > $before) {
                continue;
            }
            $disk->delete($item->path()) ? $deleted++ : $kept++;
        }

        $this->info("Deleted {$deleted} staged upload(s) nobody finished.");
        if ($kept > 0) {
            Log::warning('media:sweep-staged could not delete some staged uploads; the next run tries again.', ['count' => $kept]);
            $this->error("{$kept} staged upload(s) could not be deleted.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
