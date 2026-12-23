<?php

declare(strict_types=1);

namespace App\Modules\Import\Actions;

use App\Modules\Cms\Models\Redirect;
use App\Modules\Cms\Redirects\RedirectImport;
use App\Modules\Identity\Models\User;
use App\Modules\Import\Data\ImportBatch;
use App\Modules\Import\Data\ImportedRedirect;
use App\Modules\Import\Data\ImportItemResult;
use App\Modules\Import\Data\ImportReport;
use App\Modules\Import\Enums\ImportOutcome;
use App\Modules\Import\Support\ImportContext;
use App\Modules\Import\Support\ImportLedger;
use App\Modules\Import\Support\ImportRuns;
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
 * again skips what it already added, and says when the new address or the kind differs from last time;
 * a redirect here is never changed. A row that is refused is kept as failed with its reason and tried
 * again next time. A trial is the same work rolled back.
 *
 * A new address must be on this website: a redirect to another one is made on the «Chuyển hướng» screen
 * only, whatever the website's switch says, because the list comes from outside.
 *
 * Refused as a whole as ImportEntryDrafts is. A database or programming fault undoes the whole list
 * (nothing of it is kept) and is logged without its addresses. Call it outside any website context.
 * Holds no state.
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

        try {
            $results = $this->context->asMember($siteId, $actor, function () use ($siteId, $batch, $run, $authorize): array {
                $authorize();

                return $this->bring($siteId, $batch, $run?->id);
            }, keep: $run !== null);
        } catch (SiteNotActive) {
            $results = self::all($batch, ImportOutcome::NotReached, (string) __('import.not_reached'));
        } catch (AuthorizationException $refused) {
            $results = self::all($batch, ImportOutcome::Failed, $refused->getMessage());
        } catch (Throwable $e) {
            $lost = $this->context->fault($e, ['site_id' => $siteId, 'run' => $run?->ulid]);
            $results = self::all($batch, ImportOutcome::Failed, (string) __($lost ? 'import.connection_lost' : 'import.fault'));
        }
        if ($run === null) {
            $results = array_map(static fn (ImportItemResult $result): ImportItemResult => $result->undone(), $results);
        }

        return $this->runs->finish($siteId, $run, $actor, $results);
    }

    /**
     * The whole list, inside the website's context: which addresses were imported before, then the rest
     * through RedirectImport, then what came of each.
     *
     * @param  ImportBatch<ImportedRedirect>  $batch
     * @return list<ImportItemResult>
     */
    private function bring(int $siteId, ImportBatch $batch, ?int $runId): array
    {
        $host = (string) SourceAddress::host($batch->sourceHost);
        /** @var array<int, ImportItemResult> $results */
        $results = [];
        $wanted = $first = [];
        foreach ($batch->items as $index => $item) {
            $locale = $item->locale === '' ? $this->locales->default() : strtolower($item->locale);
            $address = self::address($item, $host);
            $problem = match (true) {
                trim($item->from) === '' => (string) __('admin.rd.err_from_empty'),
                $address === null || ! SourceAddress::readable($item->to.$item->code) || strlen($item->to) > SourceAddress::MAX_LENGTH => (string) __('import.address_unreadable'),
                preg_match(self::LOCALE, $locale) !== 1 => (string) __('entries.change_err_locale_disabled'),
                default => null,
            };
            if ($problem !== null) {
                $results[$index] = new ImportItemResult($index + 1, $item->from, ImportOutcome::Failed, $problem);

                continue;
            }
            $key = $locale.' '.$address->key;
            if (isset($first[$key])) {
                // named twice in the list: the first one stands
                $results[$index] = new ImportItemResult($index + 1, $item->from, ImportOutcome::Skipped,
                    self::left(self::textHash($batch->items[$first[$key]]) === self::textHash($item)));

                continue;
            }
            $first[$key] = $index;
            $wanted[$index] = ['locale' => $locale, 'address' => $address];
        }

        $settled = $lines = $claimed = [];
        foreach ($this->ledger->claim('redirect', $runId, $wanted) as $index => $row) {
            $item = $batch->items[$index];
            if ($row->status === 'created') {
                $problem = self::left(ImportLedger::sameText($row, self::textHash($item)));
                $settled[] = ['id' => $row->id, 'status' => 'created', 'problem' => $problem];
                $results[$index] = new ImportItemResult($index + 1, $item->from, ImportOutcome::Skipped, $problem, $row->ulid);

                continue;
            }
            $claimed[$index] = $row;
            $lines[$index] = ['line' => $index + 1, 'cells' => [$wanted[$index]['locale'], $item->from, $item->to, $item->code]];
        }
        ksort($lines);

        $written = $this->redirects->run(array_values($lines), $this->sites->verifiedHostsFor($siteId), external: false, write: true);
        foreach ($claimed as $index => $row) {
            $item = $batch->items[$index];
            $problem = $written['problems'][$index + 1] ?? null;
            $address = $wanted[$index]['address'];
            $settled[] = $problem === null
                ? ['id' => $row->id, 'status' => 'created', 'problem' => null, 'hash' => self::textHash($item), 'address' => $address]
                : ['id' => $row->id, 'status' => 'failed', 'problem' => $problem, 'address' => $address];
            $results[$index] = new ImportItemResult($index + 1, $item->from,
                $problem === null ? ImportOutcome::Created : ImportOutcome::Failed, $problem, $row->ulid);
        }
        $this->ledger->settle($runId, $settled);
        ksort($results);

        return array_values($results);
    }

    /** The old address on the old website: as given when it names a host, else a path of the source host. */
    private static function address(ImportedRedirect $item, string $host): ?SourceAddress
    {
        $from = trim($item->from);

        return SourceAddress::of(match (true) {
            preg_match('~\Ahttps?://~i', $from) === 1 => $from,
            str_starts_with($from, '//') => 'https:'.$from,
            default => 'https://'.$host.'/'.ltrim($from, '/'),
        });
    }

    /** Why a redirect imported before was left alone. */
    private static function left(bool $same): string
    {
        return (string) __($same ? 'import.already_here' : 'import.redirect_changed');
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
    private static function all(ImportBatch $batch, ImportOutcome $outcome, string $problem): array
    {
        $results = [];
        foreach ($batch->items as $index => $item) {
            $results[] = new ImportItemResult($index + 1, $item->from, $outcome, $problem);
        }

        return $results;
    }
}
