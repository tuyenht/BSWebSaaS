<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Redirects;

use App\Modules\Cms\Models\Redirect;

/**
 * The current site's redirects in service, as old address → new address per language, read in
 * batches: a check of many rows at once (the file import) asks this instead of the database once per
 * row and once per step of a chain. An address it has not read yet is read from the database when it
 * is asked for, so an answer is never a guess. A row written meanwhile is added (put), so the later
 * rows are checked against it. Read through the Redirect model: the site scope, RLS and the trash
 * scope apply as to every other check.
 */
final class RedirectLookup
{
    /** How many addresses one read asks for. */
    private const int CHUNK = 500;

    /** @var array<string, array<string, string|null>> language → old address → new address (null: none) */
    private array $known = [];

    /** The new address of the redirect in service from $from, or null when there is none. */
    public function next(string $locale, string $from): ?string
    {
        if (! $this->has($locale, $from)) {
            $this->load($locale, [$from]);
        }

        return $this->known[$locale][$from] ?? null;
    }

    public function has(string $locale, string $from): bool
    {
        return array_key_exists($from, $this->known[$locale] ?? []);
    }

    /**
     * Read the addresses not read yet, a chunk per query.
     *
     * @param  list<string>  $froms
     */
    public function load(string $locale, array $froms): void
    {
        $want = array_values(array_unique(array_filter($froms, fn (string $from): bool => ! $this->has($locale, $from))));
        foreach (array_chunk($want, self::CHUNK) as $chunk) {
            foreach ($chunk as $from) {
                $this->known[$locale][$from] = null;
            }
            $found = Redirect::query()->where('locale', $locale)->whereIn('from_path', $chunk)->get(['from_path', 'to_path']);
            foreach ($found as $row) {
                $this->known[$locale][$row->from_path] = $row->to_path;
            }
        }
    }

    public function put(string $locale, string $from, string $to): void
    {
        $this->known[$locale][$from] = $to;
    }
}
