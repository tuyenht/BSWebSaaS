<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\SiteExport;

/**
 * What one export may use: seconds of reading and writing (well under the job's own 300, so that the
 * upload and the last row still fit), bytes on the server's disk before packing (half a GiB: what is packed of them
 * must reach the private store in the seconds the job has left), and the space that must stay free there. `$folder` is where the files being written are kept; null: the system's temporary folder.
 *
 * Pictures stop joining a file once the run is `$pictureSeconds` old or the file holds `$pictureBytes`, well
 * before the limits that fail it: the next file goes on with them. `$roomBytes` of each file are kept for its
 * tables and read-me. `$maxFiles` is the most files one export may be.
 */
final readonly class SiteExportLimits
{
    public function __construct(
        public int $seconds = 200,
        public int $maxBytes = 536_870_912,
        public int $freeBytes = 3_221_225_472,
        public ?string $folder = null,
        public int $pictureSeconds = 120,
        public int $pictureBytes = 419_430_400,
        public int $roomBytes = 1_048_576,
        public int $maxFiles = 60,
    ) {}

    /** The folder every export has its own folder in. */
    public function root(): string
    {
        return ($this->folder ?? sys_get_temp_dir()).'/site-exports';
    }
}
