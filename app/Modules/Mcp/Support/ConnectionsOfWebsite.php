<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Support;

use App\Modules\Identity\Models\User;
use App\Modules\Mcp\Actions\StopConnection;
use App\Modules\Mcp\Enums\StopReason;
use App\Modules\Mcp\Models\McpGrant;
use App\Modules\Shared\Contracts\WebsiteConnections;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Context\Tenancy;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * One website's connections as the platform's page of that website counts, lists and stops them.
 *
 * A connection is open while neither its own row nor its application is stopped: a password change, or leaving
 * the staff, ends the application and leaves the website's row as it was. Such a row has no time of its own, so
 * the application's last change says when: once registered, an application changes only by being stopped.
 * The number says how many are in use: open, and with a token that still works (WorkingApplications), as the
 * account screen counts. One without is listed and can be stopped all the same: it may be allowed again.
 */
final readonly class ConnectionsOfWebsite implements WebsiteConnections
{
    private const string OPEN = '(mcp_grants.revoked_at is null and not oauth_clients.revoked)';

    /** Read beside withWorking(). */
    private const string WORKS = '('.self::OPEN.' and working.client_id is not null)';

    public function __construct(private Tenancy $tenancy, private SiteTime $time, private StopConnection $stop) {}

    #[\Override]
    public function openCount(int $siteId): ?int
    {
        $found = $this->tenancy->enter($siteId, fn (): ?object => $this->withWorking()->toBase()
            ->selectRaw('count(*) as total, count(*) filter (where '.self::WORKS.') as in_use')->first());
        if (Cast::int($found->total ?? 0) === 0 && config('mcp.connections.enabled') !== true) {
            return null;
        }

        return Cast::int($found->in_use ?? 0);
    }

    #[\Override]
    public function listOf(int $siteId): array
    {
        return $this->tenancy->enter($siteId, function (): array {
            $grants = $this->withWorking()
                ->select(['mcp_grants.id', 'mcp_grants.ulid', 'mcp_grants.user_id', 'mcp_grants.scopes', 'mcp_grants.created_at', 'mcp_grants.last_used_at', 'mcp_grants.revoked_by_id', 'oauth_clients.name as application'])
                ->selectRaw(self::OPEN.' as is_open, '.self::WORKS.' as works, coalesce(mcp_grants.revoked_at, oauth_clients.updated_at) as stopped_at, count(*) over () as total')
                ->withCasts(['is_open' => 'boolean', 'works' => 'boolean', 'stopped_at' => 'datetime'])
                ->orderByRaw(self::OPEN.' desc')
                ->orderByRaw('case when '.self::OPEN.' then mcp_grants.created_at else coalesce(mcp_grants.revoked_at, oauth_clients.updated_at) end desc nulls last')
                ->orderByDesc('mcp_grants.id')
                ->limit(self::LISTED)->get();
            $people = [];
            foreach ($grants as $grant) {
                array_push($people, $grant->user_id, $grant->revoked_by_id);
            }
            $names = $this->names(array_values(array_unique(array_filter($people))));

            $rows = [];
            foreach ($grants as $grant) {
                $open = $grant->getAttribute('is_open') === true;
                $stoppedAt = $grant->getAttribute('stopped_at');
                $rows[] = [
                    'ulid' => $grant->ulid,
                    'app' => ApplicationName::shown(Cast::string($grant->getAttribute('application'))),
                    'by' => $names[$grant->user_id] ?? null,
                    'scopes' => array_map(static fn (string $scope): string => Str::after($scope, 'mcp:'), $grant->scopes),
                    'created_at' => $this->time->forDisplay($grant->created_at),
                    'used_at' => $this->time->forDisplay($grant->last_used_at),
                    'open' => $open,
                    'works' => $grant->getAttribute('works') === true,
                    'stopped_at' => ! $open && $stoppedAt instanceof DateTimeInterface ? $this->time->forDisplay($stoppedAt) : null,
                    'stopped_by' => $grant->revoked_by_id === null ? null : $names[$grant->revoked_by_id] ?? null,
                ];
            }

            return ['rows' => $rows, 'total' => Cast::int($grants->first()?->getAttribute('total'))];
        });
    }

    #[\Override]
    public function stop(int $siteId, string $ulid, int $byUserId): bool
    {
        return $this->tenancy->enter($siteId, function () use ($ulid, $byUserId): bool {
            $grant = McpGrant::query()->where('ulid', Str::upper($ulid))->first(['id']);

            return $grant !== null && $this->stop->handle($grant->id, User::query()->findOrFail($byUserId), StopReason::Console);
        });
    }

    #[\Override]
    public function isOpen(int $siteId, string $ulid): bool
    {
        return $this->tenancy->enter($siteId, fn (): bool => $this->all()
            ->where('mcp_grants.ulid', Str::upper($ulid))->whereRaw(self::OPEN)->exists());
    }

    /**
     * The website's connections, each beside its application.
     *
     * @return Builder<McpGrant>
     */
    private function all(): Builder
    {
        return McpGrant::query()->join('oauth_clients', 'oauth_clients.id', '=', 'mcp_grants.oauth_client_id');
    }

    /**
     * all(), each beside a token its application can still work with, if there is one.
     *
     * @return Builder<McpGrant>
     */
    private function withWorking(): Builder
    {
        $token = WorkingApplications::tokens()->select('client_id')->whereColumn('client_id', 'oauth_clients.id')->limit(1);

        return $this->all()->leftJoinLateral($token->toBase(), 'working');
    }

    /**
     * The people's names; an account that has none is named by its masked address.
     *
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    private function names(array $ids): array
    {
        $names = [];
        foreach (User::query()->select(['id', 'name', 'email'])->findMany($ids) as $person) {
            $name = trim($person->name);
            $names[$person->id] = $name === '' ? MaskedEmail::of($person->email) : $name;
        }

        return $names;
    }
}
