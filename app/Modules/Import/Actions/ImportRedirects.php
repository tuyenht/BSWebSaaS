<?php

declare(strict_types=1);

namespace App\Modules\Import\Actions;

use App\Modules\Cms\Models\Redirect;
use App\Modules\Cms\Redirects\RedirectBook;
use App\Modules\Cms\Redirects\RedirectImport;
use App\Modules\Identity\Models\User;
use App\Modules\Import\Data\ImportBatch;
use App\Modules\Import\Data\ImportedRedirect;
use App\Modules\Import\Data\ImportItemResult;
use App\Modules\Import\Data\ImportReport;
use App\Modules\Import\Enums\ImportOutcome;
use App\Modules\Import\Enums\ImportProblem;
use App\Modules\Import\Models\ImportItem;
use App\Modules\Import\Support\ImportContext;
use App\Modules\Import\Support\ImportLedger;
use App\Modules\Import\Support\ImportRuns;
use App\Modules\Import\Support\SiteAddresses;
use App\Modules\Import\Support\SourceAddress;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Context\SiteResolver;
use App\Modules\Tenancy\Exceptions\SiteNotActive;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Adds the old website's addresses to website $siteId's redirects, for a member who may change its
 * settings (settings.manage): up to RedirectImport::MAX_ROWS of them, through the checks of «Nhập chuyển
 * hướng từ tệp» (RedirectImport), in the one transaction that class works in. An old address is known by
 * its place on the old website and its language (import_items, kind `redirect`), so running the list
 * again skips what it already added, and says when the new address or the kind differs from last time,
 * or when the redirect was deleted here; a redirect here is never changed, nor made again. A row that is
 * refused is kept as failed with its reason and tried again next time, except one whose addresses,
 * language or kind cannot be read, which has no row. A trial is the same work rolled back.
 *
 * A new address must be on this website: a redirect to another one is made on the «Chuyển hướng» screen
 * only, whatever the website's switch says, because the list comes from outside. A lasting redirect
 * (301), which browsers remember, must lead to a page that is live now; a temporary one (302) may wait
 * for its page. An old address that is told apart by its query is refused, since a redirect knows the
 * path only, one that is a live page here is left out as not needed (the page would answer first), and
 * one the storefront opens as another language's («/en/about» in the default language) is refused.
 *
 * Two lists for one website run one after the other (RedirectImport::takeTurn, before anything is read).
 *
 * Refused as a whole as ImportEntryDrafts is. A database or programming fault undoes the whole list
 * (nothing of it is kept) and is logged without its addresses. When the batch's `stopAt` has passed the
 * list is not begun at all, and once begun it is finished. Every row not added has one ImportProblem
 * beside its sentence. Call it outside any website context. Holds no state.
 */
