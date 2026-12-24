<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Forms;

use App\Modules\Admin\Livewire\Forms\Concerns\AsksToDeleteForm;
use App\Modules\Admin\Livewire\Forms\Concerns\GatesFormScreens;
use App\Modules\Cms\Routing\FormPagePaths;
use App\Modules\Forms\Actions\SetFormStatus;
use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Support\FormDraft;
use App\Modules\Forms\Support\FormFieldTypes;
use App\Modules\Forms\Support\FormTemplates;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteLocale;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * «Biểu mẫu» (board 15): the site's forms — the on/off switch beside each name, how many leads each
 * took, where its lead emails go — and «Thêm biểu mẫu», which asks what the form is for and opens
 * the editor. A site holds few forms, so every form is read once (up to MAX_FORMS) and the groups,
 * the search (which ignores Vietnamese marks) and the leads filter work on that list.
 *
 * Gated like the leads inbox: the plan (the `contacts` module) first, then `forms.manage`; every
 * write asks FormPolicy again, as the livewire/update endpoint skips the route. Support staff signed
 * in for a member never delete a form: its leads are visitors' personal data and go with it.
 */
#[Layout('admin::layouts.app')]
final class FormList extends Component
{
    use AsksToDeleteForm;
    use GatesFormScreens;

    /** @var list<string> the status groups */
    public const array TABS = ['all', 'on', 'off'];

    /** @var list<string> the «Liên hệ đã nhận» choices */
    public const array HAS = ['yes', 'no'];

    /** Leads are counted up to this many per form; above it the list says "hơn 10.000". */
    /** The list's orders: creation order (the default), newest first, name A to Z, most contacts first. */
    public const array SORTS = ['old', 'new', 'az', 'leads'];

    public const int LEAD_CAP = 10000;

    #[Url(as: 'status', except: 'all')]
    public string $tab = 'all';

    #[Url(except: 'old')]
    public string $sort = 'old';

    #[Url(as: 'q', except: '')]
    public string $search = '';

    /** @var list<string> */
    #[Url(as: 'leads', except: [])]
    public array $has = [];

    public string $toastMsg = '';

    public string $toastTone = 'success';

    public int $toastSeq = 0;

    /** @var array{ulid: string, active: bool}|null what «Hoàn tác» puts back: the form and its state before */
    #[Locked]
    public ?array $undoOp = null;

    /** The row's switch: on takes leads at once, off refuses new ones; «Hoàn tác» puts it back. */
    public function setActive(string $ulid, bool $active): void
    {
        $form = $this->writable($ulid);
        if ($form === null) {
            return;
        }
        $before = $form->status === 'active';
        if (! app(SetFormStatus::class)->handle($form, $active)) {
            $this->toast(__('form_builder.toast_gone'), 'error');

            return;
        }
        $name = $this->nameOf($form);
        $this->toast(__($active ? 'form_builder.toast_on' : 'form_builder.toast_off', ['name' => $name]), undo: $before !== $active ? ['ulid' => $form->ulid, 'active' => $before] : null);
    }

    public function undoLast(): void
    {
        $op = $this->undoOp;
        $this->undoOp = null;
        $this->toastMsg = '';
        if ($op === null) {
            return;
        }
        $form = $this->writable($op['ulid']);
        if ($form !== null && ! app(SetFormStatus::class)->handle($form, $op['active'])) {
            $this->toast(__('form_builder.toast_gone'), 'error');
        }
    }

    public function closeToast(int $seq = 0): void
    {
        if ($seq === 0 || $seq === $this->toastSeq) {
            $this->toastMsg = '';
            $this->undoOp = null;
        }
    }

    public function clearFilters(): void
    {
        $this->tab = 'all';
        $this->search = '';
        $this->has = [];
    }

    public function setSort(string $key): void
    {
        $this->sort = in_array($key, self::SORTS, true) ? $key : 'old';
    }

    public function clearSearch(): void
    {
        $this->search = '';
    }

    public function removeHas(string $value): void
    {
        $this->has = array_values(array_diff($this->has, [$value]));
    }

