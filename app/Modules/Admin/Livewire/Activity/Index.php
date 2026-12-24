<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Activity;

use App\Modules\Admin\Livewire\Concerns\ShowsAuditLog;
use App\Modules\Admin\Support\AuditLogFilter;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\BoundedRead;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as TableQuery;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * «Nhật ký hoạt động» of a website: who did what on it and when, support work included (read only).
 *
 * The screen is the console log's (ShowsAuditLog) over AuditLogFilter::forSite(): the website is the
 * request's own, never a value of the browser, so there is no Website filter, column or detail, and
 * every read (the list, a row opened, a page's anchor, a support session, the people offered) sees
 * only this website's rows with the codes and details a website may read. The ulid of a row or a
 * person it may not see answers as an unknown one does.
 *
 * Whoever holds activity.view here may read it. A member without it gets the board's no-permission
 * card on the first render; every later request (a page, a filter, a row) asks again and is refused.
 */
#[Layout('admin::layouts.app')]
final class Index extends Component
{
    use ShowsAuditLog;

    /** The shared Livewire endpoint answers on the console too, where there is no website to read. */
    public function boot(): void
    {
        abort_unless(app(CurrentSite::class)->hasId(), 404);
    }

    /** Before any change or action of a later request runs: a permission taken away meanwhile ends it here. */
    public function hydrate(): void
    {
        abort_unless(AuditLogFilter::mayReadSite(auth()->user()), 403);
    }

    public function render(): View
    {
        if (! AuditLogFilter::mayReadSite(auth()->user())) {
            $view = view('admin::livewire.noperm', [
                'title' => $this->screenTitle(),
                'heading' => __('admin.activity.noperm_title'),
                'text' => __('admin.activity.noperm_text'),
                'icon' => 'ri-lock',
                'back' => false,
            ]);
            $view->title($this->screenTitle());

            return $view;
        }

        return $this->screen();
    }

    protected function filter(): AuditLogFilter
    {
        return AuditLogFilter::of($this->q, $this->groups, [], $this->people, $this->when, $this->from, $this->to, $this->support, $this->session, $this->sort)
            ->forSite(app(CurrentSite::class)->id());
    }

    /** Inside the transaction that carries the website's setting: the view shows nothing outside it. */
    protected function bounded(Closure $read): mixed
    {
        return app(BoundedRead::class)->within($read);
    }

    protected function onSite(): bool
    {
        return true;
    }

    protected function screenTitle(): string
    {
        return Cast::string(__('admin.activity.title'));
    }

    protected function exportUrl(): string
    {
        return route('admin.activity.export', $this->filter()->toQuery());
    }

    /**
     * A chosen person is named only when one of the rows this website may see is theirs: the ulid of
     * anyone else gets no name, as an unknown ulid does. Someone who is not on the rows already read is
     * looked for by the indexes on the person, one row each, never through the website's whole log.
     */
    protected function peopleNamed(array $ids): Collection
    {
        $users = User::query()->whereIn('id', $ids)->get(['id', 'ulid', 'name', 'email']);
        $missing = array_diff($this->people, Cast::strings($users->pluck('ulid')->all()));
        if ($missing === []) {
            return $users;
        }
        $chosen = User::query()->whereIn('ulid', $missing)->get(['id', 'ulid', 'name', 'email']);
        $seen = $chosen->isEmpty() ? [] : [...$this->withRows('actor_id', $chosen), ...$this->withRows('impersonator_id', $chosen)];

        return $users->concat($chosen->whereIn('id', $seen));
    }

    /** A member's rows show their email, as the members screen does; anyone else here is support staff, whose email stays with the platform. */
    protected function nameless(User $user): string
    {
        $member = DB::table('model_has_roles')->where('site_id', app(CurrentSite::class)->id())->where('model_type', $user->getMorphClass())->where('model_id', $user->getKey())->exists();

        return $member ? $user->email : Cast::string(__('admin.support.staff'));
    }

    /**
     * Which of these people are named in $column of a row this website may see: one statement that
     * stops at the first row of each.
     *
     * @param  Collection<int, User>  $people
     * @return list<int>
     */
    private function withRows(string $column, Collection $people): array
    {
        $first = $people->map(fn (User $user): TableQuery => $this->filter()->rows(fn (TableQuery $stored) => $stored->where($column, $user->getKey()))
            ->where($column, $user->getKey())->limit(1)->select([$column])->toBase());
        $query = $first->shift();
        foreach ($first as $one) {
            $query?->unionAll($one);
        }

        return array_values(array_map(Cast::int(...), $query?->pluck($column)->all() ?? []));
    }
}
