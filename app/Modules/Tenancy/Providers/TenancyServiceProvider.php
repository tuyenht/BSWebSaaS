<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Providers;

use App\Modules\Shared\Contracts\DomainProvisioner;
use App\Modules\Tenancy\Console\BackfillSitePlans;
use App\Modules\Tenancy\Console\ReconcileCounters;
use App\Modules\Tenancy\Console\ReconcileSiteCounts;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\OwnHosts;
use App\Modules\Tenancy\Context\PermalinkConfig;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Database\TrackedPostgresConnection;
use App\Modules\Tenancy\Database\TransactionsManager;
use App\Modules\Tenancy\Domains\AuthoritativeDnsLookup;
use App\Modules\Tenancy\Domains\CaddyOnDemandProvisioner;
use App\Modules\Tenancy\Domains\DnsDeadline;
use App\Modules\Tenancy\Domains\DnsLookup;
use App\Modules\Tenancy\Domains\DnsTransport;
use App\Modules\Tenancy\Domains\NetDnsTransport;
use App\Modules\Tenancy\Domains\SystemDnsLookup;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Entitlement\PlanWrites;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Tenancy\Services\SiteCounterBatch;
use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Events\ConnectionEvent;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use PDO;
use RuntimeException;
use Throwable;

final class TenancyServiceProvider extends ServiceProvider
{
    #[\Override]
    public function register(): void
    {
        // Every pgsql connection counts its failed statements, so Tenancy::enter can tell a site
        // transaction PostgreSQL aborted from a healthy one without a round trip on every request.
        // Boot-time configuration (one resolver per driver), not request state.
        Connection::resolverFor('pgsql', static function (PDO|Closure $pdo, string $database, string $prefix, array $config): TrackedPostgresConnection {
            /** @var array<string, mixed> $config */
            return new TrackedPostgresConnection($pdo, $database, $prefix, $config);
        });

        // One per process, as Laravel binds its own; each connection is given it when it is made.
        $this->app->singleton('db.transactions', static fn (): TransactionsManager => new TransactionsManager);

        // Scoped → Octane flushes it between operations (defense layer #3, with the
        // explicit FlushTenancyContext listener as backup).
        $this->app->scoped(CurrentSite::class);
        // Reads the site's host list at most once per request, so one request never shares it with the next.
        $this->app->scoped(OwnHosts::class);
        // Holds a bulk action's running-total changes until it ends: scoped, never kept past the operation.
        $this->app->scoped(SiteCounterBatch::class);

        // SiteLocale memoizes the per-site default for the request; scoped so the memo is
        // flushed between operations and never leaks a stale default across requests.
        $this->app->scoped(SiteLocale::class);

        // PermalinkConfig memoizes the per-site permalink pattern (e.g. pages flat vs nested);
        // scoped for the same reason — the memo must not leak across requests.
        $this->app->scoped(PermalinkConfig::class);

        // SiteTime memoizes the per-site display timezone; scoped so the memo never leaks a
        // stale zone across requests.
        $this->app->scoped(SiteTime::class);

        // Entitlement memoizes a site's module keys for the request (the admin nav and the page
        // both ask); scoped so the memo never outlives the request or the job.
        $this->app->scoped(Entitlement::class);

        // PlanWrites remembers what the plan lets a website write for the request, scoped for the same reason.
        $this->app->scoped(PlanWrites::class);

        // Public DNS, behind an interface so tests answer without the network. By default asked of
        // each domain's authoritative servers, so a verdict never rests on a resolver's cache;
        // `system` (the server's resolver) is the escape hatch. The time limit a domain check shares
        // between its lookups is scoped: it belongs to one request or job.
        $this->app->scoped(DnsDeadline::class);
        $this->app->bind(DnsTransport::class, NetDnsTransport::class);
        $this->app->bind(DnsLookup::class, static fn (Application $app): DnsLookup => config('tenancy.custom_domains.dns_mode') === 'system'
            ? new SystemDnsLookup
            : new AuthoritativeDnsLookup($app->make(DnsTransport::class), limit: $app->make(DnsDeadline::class)));

        // ADR-07: how a customer's domain gets its certificate stays swappable.
        $this->app->bind(DomainProvisioner::class, CaddyOnDemandProvisioner::class);
    }

