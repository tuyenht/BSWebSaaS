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
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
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
     * anyone else gets no name, as an unknown ulid does.
     */
    protected function peopleNamed(array $ids): Collection
    {
        $users = User::query()->whereIn('id', $ids)->get(['id', 'ulid', 'name']);
        $missing = array_diff($this->people, Cast::strings($users->pluck('ulid')->all()));
        if ($missing === []) {
            return $users;
        }
        $rowOf = fn (string $column): Builder => $this->filter()->rows()->whereColumn('site_activity.'.$column, 'users.id');

        return $users->concat(User::query()->whereIn('ulid', $missing)
            ->where(fn (Builder $w) => $w->whereExists($rowOf('actor_id'))->orWhereExists($rowOf('impersonator_id')))
            ->get(['id', 'ulid', 'name']));
    }
}