    public function render(): View
    {
        // The plan first, then the permission: either card, and no form is read.
        if (($locked = $this->lockedView()) !== null) {
            return $this->titled($locked);
        }

        $this->clean();
        $locale = app(SiteLocale::class)->default();

        try {
            // a savepoint inside the request's tenancy transaction: a failed read leaves it usable for the page
            $rows = DB::transaction(function () use ($locale): array {
                $forms = Form::query()->select(['id', 'ulid', 'key', 'name', 'notify_emails', 'status'])->orderBy('id')->limit(FormDraft::MAX_FORMS)->get();
                $ids = array_values(array_map(fn (mixed $id): int => Cast::int($id), $forms->pluck('id')->all()));
                $counts = $this->leadCounts($ids);
                // one page a visitor sees each form on («Xem trang có biểu mẫu»), from form_placements
                $pages = app(FormPagePaths::class)->of($ids, $locale);

                return array_values($forms->map(fn (Form $form): array => [
                    'ulid' => $form->ulid,
                    'name' => FormDraft::text($form->name, $locale),
                    'system' => $form->isSystem(),
                    'active' => $form->status === 'active',
                    'leads' => $counts[$form->id] ?? 0,
                    'emails' => Cast::strings($form->notify_emails),
                    'page' => $pages[$form->id] ?? null,
                ])->all());
            });
            $failed = false;
        } catch (QueryException $e) {
            report($e);
            $rows = [];
            $failed = true;
        }

        $rows = $this->sorted($rows);
        $searched = array_values(array_filter($rows, fn (array $row): bool => $this->found($row)));
        $narrowed = array_values(array_filter($searched, fn (array $row): bool => $this->hasLeads($row)));
        $inTab = fn (array $row): bool => match ($this->tab) {
            'on' => $row['active'] === true,
            'off' => $row['active'] !== true,
            default => true,
        };
        $tabCounts = [
            'all' => count($narrowed),
            'on' => count(array_filter($narrowed, fn (array $r): bool => $r['active'])),
            'off' => count(array_filter($narrowed, fn (array $r): bool => ! $r['active'])),
        ];
        $hasCounts = [
            'yes' => count(array_filter($searched, fn (array $r): bool => $inTab($r) && $r['leads'] > 0)),
            'no' => count(array_filter($searched, fn (array $r): bool => $inTab($r) && $r['leads'] === 0)),
        ];

        return $this->titled(view('admin::livewire.forms.builder', [
            'failed' => $failed,
            'rows' => array_values(array_filter($narrowed, $inTab)),
            'total' => count(array_filter($rows, $inTab)),
            'any' => $rows !== [],
            'tabCounts' => $tabCounts,
            'hasCounts' => $hasCounts,
            'purposes' => $this->purposes($locale),
            'cap' => self::LEAD_CAP,
            'sort' => $this->sort,
            // support staff signed in for a member: «Xóa» stays in the ⋮, with why it cannot be used
            'support' => app(SupportSession::class)->active(),
        ]));
    }

    /**
     * The picker's starting points: name, its sentence, its icon and how many fields it brings
     * (the consent box included).
     *
     * @return list<array{key: string, label: string, desc: string, icon: string, n: int, href: string}>
     */
    private function purposes(string $locale): array
    {
        return array_map(function (string $p) use ($locale): array {
            $fields = FormTemplates::fields($p, $locale);
            // a purpose that brings an attachment field says so (one the platform holds back does not)
            $withFile = in_array(FormFieldTypes::FILE, array_column($fields, 'type'), true);

            return [
                'key' => $p,
                'label' => __('form_builder.purpose.'.$p),
                'desc' => __('form_builder.purpose_desc.'.$p.($withFile ? '_file' : '')),
                'icon' => FormTemplates::ICONS[$p],
                'n' => count($fields) + 1,
                'href' => route('admin.form-builder.create', ['purpose' => $p]),
            ];
        }, FormTemplates::PURPOSES);
    }

    /** @param  array{name: string}  $row */
    private function found(array $row): bool
    {
        $q = $this->fold(trim($this->search));

        return $q === '' || str_contains($this->fold($row['name']), $q);
    }

    /** @param  array{leads: int}  $row */
    private function hasLeads(array $row): bool
    {
        if (count($this->has) === 1) {
            return $this->has[0] === 'yes' ? $row['leads'] > 0 : $row['leads'] === 0;
        }

        return true;
    }

    /** Lowercase without Vietnamese marks: "Báo giá" finds "bao gia". */
    /**
     * The rows in the chosen order. They arrive in creation order and usort is stable, so equal rows keep it.
     *
     * @template T of array{name: string, leads: int}
     *
     * @param  list<T>  $rows
     * @return list<T>
     */
    private function sorted(array $rows): array
    {
        if ($this->sort === 'old') {
            return $rows;
        }
        if ($this->sort === 'new') {
            return array_reverse($rows);
        }
        $collator = new \Collator('vi_VN');
        $byName = fn (array $a, array $b): int => (int) $collator->compare(Cast::string($a['name']), Cast::string($b['name']));
        usort($rows, $this->sort === 'az' ? $byName : fn (array $a, array $b): int => ($b['leads'] <=> $a['leads']) ?: $byName($a, $b));

        return $rows;
    }

    private function fold(string $text): string
    {
        return Str::lower(Str::ascii(str_replace(['đ', 'Đ'], 'd', $text)));
    }

    /** Keep only values the screen knows: a pasted address with anything else falls back to the default. */
    private function clean(): void
    {
        if (! in_array($this->sort, self::SORTS, true)) {
            $this->sort = 'old';
        }
        if (! in_array($this->tab, self::TABS, true)) {
            $this->tab = 'all';
        }
        $this->search = Str::limit($this->search, 100, '');
        $this->has = array_values(array_intersect(self::HAS, array_map('strval', $this->has)));
    }

    private function mayAskToDelete(string $ulid): bool
    {
        return true; // every row of the list
    }

    private function deleted(string $message, bool $later): void
    {
        $this->toast($message);
    }

    private function formGone(): void
    {
        $this->toast(__('form_builder.toast_gone'), 'error');
    }

    private function switchOff(string $ulid): void
    {
        $this->setActive($ulid, false);
    }

    /** @param  array{ulid: string, active: bool}|null  $undo */
    private function toast(string $message, string $tone = 'success', ?array $undo = null): void
    {
        $this->toastMsg = $message;
        $this->toastTone = $tone;
        $this->toastSeq++;
        $this->undoOp = $undo;
    }

    private function titled(View $view): View
    {
        $view->title(__('form_builder.title'));

        return $view;
    }
}
