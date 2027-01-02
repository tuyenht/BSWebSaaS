<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\SiteExport;

/**
 * What one export may use: seconds of reading and writing (well under the job's own 300, so that the
 * upload and the last row still fit), bytes on the server's disk before packing (half a GiB: what is packed of them
 * must reach the private store in the seconds the job has left), and the space that must stay free there. `$folder` is where the files being written are kept; null: the system's temporary folder.
 *
 * Pictures stop joining a file once the run is `$pictureSeconds` old or the file holds `$pictureBytes`, well
 * before the limits that fail it: the next file goes on with them. One still on its way when the run is
 * `$lateSeconds` old is broken off, so that the file can still be packed. `$roomBytes` of each file are kept for its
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
        public int $lateSeconds = 160,
    ) {}

    /** The most bytes of pictures one file takes. */
    public function pictureRoom(): int
    {
        return $this->maxBytes - $this->roomBytes;
    }

    /**
     * Whether pictures of $bytes together, the largest of them $largest, may fit the files an export may be: a
     * file takes none after the one that fills it. False is certain; true may still prove wrong, by the time
     * they take.
     */
    public function mayHold(int $bytes, int $largest): bool
    {
        return $bytes <= $this->maxFiles * min($this->pictureRoom(), $this->pictureBytes + $largest);
    }

    /**
     * Whether the files an export has left may take the rest of a library, after $files of them. Each argument is
     * pictures and bytes: what all files so far took, what the last one took, what is left.
     *
     * A picture costs the time of asking for it and the time of its bytes. So the rest is judged too much only when
     * it is more than the files left take at this pace both by pictures and by bytes: many small ones after a few
     * large ones are not. The pace is the better of the last file's and of all so far. No may still prove wrong when
     * the store was slow for all of them and is quick later, or when the rest is only just too much.
     *
     * @param  array{int, int}  $done
     * @param  array{int, int}  $last
     * @param  array{int, int}  $rest
     */
    public function mayFinish(int $files, array $done, array $last, array $rest): bool
    {
        $left = $this->maxFiles - $files;

        return $rest[0] <= $left * max($last[0], $done[0] / max(1, $files))
            || $rest[1] <= $left * max($last[1], $done[1] / max(1, $files));
    }

    /** The folder every export has its own folder in. */
    public function root(): string
    {
        return ($this->folder ?? sys_get_temp_dir()).'/site-exports';
    }
}
