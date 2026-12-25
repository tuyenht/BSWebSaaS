<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Platform\Ai;

use App\Modules\Admin\Livewire\Concerns\ConsoleOnly;
use App\Modules\Admin\Support\Ai\AiBookMeter;
use App\Modules\Admin\Support\Customers\CustomerPermissions;
use App\Modules\Billing\Actions\CloseAiTopupRequest;
use App\Modules\Billing\Actions\TakeAiTopupRequest;
use App\Modules\Billing\Support\AiTopupAccess;
use App\Modules\Billing\Support\AiTopupDesk;
use App\Modules\Billing\Support\AiTopupFilter;
use App\Modules\Billing\Support\AiTopupStatus;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteTime;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * «Yêu cầu mua thêm», a tab of «Điều phối AI»: customers' requests for more AI words or images, newest first;
 * staff take one, open the customer and close it with one line of result.
 *
 * platform.ai.requests on every request (AiTopupAccess). The page keeps the ulids of the rows on screen and reads
 * them again on every draw, so a row changes in its place when somebody else took or closed it. The bell's notice
 * opens the tab at its request (`yeu-cau`).
 *
 * @phpstan-import-type AiTopupRow from AiTopupDesk
 */
final class Requests extends Component
{
    use ConsoleOnly;

    /** Told to the AI screen once a request may have changed hands: its tab counts the new ones. */
    public const string CHANGED = 'ai-requests-changed';

    /** The most rows kept on screen: each request reads and draws every one of them. */
    public const int ON_SCREEN = 200;

    /** The id of this tab's button (Index): where the focus goes when the pressed control leaves the page. */
    private const string TAB = 'ai-panel-tab-requests';

    #[Locked]
    public string $filter = 'open';

    /** @var list<string> the ulids of the rows on screen */
    #[Locked]
    public array $shown = [];

    /** The ulid the next rows start after; null when there are none. */
    #[Locked]
    public ?string $next = null;

    /** What the last «Xem thêm yêu cầu» ended in: '' · failed · end. */
    #[Locked]
    public string $more = '';

    /** Whether the list could not be read. */
    #[Locked]
    public bool $failed = false;

    /** @var array<string, string> by ulid: who took or closed the request before the reader did */
    #[Locked]
    public array $raced = [];

    /** The ulid of the request in the dialog. */
    #[Locked]
    public string $closing = '';

    #[Locked]
    public bool $closeFailed = false;

    /** Who closed the request while the reader wrote its result; '' for nobody. */
    #[Locked]
    public string $closeRaced = '';

    public bool $isClosing = false;

    public string $result = '';

    public function boot(): void
    {
        $this->staff();
    }

    public function mount(): void
    {
        $wanted = request()->query('yeu-cau');
        $this->start(is_string($wanted) ? $wanted : '');
    }

    public function pick(string $filter): void
    {
        $this->filter = (AiTopupFilter::tryFrom($filter) ?? AiTopupFilter::Open)->value;
        $this->start();
    }

    /** «Thử lại» of a list that did not load. */
    public function retry(): void
    {
        $this->start();
        $this->dispatch('aic-focus', id: self::TAB);
    }

    public function showMore(): void
    {
        $staff = $this->staff();
        if ($this->next === null) {
            return;
        }
        $page = $this->read(fn (): array => app(AiTopupDesk::class)->page($staff, $this->filter(), $this->next));
        if ($page === null) {
            $this->more = 'failed';

            return;
        }
        $added = array_column($page['rows'], 'ulid');
        // past the most, the newest leave the top; a filter chip reads from the newest again
        $this->shown = array_slice(array_values(array_unique([...$this->shown, ...$added])), -self::ON_SCREEN);
        $this->next = $page['next'];
        $this->more = $page['next'] === null ? 'end' : '';
        if ($page['next'] === null) {
            // the button is gone: the first row it brought takes the focus
            $this->dispatch('ai-rq-focus', id: $added === [] ? self::TAB : 'ai-rq-'.$added[0]);
        }
    }

    public function take(string $ulid): void
    {
        $staff = $this->staff();
        try {
            $answer = app(TakeAiTopupRequest::class)->handle($staff, $ulid);
        } catch (QueryException $e) {
            report($e);
            $this->say(Cast::string(__('admin.aic.error_text')));

            return;
        }
        $race = $answer['done'] ? null : $this->race($staff, $ulid);
        if ($race !== null) {
            $this->raced[strtoupper($ulid)] = $race;
        } else {
            unset($this->raced[strtoupper($ulid)]);
            $this->say($answer['say']);
        }
        $this->dispatch(self::CHANGED);
        $this->dispatch('ai-rq-focus', id: 'ai-rq-'.strtoupper($ulid));
    }

    /** Opens the dialog that closes request $ulid, one of those on screen. */
    public function askResult(string $ulid): void
    {
        $this->staff();
        if (! in_array($ulid, $this->shown, true)) {
            return;
        }
        $this->resetErrorBag();
        $this->closing = $ulid;
        $this->result = $this->closeRaced = '';
        $this->closeFailed = false;
        $this->isClosing = true;
    }

