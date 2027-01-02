<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\SiteExport;

use App\Modules\Admin\Support\Export\SpreadsheetText;
use Illuminate\Support\Facades\File;
use ZipArchive;

/**
 * One ZIP of an export while it is made. Every file of it is written to a folder of its own on disk
 * first, and the ZIP is packed from there once, at the end: ZipArchive::addFile keeps only the path until
 * close(), which reads one file at a time, so memory does not grow with the website (addFromString would
 * keep every text, and closing in batches would copy the whole archive again each time).
 *
 * Names inside the ZIP are made here from a slug: one path segment, letters, digits, `.`, `_` and `-`, at
 * most 160 bytes, never empty, never `..`, never one Windows cannot open, and never twice, capitals aside.
 *
 * Pictures go in as they are, since they are compressed already; texts and tables are compressed.
 *
 * The caller must call remove() in every case; what a killed worker left goes with clearLeftovers().
 */
final class SiteExportFile
{
    private const int NAME_BYTES = 160;

    private const int CHUNK_BYTES = 1_048_576;

    /** A picture on its way from the store, before it has its place. */
    private const string INCOMING = 'incoming';

    private readonly string $folder;

    private readonly float $startedAt;

    private int $bytes = 0;

    /** @var list<string> paths inside the ZIP; the file at place is `$folder/$n` */
    private array $names = [];

    /** @var array<int, true> places packed without compression */
    private array $stored = [];

    /** @var array<string, int> how often a path (lower case) was asked for */
    private array $taken = [];

    /** @var array<string, resource> */
    private array $tables = [];

    public function __construct(string $ulid, private readonly SiteExportLimits $limits)
    {
        $this->startedAt = microtime(true);
        $this->folder = $limits->root().'/'.$ulid;
        if (! is_dir($this->folder) && ! @mkdir($this->folder, 0700, true) && ! is_dir($this->folder)) {
            throw new SiteExportStopped(SiteExportStopped::STORAGE, 'The folder of the export cannot be made.');
        }
    }

    /** Between two batches: the time, the size and the server's disk, each still within its limit. */
    public function check(): void
    {
        if ($this->isOutOfTime()) {
            throw new SiteExportStopped(SiteExportStopped::TIME);
        }
        if ($this->bytes > $this->limits->maxBytes) {
            throw new SiteExportStopped(SiteExportStopped::SIZE);
        }
        $free = @disk_free_space($this->folder);
        if ($free === false || $free < $this->limits->freeBytes) {
            throw new SiteExportStopped(SiteExportStopped::DISK);
        }
    }

    /** The path a text named $slug gets in $directory (made of our own fixed words), kept for it alone. */
    public function name(string $directory, string $slug, string $extension): string
    {
        $path = $directory.'/'.self::segment($slug);
        $n = $this->taken[mb_strtolower($path)] ?? 0;
        do {
            $n++;
            $name = $n === 1 ? $path : $path.'-'.$n;
        } while ($n > 1 && isset($this->taken[mb_strtolower($name)]));
        $this->taken[mb_strtolower($path)] = $n;
        $this->taken[mb_strtolower($name)] ??= 1;

        return $name.'.'.$extension;
    }

    /** $text as one segment of a path that any computer can unpack. */
    public static function segment(string $text): string
    {
        $base = (string) preg_replace('/[^\p{L}\p{N}._-]+/u', '-', $text);
        $base = trim((string) preg_replace('/\.{2,}/', '.', $base), '.-');
        $base = rtrim(mb_strcut($base, 0, self::NAME_BYTES, 'UTF-8'), '.-');

        return $base === '' || preg_match('/\A(con|prn|aux|nul|com\d|lpt\d)(\.|\z)/i', $base) === 1 ? '_'.$base : $base;
    }

    /** Whether no further picture joins this file: the time or the bytes pictures may take are used up. */
    public function isFullOfPictures(): bool
    {
        return $this->seconds() >= $this->limits->pictureSeconds || $this->bytes >= $this->limits->pictureBytes;
    }

    /** What it holds so far, before packing. */
    public function bytes(): int
    {
        return $this->bytes;
    }

    /** Whether it took its pictures until the time for them was over, with room left for more. */
    public function ranOutOfTime(): bool
    {
        return $this->seconds() >= $this->limits->pictureSeconds && $this->bytes < $this->limits->pictureBytes;
    }

    /** Whether a picture of $bytes still fits, the room of the tables and the read-me kept. */
    public function hasRoomFor(int $bytes): bool
    {
        return $this->bytes + $bytes <= $this->limits->pictureRoom();
    }

    /** Whether the run is so old that no picture may still be on its way. */
    public function isLate(): bool
    {
        return $this->seconds() >= $this->limits->lateSeconds;
    }

    /** The seconds a picture asked for now may take on its way: until isLate(), and never none. */
    public function secondsForPicture(): float
    {
        return max(1.0, $this->limits->lateSeconds - $this->seconds());
    }