    public function boot(): void
    {
        $this->warnWhenAdminCredentialsLoaded();

        // A settings row can own rows of the library's "in use" index (mediables, D3): a stable alias
        // in storage instead of the class name, like the content owners ('entry', 'taxonomy').
        Relation::morphMap(['site_setting' => SiteSetting::class]);

        if ($this->app->runningInConsole()) {
            $this->commands([ReconcileCounters::class, ReconcileSiteCounts::class, BackfillSitePlans::class]);
        }

        $this->writeSiteCountersAtCommit();

        if (config('tenancy.assert', 'strict') === 'off') {
            return;
        }

        // Per-query in-memory guard (no DB round-trip): whenever a site is resolved,
        // every query must run inside a transaction — otherwise SET LOCAL site_id is
        // not active and RLS would see an empty/stale GUC (failure scenario #1).
        // The current container, not $this->app: under Octane that is the base application, which
        // never holds the request's website, and the guard would always pass.
        DB::beforeExecuting(static function (string $query, array $bindings, Connection $connection): void {
            $current = Container::getInstance()->make(CurrentSite::class);

            if ($current->hasId() && $connection->transactionLevel() === 0) {
                throw new RuntimeException('Tenant query executed outside a transaction — SET LOCAL site_id is not active.');
            }
        });
    }

    /**
     * SiteCounterBatch follows the default connection's transactions and writes the running totals they
     * hold when the outermost one commits (`committing` fires before the database commit, in the same
     * transaction). If that write fails, the transaction is rolled back here before the error goes on:
     * Laravel's transaction() would otherwise leave the database transaction open (it only lowers its
     * own count), and the work must never be committed without its totals.
     */
    private function writeSiteCountersAtCommit(): void
    {
        Event::listen(TransactionBeginning::class, static function (TransactionBeginning $event): void {
            self::siteCounterBatch($event)?->began($event->connection->transactionLevel());
        });
        Event::listen(TransactionCommitted::class, static function (TransactionCommitted $event): void {
            self::siteCounterBatch($event)?->committed($event->connection->transactionLevel());
        });
        Event::listen(TransactionRolledBack::class, static function (TransactionRolledBack $event): void {
            self::siteCounterBatch($event)?->rolledBack($event->connection->transactionLevel());
        });
        Event::listen(TransactionCommitting::class, static function (TransactionCommitting $event): void {
            $batch = self::siteCounterBatch($event);
            if ($batch === null) {
                return;
            }
            try {
                $batch->committing();
            } catch (Throwable $e) {
                try {
                    $event->connection->rollBack(0);
                } catch (Throwable) {
                    // the connection is gone: the database dropped the transaction with it
                }

                throw $e;
            }
        });
    }

    /** The operation's SiteCounterBatch when it holds changes and $event is the default connection's. */
    private static function siteCounterBatch(ConnectionEvent $event): ?SiteCounterBatch
    {
        $app = Container::getInstance();
        if (! $app->resolved(SiteCounterBatch::class) || $event->connectionName !== DB::getDefaultConnection()) {
            return null;
        }
        $batch = $app->make(SiteCounterBatch::class);

        return $batch->hasPending() ? $batch : null;
    }

    /**
     * In production the superuser password belongs only to the one-off migrate container: code
     * running in the app, the queue or the scheduler must not be able to rewrite the audit log or
     * switch off row-level security. Logged, never thrown, so a misconfigured host keeps serving.
     */
    public function warnWhenAdminCredentialsLoaded(): void
    {
        if (! $this->app->isProduction() || config('tenancy.privileged_ops') === true) {
            return;
        }

        $password = config('database.connections.pgsql_admin.password');
        $url = config('database.connections.pgsql_admin.url');
        $urlPassword = is_string($url) && $url !== '' ? parse_url($url, PHP_URL_PASS) : null;

        if ((is_string($password) && $password !== '') || (is_string($urlPassword) && $urlPassword !== '')) {
            Log::critical('The superuser database password is loaded in a production app process; keep it only in the migrate service (docs/runbooks/prod-deploy.md).');
        }
    }
}