    public function close(): void
    {
        $staff = $this->staff();
        if (! $this->isClosing || $this->closing === '' || $this->closeRaced !== '') {
            return;
        }
        $this->resetErrorBag();
        $this->closeFailed = false;
        try {
            $answer = app(CloseAiTopupRequest::class)->handle($staff, $this->closing, $this->result);
        } catch (QueryException $e) {
            report($e);
            $this->closeFailed = true;

            return;
        }
        if ($answer['done']) {
            $this->isClosing = false;
            $this->result = '';
            unset($this->raced[$this->closing]);
            $leaves = $this->filter() === AiTopupFilter::Open;
            if ($leaves) {
                $this->shown = array_values(array_diff($this->shown, [$this->closing]));
            }
            // none left on screen says nothing about the list: others may have arrived since it was read
            if ($this->shown === []) {
                $this->start();
            }
            // the button that opened the dialog is gone, with its row or alone
            $this->dispatch('ai-rq-focus', id: $leaves ? self::TAB : 'ai-rq-'.$this->closing);
            $this->say($answer['say']);
            $this->dispatch(self::CHANGED);

            return;
        }
        $race = $this->race($staff, $this->closing, closedOnly: true);
        if ($race === null) {
            $this->addError('result', $answer['say']);

            return;
        }
        $this->closeRaced = $this->raced[$this->closing] = $race;
        $this->dispatch(self::CHANGED);
        // the dialog's «Đóng yêu cầu» is gone
        $this->dispatch('ai-rq-focus', id: 'ai-rq-dismiss');
    }

    public function render(): View
    {
        $staff = $this->staff();
        $desk = app(AiTopupDesk::class);
        $read = $this->failed ? null : $this->read(fn (): array => ['counts' => $desk->counts($staff), 'rows' => $desk->named($staff, $this->shown)]);
        $rows = $read['rows'] ?? [];

        return view('admin::livewire.platform.ai.requests', [
            'counts' => $read['counts'] ?? null,
            'rows' => $rows,
            'left' => $this->leftNow($rows),
            'dialog' => array_values(array_filter($rows, fn (array $row): bool => $row['ulid'] === $this->closing))[0] ?? null,
            'opensCustomers' => app(CustomerPermissions::class)->canView($staff),
            'time' => app(SiteTime::class),
        ]);
    }

    /**
     * The first rows of the list; with $wanted, that request's list and the request among them, wherever it
     * stands.
     */
    private function start(string $wanted = ''): void
    {
        $staff = $this->staff();
        $desk = app(AiTopupDesk::class);
        $this->more = '';
        $this->raced = [];
        $page = $this->read(function () use ($staff, $desk, $wanted): array {
            $row = $wanted === '' ? null : $desk->named($staff, [$wanted])[0] ?? null;
            if ($row !== null) {
                $this->filter = ($row['status'] === AiTopupStatus::Done ? AiTopupFilter::Done : AiTopupFilter::Open)->value;
                $this->dispatch('ai-rq-focus', id: 'ai-rq-'.$row['ulid']);
            }
            $page = $desk->page($staff, $this->filter());

            return ['ulids' => [...array_column($page['rows'], 'ulid'), ...($row === null ? [] : [$row['ulid']])], 'next' => $page['next']];
        });
        $this->failed = $page === null;
        $this->shown = array_values(array_unique($page['ulids'] ?? []));
        $this->next = $page['next'] ?? null;
    }

    /**
     * What each customer on screen has left now, by the kind and the customer's ulid; a kind that cannot be read
     * has no figure, and the list stands.
     *
     * @param  list<AiTopupRow>  $rows
     * @return array<string, array<string, int>>
     */
    private function leftNow(array $rows): array
    {
        $customers = [];
        foreach ($rows as $row) {
            if ($row['customer_ulid'] !== null) {
                $customers[$row['kind']->value][] = $row['customer_ulid'];
            }
        }

        $left = [];
        foreach ($customers as $kind => $ulids) {
            $left[$kind] = $this->read(static fn (): array => app(AiBookMeter::class)->leftOfCustomers($kind, array_values(array_unique($ulids)))) ?? [];
        }

        return $left;
    }

    /**
     * Who has request $ulid instead of $staff, and since when; null when nobody does. With $closedOnly, only
     * whoever closed it.
     */
    private function race(User $staff, string $ulid, bool $closedOnly = false): ?string
    {
        $row = $this->read(static fn (): array => app(AiTopupDesk::class)->named($staff, [$ulid]))[0] ?? null;
        [$words, $at] = match (true) {
            $row === null => [null, null],
            $row['status'] === AiTopupStatus::Done => ['admin.aic.rq_race_closed', $row['closed_at']],
            $row['status'] === AiTopupStatus::InProgress && ! $closedOnly && $row['by_ulid'] !== $staff->ulid => ['admin.aic.rq_race_taken', $row['taken_at']],
            default => [null, null],
        };
        if ($row === null || $words === null) {
            return null;
        }
        $name = trim($row['by'] ?? '');

        return Cast::string(__($words, [
            'name' => $name === '' ? Str::ucfirst(Cast::string(__('billing.ai_topup.someone'))) : $name,
            'time' => app(SiteTime::class)->forDisplay($at)?->format('H:i') ?? '',
        ]));
    }

    /**
     * What $read gives, or null when the database cannot give it. Read in a savepoint: a statement that fails
     * must not end the transaction the rest of the page is read in.
     *
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T|null
     */
    private function read(Closure $read): mixed
    {
        try {
            return DB::transaction($read);
        } catch (QueryException $e) {
            report($e);

            return null;
        }
    }

    private function say(string $words): void
    {
        $this->dispatch('bs-toast', text: $words);
    }

    private function filter(): AiTopupFilter
    {
        return AiTopupFilter::from($this->filter);
    }

    private function staff(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User && app(AiTopupAccess::class)->allows($user), 403);

        return $user;
    }
}
