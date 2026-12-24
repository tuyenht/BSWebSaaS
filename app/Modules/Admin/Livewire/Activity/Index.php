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
        $users = User::query()->whereIn('id', $ids)->get(['id', 'ulid', 'name']);
        $missing = array_diff($this->people, Cast::strings($users->pluck('ulid')->all()));
        if ($missing === []) {
            return $users;
        }
        $chosen = User::query()->whereIn('ulid', $missing)->get(['id', 'ulid', 'name']);
        $seen = $chosen->isEmpty() ? [] : $this->withRows('impersonator', $chosen) + $this->withRows('actor', $chosen);

        // an account with no name goes by what its rows here call it
        return $users->concat($chosen->whereIn('id', array_keys($seen))
            ->each(fn (User $user) => trim($user->name) === '' ? $user->name = $seen[$user->id] : null));
    }

    /**
     * Which of these people are named as $as (actor, impersonator) in a row this website may see, and what
     * that row calls them: one statement that stops at the first row of each.
     *
     * @param  Collection<int, User>  $people
     * @return array<int, string> person id → the row's label
     */
    private function withRows(string $as, Collection $people): array
    {
        $column = $as.'_id';
        $first = $people->map(fn (User $user): TableQuery => $this->filter()->rows(fn (TableQuery $stored) => $stored->where($column, $user->getKey()))
            ->where($column, $user->getKey())->limit(1)->select([$column, $as.'_label'])->toBase());
        $query = $first->shift();
        foreach ($first as $one) {
            $query?->unionAll($one);
        }

        $labels = [];
        foreach ($query?->get() ?? [] as $row) {
            $labels[Cast::int($row->{$column})] = Cast::string($row->{$as.'_label'});
        }

        return $labels;
    }
}
