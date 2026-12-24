<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Forms\Concerns;

use App\Modules\Admin\Livewire\Forms\FormList;
use App\Modules\Forms\Actions\DeleteForm;
use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Support\FormDraft;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Number;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;

/**
 * «Xóa» of a form, the same on the list and in the editor: the question (partials.delete-dialog),
 * who may, the refusals, «Tắt biểu mẫu» instead, and what is said afterwards. Each screen says where
 * the message goes and what switching the form off does to what it shows.
 */
trait AsksToDeleteForm
{
    /** The «Xóa» question is open (entangled with the dialog). */
    public bool $confirmOpen = false;

    /** @var array{ulid: string, name: string, leads: int, active: bool}|null the form «Xóa» asks about, read when it opened */
    #[Locked]
    public ?array $deleting = null;

    /**
     * «Xóa» in the ⋮ of the list's row and of the editor's head: the question names the form and how many leads go with it, and offers
     * «Tắt biểu mẫu» instead while the form is on and has leads. The system form has no «Xóa».
     * Support staff signed in for a member never delete one on their behalf (the member does it).
     */
    public function askDelete(string $ulid): void
    {
        if (! $this->mayAskToDelete($ulid)) {
            return;
        }
        $form = $this->writable($ulid, 'delete');
        if ($form === null) {
            return;
        }
        app(SupportSession::class)->forbid();
        $this->deleting = [
            'ulid' => $form->ulid,
            'name' => $this->nameOf($form),
            // the Trash goes with the form too, so the question counts it (DeleteForm does)
            'leads' => $this->leadCounts([$form->id], forDelete: true)[$form->id] ?? 0,
            'active' => $form->status === 'active',
        ];
        $this->confirmOpen = true;
    }

    /** The dialog's red button: the form, its fields and its leads go for good (no Trash, no undo). */
    public function confirmDelete(): void
    {
        app(SupportSession::class)->forbid();
        $asked = $this->deleting;
        $this->cancelDelete();
        $form = $asked === null ? null : $this->writable($asked['ulid'], 'delete');
        if ($asked === null || $form === null) {
            return;
        }
        // "hơn 10.000" was shown: any number above it is what the member agreed to
        $shown = $asked['leads'] > FormList::LEAD_CAP ? null : $asked['leads'];
        $done = app(DeleteForm::class)->handle($form, $shown);
        if ($done === null) {
            $this->formGone();

            return;
        }
        if (! $done['deleted']) {
            // leads came in after the question: ask again with the count as it is now
            $this->deleting = [...$asked, 'leads' => min($done['leads'], FormList::LEAD_CAP + 1)];
            $this->confirmOpen = true;
            $this->toast(__('form_builder.toast_more_leads'), 'info');

            return;
        }
        if ($done['later']) {
            // a form with this many leads is emptied in batches off the request: it is off and hidden at once
            $this->deleted(__('form_builder.toast_deleting', ['leads' => $asked['leads'] > FormList::LEAD_CAP
                ? __('form_builder.leads_over', ['n' => $this->num(FormList::LEAD_CAP)])
                : trans_choice('form_builder.leads_n', $asked['leads'], ['n' => $this->num($asked['leads'])])]), later: true);

            return;
        }
        $leads = $done['leads'];
        $this->deleted($leads > 0
            ? __('form_builder.toast_deleted_leads', ['leads' => trans_choice('form_builder.leads_n', $leads, ['n' => $this->num($leads)])])
            : __('form_builder.toast_deleted'), later: false);
    }

    #[Renderless]
    public function cancelDelete(): void
    {
        $this->confirmOpen = false;
        $this->deleting = null;
    }

    /** The dialog's «Tắt biểu mẫu»: the form stops taking leads and keeps those it has, with «Hoàn tác». */
    public function switchOffInstead(): void
    {
        $ulid = $this->deleting['ulid'] ?? null;
        $this->cancelDelete();
        if ($ulid !== null) {
            $this->switchOff($ulid);
        }
    }

    /**
     * The leads each form took, spam left out, up to LEAD_CAP + 1 in one statement (the
     * (site_id, form_id, created_at) index answers each). The list counts what its link opens, so held
     * leads are left out with the spam they are filed in; a delete also takes the held ones (real
     * contacts) and the Trash, so its question counts both.
     *
     * @param  list<int>  $ids
     * @return array<int, int>
     */
    private function leadCounts(array $ids, bool $forDelete = false): array
    {
        if ($ids === []) {
            return [];
        }
        $site = app(CurrentSite::class)->id();
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $rows = DB::select(
            'select f.id, (select count(*) from (select 1 from form_submissions s where s.site_id = ? and s.form_id = f.id and '.($forDelete ? '(s.status <> \'spam\' or s.is_held)' : 's.status <> \'spam\' and s.deleted_at is null').' limit '.(FormList::LEAD_CAP + 1).') x) as n
             from forms f where f.site_id = ? and f.id in ('.$marks.')',
            [$site, $site, ...$ids],
        );
        $out = [];
        foreach ($rows as $row) {
            $row = (array) $row;
            $out[Cast::int($row['id'])] = Cast::int($row['n']);
        }

        return $out;
    }

    /** The form behind $ulid when the member may do $ability to it; else a toast says why, and null. */
    private function writable(string $ulid, string $ability = 'update'): ?Form
    {
        $form = Form::query()->where('ulid', $ulid)->first();
        if ($form === null) {
            // gone meanwhile (or never this site's: another site's form reads as gone, never as "not allowed")
            $this->formGone();

            return null;
        }
        // the system contact form is never deleted, also by a platform operator, who passes every policy
        if (! $this->entitled() || Gate::denies($ability, $form) || ($ability === 'delete' && $form->key === Form::SYSTEM_KEY)) {
            $this->toast(__('form_builder.toast_cannot'), 'error');

            return null;
        }

        return $form;
    }

    private function num(int $n): string
    {
        return (string) Number::format($n, locale: app()->getLocale());
    }

    private function nameOf(Form $form): string
    {
        return FormDraft::text($form->name, app(SiteLocale::class)->default());
    }

    /** Whether this screen asks about the form $ulid at all. */
    abstract private function mayAskToDelete(string $ulid): bool;

    /** The form is deleted, or ($later) being deleted in batches; $message says so. */
    abstract private function deleted(string $message, bool $later): void;

    /** The form is no longer there. */
    abstract private function formGone(): void;

    /** «Tắt biểu mẫu» from the question. */
    abstract private function switchOff(string $ulid): void;

    abstract private function toast(string $message, string $tone = 'success'): void;
}
