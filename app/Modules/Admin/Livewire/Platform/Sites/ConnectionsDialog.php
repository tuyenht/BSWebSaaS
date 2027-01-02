<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Platform\Sites;

use App\Modules\Admin\Livewire\Concerns\ConsoleOnly;
use App\Modules\Admin\Support\AdminPlane;
use App\Modules\Admin\Support\Sites\SitePermissions;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Contracts\WebsiteConnections;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\TenantContextMismatch;
use App\Modules\Tenancy\Models\Site;
use Carbon\CarbonImmutable;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

/**
 * «Kết nối Claude Code (MCP)» (design 04): the outside applications connected to the website of the page, and
 * stopping one of them after a question. The page opens it with $dispatch('open-site-connections'); it shows its
 * loading face at once and reads the list then, never before.
 *
 *  - Whoever may open the page sees the list. ask() and stop() check platform.sites.manage again, and answer no
 *    support session, which acts as somebody else.
 *  - The website is the one the page was drawn for, never one the browser names. A connection is named by its
 *    ulid and looked for in that website only (WebsiteConnections).
 *  - What is shown is kept as words in the rows, so a question or a way back reads nothing again.
 *
 * @phpstan-import-type ListedConnection from WebsiteConnections
 */
final class ConnectionsDialog extends Component
{
    use ConsoleOnly;

    /** Sent to the page once the number it shows may have changed. */
    public const string CHANGED = 'platform-site-connections-changed';

    #[Locked]
    public string $siteUlid = '';

    #[Locked]
    public string $siteName = '';

    /** loading · ready · failed */
    #[Locked]
    public string $list = 'loading';

    /** @var list<array{ulid: string, app: string, who: string, made: string, scopes: string, last: string, open: bool, works: bool}> */
    #[Locked]
    public array $rows = [];

    /** How many connections the website has, listed or not. */
    #[Locked]
    public int $total = 0;

    /** The connection the question is about; '' while the list shows. */
    #[Locked]
    public string $asking = '';

    /** The last try to stop it failed. */
    #[Locked]
    public bool $failed = false;

    public bool $isOpen = false;

    public function boot(): void
    {
        // the console's box only: a website's host never answers it, whoever is signed in there
        abort_unless(AdminPlane::isPlatform(), 404);
        abort_unless(app(SitePermissions::class)->canView(auth()->user()), 403);
    }

    public function mount(string $ulid, string $name): void
    {
        $this->siteUlid = $ulid;
        $this->siteName = $name;
    }

    /** Opens the dialog on the list, read now; «Thử lại» reads it once more. */
    public function open(): void
    {
        $again = $this->list === 'failed';
        $this->reset('asking', 'failed');
        $this->isOpen = true;
        $this->read();
        if ($again) {
            $this->focus('ws-mc-close');   // «Thử lại» was hidden while the list was read
        }
    }

    /** The question before the connection $ulid is stopped. */
    public function ask(string $ulid): void
    {
        $this->staff();
        $this->reset('asking', 'failed');
        if ($this->row($ulid) === null) {
            $this->tellAndRead('admin.psites.mc_already');

            return;
        }
        $this->asking = $ulid;
        $this->focus('ws-mc-back');
    }

    public function back(): void
    {
        $asked = $this->asking;
        $this->reset('asking', 'failed');
        $this->focus('ws-mc-stop-'.$asked);
    }

    public function stop(): void
    {
        $staff = $this->staff();
        $row = $this->row($this->asking);
        if ($row === null) {
            return;   // a second press of the button: the first one answered
        }

        $this->failed = false;
        $other = null;
        try {
            if (! app(WebsiteConnections::class)->stop($this->siteId(), $row['ulid'], $staff->id)) {
                $other = 'admin.psites.mc_already';
            }
        } catch (TenantContextMismatch $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);
            // what follows the commit may fail once the connection is stopped: only the tables know
            if ($this->stillOpen($row['ulid'])) {
                $this->failed = true;
                $this->focus('ws-mc-ok');   // the button could not hold it while the stop ran

                return;
            }
            $other = 'admin.psites.mc_is_stopped';
        }

        $this->asking = '';
        $this->dispatch(self::CHANGED);
        if ($other !== null) {
            $this->tellAndRead($other);

            return;
        }

