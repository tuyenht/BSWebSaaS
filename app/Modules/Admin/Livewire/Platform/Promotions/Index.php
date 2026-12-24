<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Platform\Promotions;

use App\Modules\Admin\Livewire\Concerns\ConsoleOnly;
use App\Modules\Billing\Support\BillingAccess;
use App\Modules\Billing\Support\PromotionBoard;
use App\Modules\Billing\Support\PromotionDesk;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\BoundedRead;
use Illuminate\Database\QueryException;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * «Khuyến mại» (board «Chương trình và mã khuyến mại» 1a–1d), the platform console's list of its own
 * promotions: tabs with their counts, a search by name or code, the uses and the budget of each. Pages go by
 * keyset, forward from the cursor the server gave and back through the ones passed. Reads only: PromotionBoard
 * and PromotionDesk refuse whoever does not manage billing, and such a member sees one sentence here.
 */
#[Layout('admin::layouts.platform')]
final class Index extends Component
{
    use ConsoleOnly;

    public const array TABS = [PromotionBoard::ALL, PromotionBoard::RUNNING, PromotionBoard::PENDING, PromotionBoard::ENDED];

    public const int SEARCH_MAX = 100;

    #[Url(except: 'all')]
    public string $tab = PromotionBoard::ALL;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    /** @var list<string> the cursor of each page passed so far */
    #[Locked]
    public array $trail = [];

    #[Locked]
    public ?string $next = null;

    #[Locked]
    public string $toast = '';

    #[Locked]
    public int $toastSeq = 0;

    public function boot(): void
    {
        abort_unless(auth()->user() instanceof User, 403);
    }

    public function mount(): void
    {
        $handed = session('promotions.toast');
        if (is_string($handed)) {
            $this->toast = $handed;
            $this->toastSeq++;
        }
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['tab', 'search'], true)) {
            $this->trail = [];
        }
    }

    public function setTab(string $tab): void
    {
        $this->operator();
        if (in_array($tab, self::TABS, true)) {
            $this->tab = $tab;
            $this->trail = [];
        }
    }

    public function nextPage(): void
    {
        $this->operator();
        if ($this->next !== null) {
            $this->trail[] = $this->next;
        }
    }

    public function previousPage(): void
    {
        $this->operator();
        array_pop($this->trail);
    }

    public function clearSearch(): void
    {
        $this->operator();
        $this->search = '';
        $this->trail = [];
    }

    public function dismissToast(?int $seq = null): void
    {
        if ($seq === null || $seq === $this->toastSeq) {
            $this->toast = '';
        }
    }

    public function render(): View
    {
        $user = auth()->user();
        $may = $user instanceof User && app(BillingAccess::class)->allows($user);
        $this->search = mb_substr($this->search, 0, self::SEARCH_MAX);
        $this->tab = in_array($this->tab, self::TABS, true) ? $this->tab : PromotionBoard::ALL;

        $counts = array_fill_keys(self::TABS, 0);
        $page = ['rows' => [], 'next' => null];
        $items = [];
        $failed = false;
        if ($may) {
            try {
                [$counts, $page, $items] = app(BoundedRead::class)->run(fn (): array => [
                    app(PromotionBoard::class)->counts($user),
                    app(PromotionBoard::class)->page($user, $this->tab, $this->search, $this->trail === [] ? null : $this->trail[array_key_last($this->trail)]),
                    app(PromotionDesk::class)->items($user),
                ]);
            } catch (QueryException $e) {
                if (! BoundedRead::timedOut($e)) {
                    report($e);
                }
                $failed = true;
            }
        }
        $this->next = $page['next'];

        $view = view('admin::livewire.platform.promotions.index', [
            'may' => $may, 'failed' => $failed, 'counts' => $counts, 'rows' => $page['rows'], 'items' => $items,
        ]);
        $view->title(__('admin.platform_promotions'));

        return $view;
    }

    /** The signed-in member, when they manage billing; anyone else is refused. */
    private function operator(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User && app(BillingAccess::class)->allows($user), 403);

        return $user;
    }
}
