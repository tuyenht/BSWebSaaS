<?php

declare(strict_types=1);

namespace App\Modules\Import\Support;

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Redirects\RedirectBook;
use App\Modules\Cms\Routing\RedirectRules;
use App\Modules\Identity\Models\User;
use App\Modules\Import\Data\ImportedRedirect;
use App\Modules\Import\Models\ImportItem;
use App\Modules\Media\Models\Media;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteLocale;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\Gate;

/**
 * What was imported into the current website, a page of it at a time in the order it was first imported,
 * and what stands here now for each item: its page or post, that one's state and address, and whether the
 * old address still needs a redirect. Each page costs the same number of reads whatever it holds. Read
 * only, inside the website's context. Holds no state.
 *
 * @phpstan-type Item array{kind: string, locale: string, link: string, outcome: string, problem: string|null, entry: string|null, state: string|null, path: string|null, redirect: 'none'|'needed'|'there'}
 * @phpstan-type Standing array{ulid: string, state: string, path: string|null}
 */
final readonly class ImportedItems
{
    public const int PER_PAGE = 50;

    /** The most pages and posts moved() looks at in one go. */
    public const int MOVED = 500;

    public function __construct(private SiteLocale $locales, private RedirectBook $book, private SiteAddresses $addresses) {}

    /**
     * The items after the one numbered $after, and the number to go on from: null after the last item. The
     * number is the row's own id: it must not leave the server as it is. Ids are given before the import that
     * adds them commits, so an item of an import still running can turn up behind a number already passed;
     * read again from the start once the import has ended to be sure of all.
     *
     * Read along import_items_site_id_id_index, whatever other websites hold.
     *
     * @return array{items: list<Item>, numbers: list<int>, next: int|null} numbers: each item's own, for a
     *                                                                      caller that gives fewer than it got
     */
    public function page(?string $kind, ?string $outcome, ?string $locale, int $after): array
    {
        $found = ImportItem::query()
            ->when($kind !== null, static fn (Builder $items): Builder => $items->where('item_kind', $kind))
            ->when($outcome !== null, static fn (Builder $items): Builder => $items->where('status', $outcome))
            ->when($locale !== null, static fn (Builder $items): Builder => $items->where('locale', $locale))
            ->where('id', '>', $after)->orderBy('id')->limit(self::PER_PAGE + 1)
            ->get(['id', 'item_kind', 'locale', 'source_url', 'status', 'problem', 'entry_id']);
        $rows = $found->take(self::PER_PAGE);
        $here = $this->here($rows);
        $redirects = $this->redirects($rows, $here);

        $items = [];
        foreach ($rows as $row) {
            $stands = $here[$row->id] ?? null;
            $items[] = [
                'kind' => $row->item_kind,
                'locale' => $row->locale,
                'link' => $row->source_url,
                'outcome' => $row->status,
                'problem' => $row->problem,
                'entry' => $stands['ulid'] ?? null,
                'state' => $stands['state'] ?? null,
                'path' => ($stands['path'] ?? null) === null ? null : $this->opened($row->locale, $stands['path']),
                'redirect' => $redirects[$row->id] ?? 'none',
            ];
        }

        return ['items' => $items, 'numbers' => array_values($rows->modelKeys()), 'next' => $found->count() > self::PER_PAGE ? $rows->last()?->id : null];
    }

    /**
     * The redirects still `needed` among the next MOVED imported pages and posts after the one numbered $after:
     * from the old address of each one that came from $host to where it is live here. In the order of page(), but
     * first those of the language their old address is opened in. The number to go on from is like that of page(),
     * null after the last one; redirects refused each time never stand in its way.
     *
     * @return array{redirects: list<ImportedRedirect>, next: int|null}
     */
    public function moved(string $host, int $after): array
    {
        $found = ImportItem::query()->whereIn('item_kind', ['page', 'post'])->whereNotNull('entry_id')
            ->where('id', '>', $after)->orderBy('id')->limit(self::MOVED + 1)
            ->get(['id', 'item_kind', 'locale', 'source_url', 'entry_id']);
        $looked = $found->take(self::MOVED);
        $ours = [];
        $rows = $looked->filter(static function (ImportItem $row) use ($host, &$ours): bool {
            $name = explode('/', (string) preg_replace('~\Ahttps?://~i', '', $row->source_url), 2)[0];

            // each name is read once: that takes time for one in letters outside ASCII
            return $ours[$name] ??= SourceAddress::pathOn('https://'.$name.'/', [$host]) !== null;
        });
        $here = $this->here($rows);
        $states = $this->redirects($rows, $here);

        $redirects = ['own' => [], 'other' => []];
        foreach ($rows as $row) {
            if (($states[$row->id] ?? null) !== 'needed') {
                continue;
            }
            $redirect = $this->leading(self::oldAddress($row), $this->opened($row->locale, (string) ($here[$row->id]['path'] ?? null)), '301');
            // one old address with a page in two languages leads to the one of the language it is opened in
            $redirects[$redirect->locale === $row->locale ? 'own' : 'other'][] = $redirect;
        }

        return ['redirects' => [...$redirects['own'], ...$redirects['other']], 'next' => $found->count() > self::MOVED ? $looked->last()?->id : null];
    }

    /**
     * The redirect that takes a visitor who opens $from here to what opens at $to here, both without a host and with
     * their first «/».
     *
     * It is kept in the language $from is opened in, for under another one no visitor would ever meet it. One of
     * another language than the default leads to that language only: when $to is not of it, the redirect is given
     * under the default one, for ImportRedirects to refuse with the reason.
     */
    public function leading(string $from, string $to, string $code): ImportedRedirect
    {
        $default = $this->locales->default();
        $opened = $this->opensIn($from);

        return $opened === $default || $opened !== $this->opensIn($to)
            ? new ImportedRedirect($default, $from, $to, $code)
            // the server's file goes first, then the default language's code, before the storefront looks at the next one
            : new ImportedRedirect($opened, RedirectRules::withoutCode(RedirectRules::withoutEntryFile($from), $default, every: true), RedirectRules::withoutCode(RedirectRules::withoutEntryFile($to), $default, every: true), $code);
    }

    private function opensIn(string $address): string
    {
        $default = $this->locales->default();

        return $this->addresses->place($default, (string) $this->book->oldPath($address, $default, []))[0];
    }

    /**
     * How the items at these old addresses came out here, in each language: one read, whatever their number.
     *
     * @param  list<string>  $keys  SourceAddress keys
     * @return array<string, array<string, string>> key => language => outcome; an address never imported is left out
     */
    public function outcomes(string $kind, array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $rows = ImportItem::query()->where('item_kind', $kind)->whereIn('source_key', array_map(ImportLedger::bytes(...), $keys))
            ->orderBy('locale')->select(['locale', 'status'])->selectRaw("encode(source_key, 'hex') as key_hex")->toBase()->get();
        $outcomes = [];
        foreach ($rows as $row) {
            $outcomes[Cast::string($row->key_hex)][Cast::string($row->locale)] = Cast::string($row->status);
        }

        return $outcomes;
    }

    /**
     * What became of the pictures at these old addresses, for a member, the one written longest ago first: `here`
     * in the library, `trash` in its Trash, or `failed` at the last try. One never tried, one that came in from another
     * address and one deleted for good since are left out: they are to be brought in. Judged as
     * ImportImages judges them, so whoever may not see the library learns only that a picture was brought in.
     * One read, whatever their number.
     *
     * @param  list<string>  $keys  SourceAddress keys
     * @return array<string, 'here'|'trash'|'failed'> by key
     */
    public function pictures(User $person, array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $sees = Gate::forUser($person)->allows('viewAny', Media::class);
        $rows = ImportItem::query()
            ->leftJoin('media', static fn (JoinClause $join): JoinClause => $join->on('media.site_id', '=', 'import_items.site_id')->on('media.id', '=', 'import_items.media_id'))
            ->where('import_items.item_kind', 'media')->where('import_items.locale', '')
            ->whereIn('import_items.source_key', array_map(ImportLedger::bytes(...), $keys))->whereIn('import_items.status', ['created', 'failed'])
            ->orderBy('import_items.updated_at')->orderBy('import_items.id')
            ->select(['import_items.status', 'import_items.problem', 'media.ulid as file', 'media.deleted_at'])
            ->selectRaw("encode(import_items.source_key, 'hex') as key_hex")->toBase()->get();
        $found = [];
        foreach ($rows as $row) {
            $state = match (true) {
                $row->status === 'failed' => 'failed',
                ! $sees => 'here',
                $row->file === null => $row->problem === null ? null : 'failed',
                default => $row->deleted_at === null ? 'here' : 'trash',
            };
            if ($state !== null) {
                $found[Cast::string($row->key_hex)] = $state;
            }
        }

        return $found;
    }

    /**
     * The page or post each item is here now, in the item's own language, one in the Trash included. Its
     * state is `trash`, the status of the page or post, or `draft` while only this language of a published
     * one is not published.
     *
     * @param  Collection<int, ImportItem>  $rows
     * @return array<int, Standing> by item
     */
    private function here(Collection $rows): array
    {
        $ids = $rows->pluck('entry_id')->filter()->unique()->values()->all();
        if ($ids === []) {
            return [];
        }
        $entries = Entry::withTrashed()->whereIn('entries.id', $ids)
            ->leftJoin('entry_translations as text', static fn (JoinClause $join) => $join
                ->on('text.entry_id', '=', 'entries.id')->on('text.site_id', '=', 'entries.site_id'))
            ->leftJoin('routes', static fn (JoinClause $join) => $join
                ->on('routes.entry_id', '=', 'entries.id')->on('routes.site_id', '=', 'entries.site_id')->on('routes.locale', '=', 'text.locale'))
            ->toBase()->get(['entries.id', 'entries.ulid', 'entries.status', 'entries.deleted_at', 'text.locale', 'text.status as text_status', 'routes.path']);

        $found = [];
        $texts = [];
        foreach ($entries as $entry) {
            $id = Cast::int($entry->id);
            $found[$id] = $entry;
            $texts[$id][Cast::string($entry->locale)] = $entry;
        }

        $here = [];
        foreach ($rows as $row) {
            if ($row->entry_id === null || ! isset($found[$row->entry_id])) {
                continue;
            }
            $entry = $found[$row->entry_id];
            $text = $texts[$row->entry_id][$row->locale] ?? null;
            $status = Cast::string($entry->status);
            $here[$row->id] = [
                'ulid' => Cast::string($entry->ulid),
                'state' => match (true) {
                    $entry->deleted_at !== null => 'trash',
                    $status === 'published' && ($text === null || $text->text_status !== 'published') => 'draft',
                    default => $status,
                },
                'path' => $text === null ? null : Cast::stringOrNull($text->path),
            ];
        }

        return $here;
    }

    /**
     * `there`: a redirect in service starts from the old address. `needed`: the item is live here at
     * another address and nothing answers at the old one. Else `none`. The old address is where the storefront looks
     * when a visitor opens it here; a redirect that was itself imported is looked for in its own language.
     *
     * @param  Collection<int, ImportItem>  $rows
     * @param  array<int, Standing>  $here
     * @return array<int, 'none'|'needed'|'there'> by item
     */
    private function redirects(Collection $rows, array $here): array
    {
        $old = [];
        $new = [];
        foreach ($rows as $row) {
            if ($row->item_kind === 'media') {
                continue;
            }
            $language = $row->item_kind === 'redirect' ? $row->locale : $this->locales->default();
            $path = $this->book->oldPath(self::oldAddress($row), $language, []);
            if ($path !== null) {
                $old[$row->id] = $row->item_kind === 'redirect' ? [$language, $path] : $this->addresses->place($language, $path);
            }
            if (isset($here[$row->id]['path'])) {
                $new[$row->id] = [$row->locale, $here[$row->id]['path']];
            }
        }
        $held = $this->addresses->redirected(array_values($old));
        $live = $this->addresses->live([...array_values($old), ...array_values($new)]);

        $redirects = [];
        foreach ($old as $id => $place) {
            $key = SiteAddresses::key(...$place);
            $redirects[$id] = match (true) {
                isset($held[$key]) => 'there',
                isset($new[$id], $live[SiteAddresses::key(...$new[$id])]) && ! isset($live[$key]) => 'needed',
                default => 'none',
            };
        }

        return $redirects;
    }

    /** The address on the old website without its host. */
    private static function oldAddress(ImportItem $row): string
    {
        return '/'.ltrim((string) preg_replace('~\Ahttps?://[^/?#]*~i', '', $row->source_url), '/');
    }

    /** The path a visitor opens: every language but the default one stands in front of its own. */
    private function opened(string $locale, string $path): string
    {
        return $locale === $this->locales->default() ? $path : '/'.$locale.($path === '/' ? '' : $path);
    }
}
