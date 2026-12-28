<?php

declare(strict_types=1);

namespace App\Modules\Import\Support;

use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Identity\Models\User;
use App\Modules\Import\Exceptions\ImportFault;
use App\Modules\Import\Exceptions\ImportTeamMismatch;
use App\Modules\Import\Exceptions\TrialFinished;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Exceptions\SiteNotActive;
use ArrayObject;
use Closure;
use Illuminate\Contracts\Database\LostConnectionDetector;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;
use Throwable;

/**
 * How an import goes into the website it writes to: one short transaction in the website's context per
 * step (Tenancy::enter), never one around a batch. Each step finds the website open now (a paused,
 * closed or archived one is SiteNotActive) and reads the member's rights and the website's languages
 * again: what this process remembers of platform roles, category limits and languages is dropped first.
 * The rights are read in this website's permission team only, and the member is given back without
 * them. A trial's step runs the same work and is rolled back. Holds no state.
 */
final readonly class ImportContext
{
    public function __construct(
        private Tenancy $tenancy,
        private CurrentSite $site,
        private Entitlement $entitlement,
        private PlatformAccess $platform,
        private CategoryScopes $scopes,
        private SiteLocale $locales,
        private LostConnectionDetector $lost,
    ) {}

    /**
     * Run $work for $actor on the website, kept only when $keep.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $work
     * @return TReturn
     *
     * @throws ImportTeamMismatch
     * @throws SiteNotActive
     * @throws Throwable whatever $work throws
     */
    public function asMember(int $siteId, User $actor, Closure $work, bool $keep = true): mixed
    {
        /** @var ArrayObject<int, TReturn> $done */
        $done = new ArrayObject;
        try {
            $this->write($siteId, function () use ($siteId, $actor, $work, $keep, $done): void {
                $team = app(PermissionRegistrar::class)->getPermissionsTeamId();
                if ($team !== $siteId) {
                    throw new ImportTeamMismatch($siteId, $team);
                }
                if (! $this->entitlement->siteIsActive()) {
                    throw new SiteNotActive($this->entitlement->siteStatus() ?? 'unknown');
                }
                $this->platform->forgetMemo();
                $this->scopes->forget();
                $this->locales->forget();
                $actor->unsetRelation('roles')->unsetRelation('permissions');
                $done[0] = $work();
                if (! $keep) {
                    throw new TrialFinished;
                }
            });
        } catch (TrialFinished) {
            // rolled back: only the answer is left
        } finally {
            // the caller's User object does not keep this website's roles
            $actor->unsetRelation('roles')->unsetRelation('permissions');
        }

        return $done[0] ?? throw new LogicException('A step of an import must answer something.');
    }

    /**
     * Run $work in the website's context and make sure it was kept: Tenancy::enter answers normally even
     * when the database had to undo the whole step (a failed statement something swallowed), and an
     * import must not report as written what is not there.
     *
     * @param  Closure(): void  $work
     */
    public function write(int $siteId, Closure $work): void
    {
        if ($this->site->hasId() || DB::connection()->transactionLevel() > 0) {
            throw new LogicException('An import opens the website itself, one transaction per step: call it outside any website context and transaction.');
        }
        /** @var ArrayObject<int, true> $kept */
        $kept = new ArrayObject;
        $this->tenancy->enter($siteId, function () use ($work, $kept): void {
            DB::afterCommit(static function () use ($kept): void {
                $kept[0] = true;
            });
            $work();
        });
        if (count($kept) === 0) {
            throw new RuntimeException('The database undid this step of the import.');
        }
    }

    /**
     * Log a fault without the page's text. True when the database connection itself dropped, so that
     * nothing more can be written now.
     *
     * @param  array<string, int|string|null>  $about
     */
    public function fault(Throwable $e, array $about): bool
    {
        report(new ImportFault($e, $about));

        return ImportFault::lostConnection($e, $this->lost->causedByLostConnection(...));
    }
}
