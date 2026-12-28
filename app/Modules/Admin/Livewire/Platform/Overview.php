<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Platform;

use App\Modules\Admin\Livewire\Concerns\ConsoleOnly;
use App\Modules\Admin\Support\Customers\CustomerPermissions;
use App\Modules\Admin\Support\Overview\PlatformOverview;
use App\Modules\Admin\Support\Sites\SitePermissions;
use App\Modules\Admin\Support\TenantMailer;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\BoundedRead;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * «Tổng quan», the console's first screen: how many customers and websites the platform has, how many
 * websites are new, and what needs a look. Read-only.
 *
 * For the platform's staff only, asked again on every later request (livewire/update skips the route's own
 * middleware order). A figure, a line and a button show only to staff who may open the screen it leads to,
 * by the permission that screen itself asks. A website near a limit shows to staff who may open the websites
 * or the customers, and leads to the one they may open. Two are for all of the staff: «Website mới», which
 * leads to none, and a system email that cannot send (only a platform admin gets its button, the others read
 * who sets it up).
 * Each part is read on its own: when one cannot be read the screen says so and keeps the rest.
 */
#[Layout('admin::layouts.platform')]
final class Overview extends Component
{
    use ConsoleOnly;

    /** «Thử lại» was pressed, for this request only. */
    private bool $retried = false;

    public function mount(): void
    {
        $this->member();
    }

    public function hydrate(): void
    {
        $this->member();
    }

    /** «Thử lại»: the render that follows reads every part again. */
    public function retry(): void
    {
        $this->member();
        $this->retried = true;
    }

    public function render(PlatformOverview $overview, TenantMailer $mailer): View
    {
        $member = $this->member();
        $canCustomers = app(CustomerPermissions::class)->canView($member);
        $canSites = app(SitePermissions::class)->canView($member);

        $customers = $canCustomers ? $this->read($overview->customers(...)) : null;
        $empty = $customers !== null && $customers['data'] !== null && $customers['data']['all'] === 0;
        $websites = $empty ? null : $this->read($overview->websites(...));
        $domains = $canSites && ! $empty ? $this->read($overview->domains(...)) : null;
        $near = ($canSites || $canCustomers) && ! $empty ? $this->read($overview->nearLimits(...)) : null;
        $mail = ! $empty ? $this->read(fn (): array => ['ready' => $mailer->canSendWith(null)]) : null;

        $failed = array_filter([$customers, $websites, $domains, $near, $mail], fn (?array $part): bool => $part !== null && ! $part['ok']) !== [];
        if ($this->retried && ! $failed) {
            // «Thử lại» is gone with the message it stood in: the focus goes to the screen's name
            $this->dispatch('overview-focus');
        }

        $view = view('admin::livewire.platform.overview', [
            'canSites' => $canSites,
            'canMail' => app(PlatformAccess::class)->isSuperAdmin($member),
            'empty' => $empty,
            'failed' => $failed,
            'customers' => $customers,
            'websites' => $websites,
            'domains' => $domains,
            'near' => $near,
            'mail' => $mail,
            'newSince' => $overview->newSince(),
        ]);
        $view->title(__('admin.dashboard'));

        return $view;
    }

    /**
     * One part, read under the console's time limit.
     *
     * @template T of array
     *
     * @param  Closure(): T  $read
     * @return array{ok: bool, data: T|null}
     */
    private function read(Closure $read): array
    {
        try {
            return ['ok' => true, 'data' => app(BoundedRead::class)->run($read)];
        } catch (QueryException $e) {
            if (! BoundedRead::timedOut($e)) {
                report($e);
            }

            return ['ok' => false, 'data' => null];
        }
    }

    /** The signed-in member of the platform's staff; anyone else is refused. */
    private function member(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User && app(PlatformAccess::class)->isOperator($user), 403);

        return $user;
    }
}
