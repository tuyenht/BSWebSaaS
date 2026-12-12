<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Staff;

use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\VietnameseFold;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * The platform's own staff («Nhân sự vận hành»): every account holding a role of the platform team
 * (PermissionRegistry::PLATFORM_TEAM_ID), never a website's members. `users` and `model_has_roles` are
 * platform-wide tables (D6, no RLS), read with no tenant context.
 *
 * Found by name without accents or case (VietnameseFold) or by email as typed, anywhere in the text, in
 * name order (the id breaking a tie), a page after the last member seen (its ulid, never its id). The
 * staff are read from the platform team's rows of `model_has_roles` (its primary key leads with the
 * team), a few dozen accounts, before their names are matched: a short search never reads the website
 * members of `users`.
 */
final class StaffDirectory
{
    public const int SEARCH_MAX = 100;

    /**
     * The staff matching $search, after the staff member $after (a ulid; one that is no staff member
     * continues nothing). Nothing when $search has no letter, digit or email sign.
     *
     * @param  positive-int  $per
     * @return array{rows: list<User>, older: string|null}
     */
    public function matches(string $search, int $per, string $after = ''): array
    {
        $term = self::term($search);
        if ($term === '') {
            return ['rows' => [], 'older' => null];
        }
        $query = $this->filtered($term)->select(['users.id', 'users.ulid', 'users.name', 'users.email']);
        if ($after !== '') {
            $anchor = $this->staff()->where('users.ulid', $after)->first(['users.id', 'users.name']);
            if (! $anchor instanceof User) {
                return ['rows' => [], 'older' => null];
            }
            $query->whereRaw('(users.name, users.id) > (?, ?)', [$anchor->name, $anchor->id]);
        }
        $rows = $query->orderBy('users.name')->orderBy('users.id')->limit($per + 1)->get();
        $shown = array_values($rows->take($per)->all());
        $last = $shown === [] ? null : $shown[array_key_last($shown)];

        return ['rows' => $shown, 'older' => $rows->count() > $per && $last !== null ? $last->ulid : null];
    }

    /**
     * How many staff match $search, counted up to $cap + 1 at most (the console search's «100+»).
     *
     * @param  positive-int  $cap
     */
    public function matchCountUpTo(string $search, int $cap): int
    {
        $term = self::term($search);
        if ($term === '') {
            return 0;
        }
        $matches = $this->filtered($term)->toBase()->select('users.id')->limit($cap + 1);

        return Cast::int(DB::query()->fromSub($matches, 'm')->count());
    }

    /** What is looked for: at most SEARCH_MAX characters, '' when there is nothing to look for. */
    private static function term(string $search): string
    {
        $term = trim(mb_substr(trim($search), 0, self::SEARCH_MAX));

        return $term !== '' && mb_check_encoding($term, 'UTF-8') && preg_match('/[\p{L}\p{Nd}@._-]/u', $term) === 1 ? $term : '';
    }

    /**
     * @return Builder<User>
     */
    private function filtered(string $term): Builder
    {
        $folded = VietnameseFold::like(VietnameseFold::text($term));
        $literal = '%'.addcslashes(mb_strtolower($term), '\\%_').'%';

        return $this->staff()->where(fn (Builder $either): Builder => $either
            ->whereRaw(VietnameseFold::sql('users.name').' like ?', [$folded])
            ->orWhereRaw('lower(users.email) like ?', [$literal]));
    }

    /**
     * Every account holding a platform role.
     *
     * @return Builder<User>
     */
    private function staff(): Builder
    {
        return User::query()->whereIn('users.id', fn (QueryBuilder $m): QueryBuilder => $m->select('model_has_roles.model_id')
            ->from('model_has_roles')
            ->where('model_has_roles.site_id', PermissionRegistry::PLATFORM_TEAM_ID)
            ->where('model_has_roles.model_type', User::class));
    }
}