        // the row stays where it is, so the person sees what became of it
        $this->rows = array_map(static fn (array $one): array => $one['ulid'] === $row['ulid']
            ? [...$one, 'open' => false, 'works' => false, 'last' => Cast::string(__('admin.psites.mc_just_stopped'))]
            : $one, $this->rows);
        $this->dispatch('bs-toast', text: Cast::string(__('admin.psites.mc_done', ['who' => $row['who']])));
        $this->focus('ws-mc-'.$row['ulid']);
    }

    /** The browser closed the dialog: the next opening starts from its loading face, not from what stood here. */
    public function dismissed(): void
    {
        $this->reset('list', 'rows', 'total', 'asking', 'failed', 'isOpen');
    }

    public function render(): View
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return view('admin::livewire.platform.sites.connections-dialog', [
            'lock' => app(SitePermissions::class)->viewOnlyNotes($user)['lock'],
            'asked' => $this->row($this->asking),
        ]);
    }

    private function read(): void
    {
        $this->reset('rows', 'total');
        try {
            $found = app(WebsiteConnections::class)->listOf($this->siteId());
        } catch (TenantContextMismatch $e) {
            throw $e;   // nothing may go on after it
        } catch (Throwable $e) {
            report($e);
            $this->list = 'failed';

            return;
        }
        $this->rows = array_map($this->shown(...), $found['rows']);
        $this->total = $found['total'];
        $this->list = 'ready';
    }

    /** Whether the connection still has its rights after a failed try; taken to be so when that cannot be read. */
    private function stillOpen(string $ulid): bool
    {
        try {
            return app(WebsiteConnections::class)->isOpen($this->siteId(), $ulid);
        } catch (TenantContextMismatch $e) {
            throw $e;
        } catch (Throwable) {
            return true;
        }
    }

    /** Not stopped by this press, or not known to be: says the sentence $key and shows how things stand. */
    private function tellAndRead(string $key): void
    {
        $this->dispatch('bs-toast', text: Cast::string(__($key)));
        $this->read();
        $this->focus('ws-mc-close');
    }

    /**
     * One connection in the words of the list.
     *
     * @param  ListedConnection  $row
     * @return array{ulid: string, app: string, who: string, made: string, scopes: string, last: string, open: bool, works: bool}
     */
    private function shown(array $row): array
    {
        return [
            'ulid' => $row['ulid'],
            'app' => $row['app'] ?? Cast::string(__('admin.psites.mc_app_unnamed')),
            'who' => $row['by'] ?? Cast::string(__('admin.psites.mc_who_gone')),
            'made' => $this->at($row['created_at']),
            'scopes' => implode(' · ', array_map(static fn (string $scope): string => Cast::string(__('mcp.scope.'.$scope.'.name')), $row['scopes'])),
            'last' => Cast::string(match (true) {
                ! $row['open'] && $row['stopped_at'] !== null => $row['stopped_by'] === null
                    ? __('admin.psites.mc_stopped_at', ['at' => $this->at($row['stopped_at'])])
                    : __('admin.psites.mc_stopped_by', ['at' => $this->at($row['stopped_at']), 'name' => $row['stopped_by']]),
                $row['used_at'] !== null => __('admin.psites.mc_used', ['at' => $this->at($row['used_at'])]),
                default => __('admin.psites.mc_never_used'),
            }),
            'open' => $row['open'],
            'works' => $row['works'],
        ];
    }

    /** A time already in the website's time zone, as the reader's language writes it. */
    private function at(?CarbonImmutable $time): string
    {
        return $time?->settings(['locale' => app()->getLocale()])->isoFormat('L LT') ?? '—';
    }

    /**
     * The listed connection $ulid, while it is not stopped.
     *
     * @return array{ulid: string, app: string, who: string, made: string, scopes: string, last: string, open: bool, works: bool}|null
     */
    private function row(string $ulid): ?array
    {
        foreach ($this->rows as $row) {
            if ($row['ulid'] === $ulid && $row['open']) {
                return $row;
            }
        }

        return null;
    }

    private function siteId(): int
    {
        return Cast::int(Site::query()->where('ulid', $this->siteUlid)->firstOrFail(['id'])->getKey());
    }

    /** Moves the focus once the new face is drawn: what held it is gone with the old one. */
    private function focus(string $id): void
    {
        $this->js('setTimeout(() => document.getElementById('.json_encode($id, JSON_THROW_ON_ERROR).')?.focus(), 60)');
    }

    /** The staff member acting: may change websites, and is nobody else's stand-in. */
    private function staff(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User && app(SitePermissions::class)->canManage($user), 403);
        abort_if(app(SupportSession::class)->active(), 403);

        return $user;
    }
}
