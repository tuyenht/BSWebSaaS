<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\SiteExport;

/**
 * What one file of an export names and has not described yet: files of the library by id, each with the bytes its
 * line takes, and menus by ulid. Numbers only, so a website of any size fits. One object a run.
 */
final class SiteExportNamed
{
    /** @var array<int, int> media id => bytes of its line */
    private array $files = [];

    /** @var array<string, true> */
    private array $menus = [];

    public function file(int $id, int $bytes): void
    {
        $this->files[$id] = $bytes;
    }

    public function menu(string $ulid): void
    {
        $this->menus[$ulid] = true;
    }

    /** The file is described now: the bytes that were kept for it, 0 when nothing named it. */
    public function described(int $id): int
    {
        $bytes = $this->files[$id] ?? 0;
        unset($this->files[$id]);

        return $bytes;
    }

    /** The bytes the files named here still take. */
    public function bytes(): int
    {
        return array_sum($this->files);
    }

    /** @return list<int> */
    public function files(): array
    {
        return array_keys($this->files);
    }

    /** @return list<string> */
    public function menus(): array
    {
        return array_map(strval(...), array_keys($this->menus));
    }
}
