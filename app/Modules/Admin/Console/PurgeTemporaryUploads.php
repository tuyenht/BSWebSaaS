<?php

declare(strict_types=1);

namespace App\Modules\Admin\Console;

use App\Modules\Shared\Support\Cast;
use Illuminate\Console\Command;
use Illuminate\Contracts\Filesystem\Filesystem;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;

/**
 * Empties Livewire's temporary uploads (config/livewire.php: their own local disk) of the files
 * stored more than a day ago, with the name/type notes Livewire keeps beside them. A screen reads
 * its file within the day (the redirect import's preview, then its import); Livewire itself only
 * clears old files when someone uploads again, so without this an endpoint nobody uses afterwards
 * would keep whatever was sent to it. Scheduled hourly (routes/console.php). A rerun is a no-op.
 */
final class PurgeTemporaryUploads extends Command
{
    /** How long a temporary upload is kept: Livewire's own cleanup uses the same day. */
    public const int KEEP_HOURS = 24;

    #[\Override]
    protected $signature = 'uploads:purge-temporary';

    #[\Override]
    protected $description = 'Delete the temporary uploads stored more than a day ago.';

    public function handle(): int
    {
        if (FileUploadConfiguration::isUsingS3()) {
            $this->warn('Temporary uploads are on S3: their bucket rule (livewire:configure-s3-upload-cleanup) clears them.');

            return self::SUCCESS;
        }

        $storage = FileUploadConfiguration::storage();
        if (! $storage instanceof Filesystem) {
            $this->error('The temporary upload disk could not be opened.');

            return self::FAILURE;
        }
        $before = now()->subHours(self::KEEP_HOURS)->getTimestamp();
        $deleted = 0;
        foreach ($storage->allFiles(Cast::string(FileUploadConfiguration::path())) as $path) {
            // a file removed meanwhile (the screen's own delete, Livewire's cleanup) is skipped
            if ($storage->exists($path) && $storage->lastModified($path) < $before && $storage->delete($path)) {
                $deleted++;
            }
        }

        $this->info("Deleted {$deleted} temporary upload file(s) stored over ".self::KEEP_HOURS.' hours ago.');

        return self::SUCCESS;
    }
}