final readonly class ImportRedirects
{
    /** A language code as the import_items column can hold it. */
    private const string LOCALE = '/\A(?=.{2,12}\z)[a-z]{2,3}(?:[-_][a-z0-9]{2,8})*\z/';

    public function __construct(
        private ImportContext $context,
        private ImportRuns $runs,
        private ImportLedger $ledger,
        private RedirectImport $redirects,
        private RedirectBook $book,
        private SiteAddresses $addresses,
        private SiteLocale $locales,
        private SiteResolver $sites,
    ) {}

    /**
     * @param  ImportBatch<ImportedRedirect>  $batch
     *
     * @throws ValidationException
     * @throws SiteNotActive
     * @throws AuthorizationException
     */
    public function handle(int $siteId, ImportBatch $batch, User $actor): ImportReport
    {
        $authorize = static function () use ($actor): void {
            if (! Gate::forUser($actor)->allows('manage', Redirect::class)) {
                throw new AuthorizationException((string) __('import.redirects_forbidden'));
            }
        };
        $run = $this->runs->start($siteId, $batch, RedirectImport::MAX_ROWS, $actor, $authorize);

        if ($batch->timeIsUp()) {
            return $this->runs->finish($siteId, $run, $actor, self::all($batch, ImportOutcome::NotReached, (string) __('import.not_reached'), ImportProblem::NotReached), $batch->connection);
        }

        try {
            $results = $this->context->asMember($siteId, $actor, function () use ($siteId, $batch, $run, $authorize): array {
                $authorize();

                return $this->bring($siteId, $batch, $run?->id);
            }, keep: $run !== null);
        } catch (SiteNotActive) {
            $results = self::all($batch, ImportOutcome::NotReached, (string) __('import.website_closed'), ImportProblem::WebsiteClosed);
        } catch (AuthorizationException $refused) {
            $results = self::all($batch, ImportOutcome::Failed, $refused->getMessage(), ImportProblem::Forbidden);
        } catch (Throwable $e) {
            $lost = $this->context->fault($e, ['site_id' => $siteId, 'run' => $run?->ulid]);
            $results = self::all($batch, ImportOutcome::Failed, (string) __($lost ? 'import.connection_lost' : 'import.fault'), $lost ? ImportProblem::ConnectionLost : ImportProblem::Fault);
        }
        if ($run === null) {
            $results = array_map(static fn (ImportItemResult $result): ImportItemResult => $result->undone(), $results);
        }

        return $this->runs->finish($siteId, $run, $actor, $results, $batch->connection);
    }

    /**
     * The whole list, inside the website's context: which addresses were imported before, which rows this
     * website does not need or cannot take, then the rest through RedirectImport, then what came of each.
     *
     * @param  ImportBatch<ImportedRedirect>  $batch
     * @return list<ImportItemResult>
     */
    private function bring(int $siteId, ImportBatch $batch, ?int $runId): array
    {
        $this->redirects->takeTurn();
        $host = (string) SourceAddress::host($batch->sourceHost);
        $hosts = $this->sites->verifiedHostsFor($siteId);
        /** @var array<int, ImportItemResult> $results */
        $results = [];
        $wanted = $first = $again = [];
        foreach ($batch->items as $index => $item) {
            $locale = $item->locale === '' ? $this->locales->default() : strtolower($item->locale);
            $address = self::address($item, $host, $hosts);
            $unread = match (true) {
                trim($item->from) === '' => [ImportProblem::FieldsInvalid, 'admin.rd.err_from_empty'],
                $address === null || ! SourceAddress::readable($item->to) || strlen($item->to) > SourceAddress::MAX_LENGTH => [ImportProblem::FieldsInvalid, 'import.address_unreadable'],
                ! in_array($item->code, ['', '301', '302'], true) => [ImportProblem::FieldsInvalid, 'import.redirect_kind'],
                preg_match(self::LOCALE, $locale) !== 1 => [ImportProblem::LanguageOff, 'entries.change_err_locale_disabled'],
                default => null,
            };
            if ($unread !== null) {
                $results[$index] = new ImportItemResult($index + 1, $item->from, ImportOutcome::Failed, (string) __($unread[1]), code: $unread[0]);

                continue;
            }
            $key = $locale.' '.$address->key;
            if (isset($first[$key])) {
                // named twice in the list: the first one stands
                $again[$index] = $first[$key];

                continue;
            }
            $first[$key] = $index;
            $wanted[$index] = ['locale' => $locale, 'address' => $address];
        }

        $rows = $this->ledger->claim('redirect', $runId, $wanted);
        $gone = $this->gone($rows, $hosts);
        $unfit = $this->unfit($batch, array_filter($wanted, static fn (int $index): bool => $rows[$index]->status !== 'created', ARRAY_FILTER_USE_KEY), $hosts);
        $settled = $lines = $claimed = [];
        foreach ($rows as $index => $row) {
            $item = $batch->items[$index];
            if ($row->status === 'created') {
                [$code, $problem] = $gone[$index] ?? self::left(ImportLedger::sameText($row, self::textHash($item)));
                $settled[] = ['id' => $row->id, 'status' => 'created', 'problem' => $problem];
                $results[$index] = new ImportItemResult($index + 1, $item->from, ImportOutcome::Skipped, $problem, $row->ulid, code: $code);

                continue;
            }
            if (isset($unfit[$index])) {
                [$outcome, $problem, $code] = $unfit[$index];
                $settled[] = ['id' => $row->id, 'status' => $outcome === ImportOutcome::Skipped ? 'skipped' : 'failed', 'problem' => $problem, 'address' => $wanted[$index]['address']];
                // a trial's row is undone with it
                $results[$index] = new ImportItemResult($index + 1, $item->from, $outcome, $problem, $runId === null ? null : $row->ulid, code: $code);

                continue;
            }
            $claimed[$index] = $row;
            $lines[$index] = ['line' => $index + 1, 'cells' => [$wanted[$index]['locale'], $item->from, $item->to, $item->code]];
        }
        ksort($lines);

        $written = $this->redirects->run(array_values($lines), $hosts, external: false, write: true);
        foreach ($claimed as $index => $row) {
            $item = $batch->items[$index];
            $problem = $written['problems'][$index + 1] ?? null;
            $address = $wanted[$index]['address'];
            $settled[] = $problem === null
                ? ['id' => $row->id, 'status' => 'created', 'problem' => null, 'hash' => self::textHash($item), 'address' => $address]
                : ['id' => $row->id, 'status' => 'failed', 'problem' => $problem, 'address' => $address];
            $results[$index] = new ImportItemResult($index + 1, $item->from,
                $problem === null ? ImportOutcome::Created : ImportOutcome::Failed, $problem, $row->ulid, code: match (true) {
                    $problem === null => null,
                    ! $this->locales->isEnabled($wanted[$index]['locale']) => ImportProblem::LanguageOff,
                    default => ImportProblem::FieldsInvalid,
                });
        }
        $this->ledger->settle($runId, $settled);
        foreach ($again as $index => $stands) {
            if ($results[$stands]->outcome === ImportOutcome::Failed) {
                // nothing came of the first one, so this row is not one imported before
                $results[$index] = new ImportItemResult($index + 1, $batch->items[$index]->from, ImportOutcome::Failed,
                    (string) __('import.repeat_of_refused', ['line' => $stands + 1]), code: ImportProblem::FieldsInvalid);

                continue;
            }
            // what was said of the address itself holds for its second row too
            [$code, $problem] = isset($gone[$stands]) || ($unfit[$stands][0] ?? null) === ImportOutcome::Skipped
                ? [$results[$stands]->code, $results[$stands]->problem]
                : self::left(self::textHash($batch->items[$stands]) === self::textHash($batch->items[$index]));
            $results[$index] = new ImportItemResult($index + 1, $batch->items[$index]->from, ImportOutcome::Skipped, $problem, code: $code);
        }
        ksort($results);

        return array_values($results);
    }

    /**
     * What is to be said of the rows imported before whose redirect is no longer in service here, read
     * in one go: a page that is live at the old address now (a page that moves there takes the redirect
     * away) makes it not needed, else it is no longer here. Each is looked for at the address it was
     * imported from, as its row keeps it.
     *
     * @param  array<int, ImportItem>  $rows
     * @param  list<string>  $hosts  this website's own names
     * @return array<int, array{0: ImportProblem, 1: string}>
     */
    private function gone(array $rows, array $hosts): array
    {
        $places = [];
        foreach ($rows as $index => $row) {
            if ($row->status === 'created') {
                $path = '/'.ltrim((string) preg_replace('~\Ahttps?://[^/?#]*~i', '', $row->source_url), '/');
                $places[$index] = [$row->locale, $this->book->oldPath($path, $row->locale, $hosts) ?? $path];
            }
        }
        $held = $this->addresses->redirected(array_values($places));
        $pages = array_map(
            fn (array $place): array => $this->addresses->place(...$place),
            array_filter($places, static fn (array $place): bool => ! isset($held[SiteAddresses::key(...$place)])),
        );
        $live = $this->addresses->live(array_values($pages));

        return array_map(static fn (array $page): array => isset($live[SiteAddresses::key(...$page)])
            ? [ImportProblem::AlreadyHere, (string) __('import.redirect_not_needed')]
            : [ImportProblem::DraftDeleted, (string) __('import.redirect_deleted')], $pages);
    }

    /**
     * What is to be said of the new rows whose addresses do not fit this website's live pages, all pages
     * read in one go: an old address told apart by its query, one the storefront opens as another
     * language's, one that is a live page here, a lasting redirect to where no page is live. Everything
     * else about a row is RedirectImport's to say.
     *
     * @param  ImportBatch<ImportedRedirect>  $batch
     * @param  array<int, array{locale: string, address: SourceAddress}>  $new
     * @param  list<string>  $hosts  this website's own names
     * @return array<int, array{0: ImportOutcome, 1: string, 2: ImportProblem}>
     */
    private function unfit(ImportBatch $batch, array $new, array $hosts): array
    {
        $unfit = $from = $to = [];
        foreach ($new as $index => ['locale' => $locale, 'address' => $address]) {
            if ($address->hasQuery) {
                $unfit[$index] = [ImportOutcome::Failed, (string) __('import.address_query'), ImportProblem::FieldsInvalid];
            } elseif ($this->locales->isEnabled($locale)) {
                $item = $batch->items[$index];
                $old = $this->book->oldPath($item->from, $locale, $hosts);
                $leads = $this->book->oldPath($item->to, $locale, $hosts);
                if ($old !== null && $this->addresses->place($locale, $old) !== [$locale, $old]) {
                    $unfit[$index] = [ImportOutcome::Failed, (string) __('import.address_prefixed'), ImportProblem::FieldsInvalid];

                    continue;
                }
                if ($old !== null) {
                    $from[$index] = $this->addresses->place($locale, $old);
                }
                if ($leads !== null && $leads !== $old && $item->code !== '302') {
                    $to[$index] = $this->addresses->place($locale, $leads);
                }
            }
        }
        $live = $this->addresses->live([...array_values($from), ...array_values($to)]);
        foreach ($to as $index => $place) {
            if (! isset($live[SiteAddresses::key(...$place)])) {
                $unfit[$index] = [ImportOutcome::Failed, (string) __('import.target_not_live'), ImportProblem::FieldsInvalid];
            }
        }
        foreach ($from as $index => $place) {
            if (isset($live[SiteAddresses::key(...$place)])) {
                $unfit[$index] = [ImportOutcome::Skipped, (string) __('import.redirect_not_needed'), ImportProblem::AlreadyHere];
            }
        }

        return $unfit;
    }

    /**
     * The old address on the old website: as given when it names a host (one of this website's own names
     * may stand without https://), else a path of the source host.
     *
     * @param  list<string>  $hosts  this website's own names
     */
    private static function address(ImportedRedirect $item, string $host, array $hosts): ?SourceAddress
    {
        $from = trim($item->from);
        $named = SourceAddress::host(explode('/', $from, 2)[0]);

        return SourceAddress::of(match (true) {
            preg_match('~\Ahttps?://~i', $from) === 1 => $from,
            str_starts_with($from, '//') => 'https:'.$from,
            $named !== null && in_array($named, array_map(SourceAddress::host(...), $hosts), true) => 'https://'.$from,
            default => 'https://'.$host.'/'.ltrim($from, '/'),
        });
    }

    /**
     * Why a redirect imported before was left alone.
     *
     * @return array{0: ImportProblem, 1: string}
     */
    private static function left(bool $same): array
    {
        return $same
            ? [ImportProblem::AlreadyHere, (string) __('import.already_here')]
            : [ImportProblem::SourceChanged, (string) __('import.redirect_changed')];
    }

    /** What a redirect leads to, compared at the next import: SHA-256 (hex) of the new address and the kind. */
    private static function textHash(ImportedRedirect $item): string
    {
        return hash('sha256', trim($item->to)."\0".($item->code === '302' ? '302' : '301'));
    }

    /**
     * @param  ImportBatch<ImportedRedirect>  $batch
     * @return list<ImportItemResult>
     */
    private static function all(ImportBatch $batch, ImportOutcome $outcome, string $problem, ImportProblem $code): array
    {
        $results = [];
        foreach ($batch->items as $index => $item) {
            $results[] = new ImportItemResult($index + 1, $item->from, $outcome, $problem, code: $code);
        }

        return $results;
    }
}