    /**
     * Copy a picture from the store to the disk, a piece at a time; keep() then gives it its place.
     *
     * @param  resource  $from
     * @return int|false|null its bytes; null when there is no room for it; false when it takes too long
     */
    public function receive($from): int|false|null
    {
        $out = @fopen($this->folder.'/'.self::INCOMING, 'wb');
        if ($out === false) {
            throw new SiteExportStopped(SiteExportStopped::STORAGE, 'A picture of the export cannot be written.');
        }
        $bytes = 0;
        try {
            // an empty piece ends it too: a stream cut off gives nothing more and may never say it ended
            while (! in_array($piece = @fread($from, self::CHUNK_BYTES), [false, ''], true)) {
                if ($this->isLate()) {
                    return false;
                }
                $bytes += strlen($piece);
                if (! $this->hasRoomFor($bytes)) {
                    return null;
                }
                if (@fwrite($out, $piece) !== strlen($piece)) {
                    throw new SiteExportStopped(SiteExportStopped::STORAGE, 'A picture of the export cannot be written.');
                }
            }
        } finally {
            fclose($out);
        }

        return $bytes;
    }

    /** The picture received last, of $bytes, goes into the archive as $name. */
    public function keep(string $name, int $bytes): void
    {
        $place = count($this->names);
        if (! @rename($this->folder.'/'.self::INCOMING, $this->folder.'/'.$place)) {
            throw new SiteExportStopped(SiteExportStopped::STORAGE, 'A picture of the export cannot be kept.');
        }
        $this->names[] = $name;
        $this->stored[$place] = true;
        $this->bytes += $bytes;
    }

    public function text(string $name, string $content): void
    {
        $written = @file_put_contents($this->folder.'/'.count($this->names), $content);
        if ($written !== strlen($content)) {
            throw new SiteExportStopped(SiteExportStopped::STORAGE, 'A file of the export cannot be written.');
        }
        $this->names[] = $name;
        $this->bytes += $written;
    }

    /**
     * One line of the table $name, which its first line opens.
     *
     * @param  list<string>  $cells
     */
    public function row(string $name, array $cells): void
    {
        if (! isset($this->tables[$name])) {
            $out = @fopen($this->folder.'/'.count($this->names), 'wb');
            if ($out === false) {
                throw new SiteExportStopped(SiteExportStopped::STORAGE, 'A table of the export cannot be written.');
            }
            $this->names[] = $name;
            $this->tables[$name] = $out;
            $opened = @fwrite($out, SpreadsheetText::BOM) === strlen(SpreadsheetText::BOM);
        }
        $before = (int) ftell($this->tables[$name]);
        // a table that breaks off would leave out content without a word
        if (! ($opened ?? true) || ! @SpreadsheetText::put($this->tables[$name], $cells)) {
            throw new SiteExportStopped(SiteExportStopped::STORAGE, 'A line of a table cannot be written.');
        }
        $this->bytes += (int) ftell($this->tables[$name]) - $before;
    }

    /** Pack everything written so far; the path of the ZIP on disk. */
    public function pack(): string
    {
        $this->check();
        foreach ($this->tables as $out) {
            fclose($out);
        }
        $this->tables = [];
        $path = $this->folder.'/export.zip';
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new SiteExportStopped(SiteExportStopped::STORAGE, 'The archive cannot be made.');
        }
        // 0: go on; anything else stops the packing, which then leaves no archive
        $zip->registerCancelCallback(fn (): int => $this->isOutOfTime() ? -1 : 0);
        foreach ($this->names as $n => $name) {
            if (! $zip->addFile($this->folder.'/'.$n, $name) || (isset($this->stored[$n]) && ! $zip->setCompressionIndex($n, ZipArchive::CM_STORE))) {
                throw new SiteExportStopped(SiteExportStopped::STORAGE, 'A file cannot be packed.');
            }
        }
        if (! @$zip->close()) {
            throw new SiteExportStopped($this->isOutOfTime() ? SiteExportStopped::TIME : SiteExportStopped::STORAGE, 'The archive cannot be packed.');
        }

        return $path;
    }

    /** Everything this export wrote on the server's disk goes. */
    public function remove(): void
    {
        foreach ($this->tables as $out) {
            fclose($out);
        }
        $this->tables = [];
        File::deleteDirectory($this->folder);
    }

    /** What exports before this one left when their worker was killed; only while no other export runs. */
    public static function clearLeftovers(SiteExportLimits $limits): void
    {
        File::deleteDirectory($limits->root());
    }

    /** What the export $ulid left when its own worker was killed. */
    public static function clear(string $ulid, SiteExportLimits $limits): void
    {
        File::deleteDirectory($limits->root().'/'.$ulid);
    }

    private function isOutOfTime(): bool
    {
        return $this->seconds() > $this->limits->seconds;
    }

    private function seconds(): float
    {
        return microtime(true) - $this->startedAt;
    }
}
