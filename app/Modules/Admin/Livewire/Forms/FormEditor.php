<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Forms;

use App\Modules\Admin\Livewire\Concerns\TranslatesWithAi;
use App\Modules\Admin\Livewire\Forms\Concerns\AsksToDeleteForm;
use App\Modules\Admin\Livewire\Forms\Concerns\GatesFormScreens;
use App\Modules\Admin\Support\Ai\AiTranslatable;
use App\Modules\Admin\Support\Entries\PublicVersions;
use App\Modules\Admin\Support\Forms\FormAiItem;
use App\Modules\Admin\Support\LangBar;
use App\Modules\Admin\Support\LangName;
use App\Modules\Admin\Support\MailNotifyTo;
use App\Modules\Admin\Support\Search\SearchQuery;
use App\Modules\Admin\Support\ThanksPageSearch;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Routing\FormPagePaths;
use App\Modules\Forms\Actions\SaveForm;
use App\Modules\Forms\Actions\SetFormStatus;
use App\Modules\Forms\Exceptions\NotifyEmailRefused;
use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Support\CvKeepingPeriod;
use App\Modules\Forms\Support\FormDraft;
use App\Modules\Forms\Support\FormFieldTypes;
use App\Modules\Forms\Support\FormLangStates;
use App\Modules\Forms\Support\FormTemplates;
use App\Modules\Forms\Support\LeadFileStorage;
use App\Modules\Forms\Support\NotifyRecipients;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Contracts\PageLinks;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Theme\Chrome\StorefrontChrome;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Js;
use Illuminate\View\View;
use InvalidArgumentException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The «Biểu mẫu» editor (board 15): a form's name and switch, its fields (seven kinds; dragged or
 * moved up and down, one opened at a time), the thank-you sentence and the addresses its lead emails
 * go to, with the visitor's view beside them. The draft lives here until «Lưu»: the bar counts the
 * changes the board's way (each of name, thanks, emails and switch is one; each field changed, added
 * or removed is one; a new order is one), fields are checked as they are left, and leaving with
 * changes asks first. The consent box is the platform's: shown locked, last, never part of the draft.
 * A move is said to screen readers with the field's new place. The head's ⋮ of a saved form leads to
 * the pages showing it and deletes it the way the list does (AsksToDeleteForm), then leaves for the list.
 *
 * A saved form on a site with several languages opens in one of them (`?locale=`, else the main one)
 * under the shared language bar: in the main language everything is edited (SaveForm::handle, the
 * other languages kept as they are); in another one only its texts — name, labels, choices, thanks —
 * with the main language's words as the examples, and what every language shares (switch, emails,
 * fields, their kinds, order and settings) shown locked with «Chung» (SaveForm::translate). The bar's
 * «Dịch sang N ngôn ngữ» / «Dịch bản X» (TranslatesWithAi, Support\Forms\FormAiItem) fills by AI the texts
 * another language misses, stored at once, never over a text it has, and marks that version «AI vừa dịch —
 * chưa kiểm» until «Lưu» there: a member who finds it right presses it with nothing changed. «Lưu» in another
 * language writes only the texts changed on this page; one filled meanwhile stays, and keeps that mark
 * until it has been shown. While the plan gives no AI words the bar draws the board's lock.
 * A file field («Tệp đính kèm») picks one of the platform's kinds of file and how many (1 to 5);
 * the kind is offered only while the website may newly add it (FormFieldTypes::addableFileKinds: the
 * platform's forms.file_kinds, and for drawings and pictures the plan's forms.attachments, asked even
 * while config('forms.attachments_by_plan') is off), and the type not at all when it may add none. A
 * field keeps a kind it may no longer add, shown as picked. While the platform takes CVs, a CV field
 * also asks how long a CV is kept (CvKeepingPeriod): never chosen for the member, required to save, and
 * said after the consent box's sentence the way the website says it.
 *
 * @phpstan-import-type Draft from FormDraft
 * @phpstan-import-type DraftField from FormDraft
 */
#[Layout('admin::layouts.app')]
final class FormEditor extends Component
{
    use AsksToDeleteForm;
    use GatesFormScreens;
    use TranslatesWithAi;

    /** The kinds of field a member can add, in the board's order, with their icons. */
    public const array KINDS = ['text' => 'ri-text', 'email' => 'ri-mail', 'tel' => 'ri-phone', 'textarea' => 'ri-file-text', 'number' => 'ri-hashtag', 'date' => 'ri-calendar', 'select' => 'ri-list-check', 'radio' => 'ri-radio-button', 'checkboxes' => 'ri-checkbox-multiple', 'checkbox' => 'ri-checkbox', FormFieldTypes::FILE => 'ri-attachment-2'];

    /** The most pages the thank-you page picker lists (the chosen one is added to them). */
    public const int THANKS_PICKER_MAX = 200;

    /** Past that, a search replaces the select: most pages it lists, and most shown before anything is typed. */
    public const int THANKS_FOUND_MAX = 20;

    public const int THANKS_RECENT = 8;

    /** @var array<string, array{state: string, entry: Entry|null}> the pages looked up in this request, by ulid */
    private array $pageStates = [];

    /** The stored form this request changes or sends to the AI, read once by its gate (storedForm()). */
    private ?Form $stored = null;

    #[Locked]
    public ?string $ulid = null;

    /** The language whose texts are edited: `?locale=` when the site has it enabled, else its main one; never client-set. */
    #[Locked]
    public string $locale = 'vi';

    /** The site's main language: the source the other languages are written from. */
    #[Locked]
    public string $source = 'vi';

    /** Whether the site writes in more than one language (the fields' language chips). */
    #[Locked]
    public bool $multiLocale = false;

    /**
     * The main language's texts, the examples and fallbacks while another language is open.
     *
     * @var array{name: string, success: string, labels: array<string, string>, choices: array<string, string>}
     */
    #[Locked]
    public array $sourceTexts = ['name' => '', 'success' => '', 'labels' => [], 'choices' => []];

    /**
     * Each choice field's choice values, in the order its texts were read: another language's lines
     * belong to these choices (line n to the n-th value), even when the main language reorders or
     * removes choices before this language is saved.
     *
     * @var array<string, list<string>>
     */
    #[Locked]
    public array $choiceValues = [];

    /**
     * Beside each of those values, the main language's label it had then: a value the main language
     * retired and a later choice took again is not the choice these lines were written for.
     *
     * @var array<string, list<string>>
     */
    #[Locked]
    public array $choiceSources = [];

    /**
     * The language bar of a saved form on a site with more than one language (LangBar::items()).
     *
     * @var list<array{code: string, label: string, kind: string, done: int, total: int, href: string, current: bool, source: bool, public: bool, live: bool}>
     */
    #[Locked]
    public array $langBar = [];

    #[Locked]
    public bool $isNew = false;

    /** The website's own contact form, which is never deleted. */
    #[Locked]
    public bool $system = false;

    /** The last move as said to screen readers, and its number: the same words again are said again. */
    #[Locked]
    public string $said = '';

    #[Locked]
    public int $saidSeq = 0;

    /** After «Tắt biểu mẫu»: what «Hoàn tác» sets the draft's switch to, with the form turned on again. */
    #[Locked]
    public ?bool $switchUndo = null;

    #[Locked]
    public string $consentLabel = '';

    /** The public path of one page showing this form («Đang có trên trang»), read once when the editor opens. */
    #[Locked]
    public ?string $pagePath = null;

    public string $name = '';

    public string $success = '';

    public bool $active = true;

    /** @var list<DraftField> */
    public array $fields = [];

    /** @var list<string> */
    #[Locked]
    public array $emails = [];

    public string $newEmail = '';

    #[Locked]
    public string $emailError = '';

    /** The one field opened for editing (its key). */
    public ?string $openKey = null;

    /** «Chuyển tới một trang cảm ơn»: the visitor is taken to a page of the website instead of seeing the thank-you sentence. */
    public bool $afterPage = false;

    /** The thank-you page's ulid (a published page of this website), '' while none is chosen. */
    public string $thanksPage = '';

    /** What is typed in the thank-you page search (a website with more pages than the select lists). */
    public string $thanksSearch = '';

    /** The preview shows the thank-you sentence instead of the form. */
    public bool $showThanks = false;

    /** @var Draft the form as last saved (a new form: as its starting point) */
    #[Locked]
    public array $saved = ['name' => '', 'success' => '', 'active' => true, 'emails' => [], 'fields' => [], 'redirect' => null];

    /** @var array<string, true> what the member has left or tried to save: 'name', 'success', 'redirect', 'f:<key>' (a field's texts), 'k:<key>' (its keeping period) */
    #[Locked]
    public array $touched = [];

    public string $toastMsg = '';

    public string $toastTone = 'success';

    public int $toastSeq = 0;

    /** @var array{field: DraftField, index: int}|null the field «Hoàn tác» puts back */
    #[Locked]
    public ?array $removed = null;

    public function mount(?string $ulid = null, ?string $purpose = null, ?string $locale = null): void
    {
        $languages = app(SiteLocale::class);
        $this->source = $languages->default();
        $this->multiLocale = count($languages->enabled()) > 1;
        $requested = $locale ?? request()->query('locale');
        $this->locale = $ulid !== null && is_string($requested) && in_array($requested, $languages->enabled(), true) ? $requested : $this->source;
        if (! $this->entitled() || ! Gate::allows('viewAny', Form::class)) {
            return; // render() shows the plan or the no-permission card; nothing is read
        }

        if ($ulid !== null) {
            $form = Form::query()->where('ulid', $ulid)->with('fields')->firstOrFail();
            $this->ulid = $form->ulid;
            $this->system = $form->isSystem();
            $draft = $this->translating() ? FormDraft::translation($form, $this->locale, $this->source) : FormDraft::fromForm($form, $this->locale);
            $this->readSourceTexts($form);
            $this->readLangBar($form);
            $consent = $form->fields->firstWhere('key', Form::CONSENT_KEY);
            $this->consentLabel = $consent !== null ? FormDraft::text($consent->label, $this->locale) : '';
            $this->pagePath = app(FormPagePaths::class)->of([$form->id], $this->locale)[$form->id] ?? null;
        } else {
            abort_unless(in_array($purpose, FormTemplates::PURPOSES, true), 404);
            $this->isNew = true;
            $draft = FormDraft::template($purpose, $this->locale);
            // a new form starts sending its leads to the Email screen's «Gửi thông báo tới»
            $draft['emails'] = app(MailNotifyTo::class)->emails();
            $this->sourceTexts = ['name' => $draft['name'], 'success' => '', 'labels' => array_column($draft['fields'], 'label', 'key'), 'choices' => array_column($draft['fields'], 'choices', 'key')];
        }
        if ($this->consentLabel === '') {
            $this->consentLabel = (string) __('forms.consent_label', [], $this->locale);
        }
        $this->fill($this->draftProps($draft));
        $this->saved = $draft; // first as read, so a field keeps a kind the platform has since held back
        $this->saved = $this->draft(); // compared the way the draft is, so nothing counts as changed on opening
    }

    /** Only the draft's own fields may be set from the page; every other change goes through a method. */
    public function updating(string $property, mixed $value): void
    {
        // in another language than the main one only its texts change; what every language shares is locked
        $shared = $this->translating() && ($property === 'newEmail' || $property === 'active' || $property === 'afterPage' || $property === 'thanksPage' || $property === 'thanksSearch'
            || preg_match('/^fields\.\d+\.(type|required|accept|max_files|keep_months)$/', $property) === 1);
        $scalar = $shared ? false : match ($property) {
            'name', 'success', 'newEmail' => is_string($value),
            'active', 'showThanks', 'afterPage', 'confirmOpen' => is_bool($value),
            'thanksPage' => is_string($value) && strlen($value) <= 64,
            'thanksSearch' => is_string($value) && mb_strlen($value) <= SearchQuery::MAX_LENGTH,
            'openKey' => $value === null || is_string($value),
            default => null,
        };
        if (! $shared && $scalar === null && preg_match('/\Afields\.(0|[1-9]\d*)\.(label|type|required|choices|accept|max_files|keep_months)\z/', $property, $m) === 1) {
            // only a row the draft has, with a value of the column's own kind
            $scalar = isset($this->fields[(int) $m[1]]) && match ($m[2]) {
                'required' => is_bool($value),
                'type' => is_string($value) && (array_key_exists($value, $this->kinds()) || ($value === FormFieldTypes::FILE && $this->keepsFile($this->fields[(int) $m[1]]))),
                'accept' => is_string($value) && (in_array($value, FormFieldTypes::addableFileKinds(), true) || $value === ($this->savedKind($this->fields[(int) $m[1]]['key']) ?? '')),
                'max_files' => (is_int($value) || (is_string($value) && ctype_digit($value))) && (int) $value >= 1 && (int) $value <= FormFieldTypes::MAX_FILES,
                'keep_months' => CvKeepingPeriod::months($value) !== null,
                default => is_string($value),
            };
        }
        if ($scalar !== true) {
            throw new AuthorizationException;
        }
    }

    /** A field the member leaves is checked from then on (its message stays until it is right). */
    public function updated(string $property): void
    {
        if ($property === 'name' || $property === 'success') {
            $this->touched[$property] = true;
        } elseif (preg_match('/\Afields\.(0|[1-9]\d*)\.(label|choices)\z/', $property, $m) === 1 && isset($this->fields[(int) $m[1]])) {
            $this->touched['f:'.$this->fields[(int) $m[1]]['key']] = true;
        } elseif ($property === 'thanksPage') {
            $this->touched['redirect'] = true;
        } elseif ($property === 'newEmail') {
            $this->emailError = '';
        } elseif (preg_match('/\Afields\.(0|[1-9]\d*)\.(type|max_files)\z/', $property, $m) === 1 && isset($this->fields[(int) $m[1]])) {
            $this->fields[(int) $m[1]] = $this->fileSettings($this->fields[(int) $m[1]]);
        }
    }

    /** The thank-you page picker is left: its message shows from then on. */
    public function touchThanksPage(): void
    {
        $this->touched['redirect'] = true;
    }

    /** A CV field's keeping period is left: its message shows from then on while none is chosen. */
    public function touchPeriod(string $key): void
    {
        if ($this->indexOf($key) !== null && ! $this->translating()) {
            $this->touched['k:'.$key] = true;
        }
    }

    public function toggleField(string $key): void
    {
        $this->openKey = $this->openKey === $key ? null : $key;
    }

    /** «Lên» / «Xuống»; the focus stays on the button pressed. */
    public function move(string $key, int $step): void
    {
        $i = $this->indexOf($key);
        if ($i === null) {
            return;
        }
        $place = $this->reorder($key, $i + ($step < 0 ? -1 : 1));
        if ($place !== null) {
            $this->say($step < 0 ? 'form_builder.moved_up' : 'form_builder.moved_down', $place);
            // `back`: only while the focus is still there, not once the member went on to another field
            $this->dispatch('bm-focus', id: ($step < 0 ? 'bm-up-' : 'bm-dn-').$key, back: true);
        }
    }

    /** A field dropped at $position (wire:sort). */
    public function sortField(string $key, int $position): void
    {
        $place = $this->reorder($key, $position);
        if ($place !== null) {
            $this->say('form_builder.moved_to', $place);
        }
    }

    /** The index the field $key now has, or null when nothing moved. */
    private function reorder(string $key, int $position): ?int
    {
        $i = $this->indexOf($key);
        if ($i === null || $this->sharedRefused()) {
            return null;
        }
        $position = max(0, min($position, count($this->fields) - 1));
        if ($position === $i) {
            return null;
        }
        $row = array_splice($this->fields, $i, 1);
        array_splice($this->fields, $position, 0, $row);

        return $position;
    }

    private function say(string $sentence, int $index): void
    {
        $label = trim($this->fields[$index]['label']);
        $this->said = (string) __($sentence, ['label' => $label !== '' ? $label : __('form_builder.field_unnamed'), 'n' => $index + 1]);
        $this->saidSeq++;
    }

    /** «Thêm ô»: a new empty field of $type, opened, its name field focused. */
    public function addField(string $type): void
    {
        if (! array_key_exists($type, $this->kinds()) || count($this->fields) >= FormDraft::MAX_FIELDS || $this->sharedRefused()) {
            return;
        }
        // The inbox fills a lead's email and phone (and the reply address) from the fields keyed
        // `email` and `phone`: the first such field added takes that key.
        // A key still waiting in «Hoàn tác» stays taken, so the undo can put its field back.
        $key = ['email' => 'email', 'tel' => 'phone'][$type] ?? '';
        if ($key === '' || $this->indexOf($key) !== null || ($this->removed['field']['key'] ?? null) === $key) {
            $n = (int) (microtime(true) * 1000);
            do {
                $key = $type.'_'.base_convert((string) $n++, 10, 36);
            } while ($this->indexOf($key) !== null || ! FormFieldTypes::isUsableKey($key));
        }
        $this->fields[] = $this->fileSettings(['key' => $key, 'type' => $type, 'label' => '', 'required' => false, 'choices' => '', 'accept' => '', 'max_files' => 0, 'keep_months' => null]);
        $this->openKey = $key;
        $this->dispatch('bm-focus', id: 'bm-l-'.$key);
    }

    /** «Xóa ô này»: gone from the draft; «Hoàn tác» puts it back where it was. */
    public function removeField(string $key): void
    {
        $i = $this->indexOf($key);
        if ($i === null || $this->sharedRefused()) {
            return;
        }
        $field = $this->fields[$i];
        array_splice($this->fields, $i, 1);
        if ($this->openKey === $key) {
            $this->openKey = null;
        }
        $label = trim($field['label']) !== '' ? $field['label'] : __('form_builder.type.'.$field['type']);
        $this->toast(__('form_builder.toast_field_removed', ['label' => $label]));
        $this->removed = ['field' => $field, 'index' => $i];
    }

    public function undoLast(): void
    {
        if ($this->switchUndo !== null) {
            // the switch set by hand since then stays as the member set it
            $draft = $this->active === $this->saved['active'] ? $this->switchUndo : $this->active;
            $this->switchUndo = null;
            $this->toastMsg = '';
            if ($this->setStatus((string) $this->ulid, true) !== null) {
                $this->active = $draft;
            }

            return;
        }
        $op = $this->removed;
        $this->removed = null;
        $this->toastMsg = '';
        if ($op !== null && $this->indexOf($op['field']['key']) === null) {
            array_splice($this->fields, min($op['index'], count($this->fields)), 0, [$op['field']]);
        }
    }

    public function closeToast(int $seq = 0): void
    {
        if ($seq === 0 || $seq === $this->toastSeq) {
            $this->toastMsg = '';
            $this->removed = null;
            $this->switchUndo = null;
        }
    }

    /** «Thêm email» (or Enter in its box). */
    public function addEmail(): void
    {
        $email = trim($this->newEmail);
        if ($email === '' || $this->sharedRefused()) {
            return;
        }
        $this->emailError = match (true) {
            ! FormDraft::isEmail($email) => __('form_builder.email_invalid'),
            in_array(mb_strtolower($email), array_map(mb_strtolower(...), $this->emails), true) => __('form_builder.email_dup'),
            count($this->emails) >= FormDraft::MAX_EMAILS => __('form_builder.email_max', ['max' => FormDraft::MAX_EMAILS]),
            // the free trial sends lead notices only to its members' verified emails (SaveForm checks it again)
            app(NotifyRecipients::class)->firstRefused([$email]) !== null => __('form_builder.email_trial_member', ['email' => $email]),
            default => '',
        };
        if ($this->emailError === '') {
            $this->emails[] = $email;
            $this->newEmail = '';
        }
    }

    public function removeEmail(int $index): void
    {
        if (isset($this->emails[$index]) && ! $this->sharedRefused()) {
            array_splice($this->emails, $index, 1);
        }
    }

    /** «Xem lỗi đầu tiên» (the save bar's event): open what holds it and put the cursor there. */
    public function openFirstError(): void
    {
        $first = array_key_first($this->errorsByKey());
        if ($first === null) {
            return;
        }
        $this->touched[$first] = true;
        if (str_starts_with($first, 'f:') || str_starts_with($first, 'k:')) {
            $this->openKey = substr($first, 2);
            $this->dispatch('bm-focus', id: $this->errorsByKey()[$first]['id']);

            return;
        }
        $this->dispatch('bm-focus', id: $this->errorsByKey()[$first]['id']);
    }

    /**
     * «Lưu»: the draft is stored. With nothing changed nothing is written; only a version marked «AI vừa
     * dịch — chưa kiểm» then loses its mark (unchecked()), by the same right. With a change or not, the
     * mark stays when the texts now stored are not those that were on the page: they are shown first.
     * True once something was stored or the version was confirmed: the save bar then says when.
     */
    public function save(): bool
    {
        $errors = $this->errorsByKey();
        if ($errors !== []) {
            $this->touched = [...$this->touched, ...array_fill_keys(array_keys($errors), true)];
            $this->openFirstError();

            return false;
        }
        $checked = $this->unchecked();
        if (($this->changeCount() === 0 && ! $checked) || ! $this->entitled()) {
            return false;
        }

        $form = $this->ulid !== null ? Form::query()->where('ulid', $this->ulid)->first() : null;
        if (($form === null && ($this->ulid !== null || Gate::denies('create', Form::class))) || ($form !== null && Gate::denies('update', $form))) {
            $this->toast(__('form_builder.toast_cannot'), 'error');

            return false;
        }

        if ($form === null && Form::query()->count() >= FormDraft::MAX_FORMS) {
            $this->toast(__('form_builder.forms_max', ['max' => FormDraft::MAX_FORMS]), 'error');

            return false;
        }
        $draft = $this->draft();
        $dropped = 0;
        try {
            if ($form !== null && $checked) {
                // the AI's version is right as it is: nothing to write
            } elseif ($form !== null && $this->translating()) {
                ['form' => $form, 'dropped' => $dropped] = app(SaveForm::class)->translate($form, $draft, $this->locale, $this->source, $this->choiceValues, $this->choiceSources, $this->saved);
            } else {
                $form = app(SaveForm::class)->handle($form, $draft, $this->locale);
            }
        } catch (NotifyEmailRefused $e) {
            // an address the free trial does not send to: said on the email field, nothing was saved
            $this->emailError = (string) __('form_builder.email_trial_member', ['email' => $e->email]);
            $this->toast($this->emailError, 'error');

            return false;
        } catch (InvalidArgumentException) {
            $this->toast(__('form_builder.toast_failed'), 'error');

            return false;
        }

        if ($this->ulid === null) {
            $this->ulid = $form->ulid;
            $this->isNew = false;
            $this->js('history.replaceState(history.state, "", '.Js::from(route('admin.form-builder.edit', $form->ulid)).')');
        }
        $this->touched = [];
        $this->removed = null;
        $form->load('fields');
        $shown = $draft;
        if ($this->translating()) {
            // this language as now stored: the main language's changes made since it opened come in,
            // so each line stays beside the choice it belongs to for the next save
            $draft = FormDraft::translation($form, $this->locale, $this->source);
            $this->fill($this->draftProps($draft));
            $this->saved = $draft;
            $draft = $this->draft();
        }
        $this->saved = $draft;
        $this->readSourceTexts($form);
        // the member has seen every text now stored: this version is no longer «AI vừa dịch — chưa kiểm»
        $seen = $this->writtenTexts($shown) === $this->writtenTexts($draft);
        if ($seen) {
            FormAiItem::forget($form->ulid, $this->locale);
        }
        $this->readLangBar($form);
        // (a version somebody else saved meanwhile is not marked any more: nothing to read again)
        $readNew = ! $seen && isset($this->aiMarks[$this->locale]);
        $notes = [];
        // a line typed for a choice the main language has removed meanwhile is not kept: say so
        if ($dropped > 0) {
            $notes[] = trans_choice('form_builder.toast_saved_dropped', $dropped, ['n' => $dropped, 'lang' => LangBar::name($this->source)]);
        }
        if ($readNew) {
            $notes[] = Cast::string(__('form_builder.toast_read_new'));
        }
        $notes === [] ? $this->toast(__('form_builder.toast_saved')) : $this->toast(implode(' ', $notes), 'info');

        return ! $checked || ! $readNew;
    }

    /** Whether the version open is one AI made, not saved since, with nothing changed: «Lưu» then says it was checked. */
    private function unchecked(): bool
    {
        return $this->ulid !== null && $this->translating() && isset($this->aiMarks[$this->locale]) && $this->changeCount() === 0;
    }

    /**
     * The texts $draft holds, by box; empty boxes and lines do not count.
     *
     * @param  Draft  $draft
     * @return array<string, string>
     */
    private function writtenTexts(array $draft): array
    {
        $texts = ['name' => $draft['name'], 'success' => $draft['success']];
        foreach ($draft['fields'] as $field) {
            $texts['label:'.$field['key']] = $field['label'];
            $texts['choices:'.$field['key']] = implode("\n", array_filter(explode("\n", $field['choices']), static fn (string $line): bool => $line !== ''));
        }
        ksort($texts);

        return array_filter($texts, static fn (string $text): bool => $text !== '');
    }

    /** «Bỏ thay đổi»: back to the form as last saved (a new form: its starting point). */
    public function resetChanges(): void
    {
        $this->fill($this->draftProps($this->saved));
        $this->touched = [];
        $this->removed = null;
        $this->emailError = '';
        $this->newEmail = '';
        $this->openKey = null;
    }

    /** The board's count of changes; a form not yet saved counts one more (it does not exist yet). */
    public function changeCount(): int
    {
        $a = $this->draft();
        $b = $this->saved;
        $n = $this->isNew ? 1 : 0;
        foreach (['name', 'success', 'emails', 'active', 'redirect'] as $k) {
            if (($a[$k] ?? null) !== ($b[$k] ?? null)) {
                $n++;
            }
        }
        $before = [];
        foreach ($b['fields'] as $f) {
            $before[$f['key']] = $f;
        }
        foreach ($a['fields'] as $f) {
            if (! isset($before[$f['key']]) || $before[$f['key']] !== $f) {
                $n++;
            }
            unset($before[$f['key']]);
        }
        $n += count($before);
        $keysA = array_column($a['fields'], 'key');
        $keysB = array_column($b['fields'], 'key');
        if (array_values(array_intersect($keysA, $keysB)) !== array_values(array_intersect($keysB, $keysA))) {
            $n++;
        }

        return $n;
    }

    public function render(): View
    {
        // The plan first, then the permission: either card, and no form is read.
        if (($locked = $this->lockedView()) !== null) {
            return $this->titled($locked);
        }

        $errors = $this->errorsByKey();
        $shown = array_intersect_key($errors, $this->touched + ['fields' => true]); // a form left with nothing to fill in says so at once
        $changes = $this->changeCount();
        $firstError = array_key_first($errors);
        $title = $this->isNew && $this->ulid === null ? __('form_builder.title_new') : __('form_builder.title_edit', ['name' => $this->translating() ? $this->sourceTexts['name'] : trim($this->saved['name'])]);
        $user = auth()->user();

        return $this->titled(view('admin::livewire.forms.editor', [
            'title' => $title,
            'changes' => $changes,
            'unchecked' => $this->unchecked(),
            'invalid' => count($errors),
            'shown' => $shown,
            'firstError' => $firstError,
            'kinds' => $this->kinds(),
            'icons' => self::KINDS,
            // the rows whose type list keeps «Tệp đính kèm» although no kind of file may be added now
            'fileRows' => array_flip(array_column(array_filter($this->fields, $this->keepsFile(...)), 'key')),
            'fileKinds' => FormFieldTypes::addableFileKinds(),
            'fileMaxMb' => LeadFileStorage::maxBytes() / (1024 * 1024),
            // the CV fields asking for a keeping period: key => whether the saved one is being changed
            'cvPeriods' => $this->cvPeriods(),
            'consentText' => $this->consentText(),
            // the head's ⋮ and its «Xóa» question
            'canDelete' => ! $this->system && Gate::allows('delete', Form::class),
            'support' => app(SupportSession::class)->active(),
            'cap' => FormList::LEAD_CAP,
            'sendLabel' => __('forms.submit_button', [], $this->locale),
            'privacyLabel' => __('forms.privacy_link', [], $this->locale),
            'thanksDefault' => __('form_builder.thanks_default', [], $this->locale),
            'leave' => trans_choice('form_builder.leave_body', $changes, ['n' => $changes]),
            // «Mở Trình dựng trang» opens the pages list, for a member who may open it
            'pagesHref' => Gate::allows('entries.view') ? route('admin.entries.index', ['section' => 'pages']) : null,
            'translating' => $this->translating(),
            'textDir' => StorefrontChrome::dir($this->locale),
            'langName' => LangBar::name($this->locale),
            'sharedWhy' => $this->translating() ? $this->sharedWhy() : '',
            'thanks' => $this->thanksView(),
            'aiSourceLine' => $this->aiSourceLine(),
            'langManage' => $this->langBar !== [] && $user instanceof User && $user->can('settings.manage') ? route('admin.settings.languages') : null,
        ]), $title);
    }

    /**
     * Each thing in error with the message under it and the field to focus, in the page's order.
     *
     * @return array<string, array{msg: string, id: string}>
     */
    private function errorsByKey(): array
    {
        if ($this->translating()) {
            return $this->translationErrors();
        }
        $out = [];
        $name = trim($this->name);
        if ($name === '') {
            $out['name'] = ['msg' => __('form_builder.name_error'), 'id' => 'bm-name'];
        } elseif (mb_strlen($name) > FormDraft::MAX_NAME) {
            $out['name'] = ['msg' => __('form_builder.too_long', ['max' => FormDraft::MAX_NAME]), 'id' => 'bm-name'];
        }
        if (! FormDraft::hasAnswerField(array_column($this->fields, 'type'))) {
            // the add button, or the message itself once the form holds the most fields
            $out['fields'] = ['msg' => __('form_builder.fields_none'), 'id' => count($this->fields) < FormDraft::MAX_FIELDS ? 'bm-add' : 'bm-add-err'];
        }
        $stored = null; // the saved form, read once and only when a box passes the limit
        foreach ($this->fields as $f) {
            $label = trim($f['label']);
            $lines = FormDraft::lines($f['choices']);
            $count = FormDraft::storedChoiceCount($f['choices'], $this->locale, function () use (&$stored, $f): array {
                $stored ??= $this->ulid !== null ? Form::query()->where('ulid', $this->ulid)->with('fields')->first() : null;
                $field = $stored?->fields->firstWhere('key', $f['key']);

                return $field === null ? [] : FormFieldTypes::choices($field);
            });
            $msg = match (true) {
                $label === '' => ['msg' => __('form_builder.field_label_error'), 'id' => 'bm-l-'.$f['key']],
                mb_strlen($label) > FormDraft::MAX_NAME => ['msg' => __('form_builder.too_long', ['max' => FormDraft::MAX_NAME]), 'id' => 'bm-l-'.$f['key']],
                FormFieldTypes::isChoice($f['type']) && $lines === [] => ['msg' => __('form_builder.choices_error'), 'id' => 'bm-o-'.$f['key']],
                FormFieldTypes::isChoice($f['type']) && ($count > FormDraft::MAX_CHOICES || array_filter($lines, fn (string $l): bool => mb_strlen($l) > FormDraft::MAX_NAME) !== []) => ['msg' => __('form_builder.choices_long', ['n' => FormDraft::MAX_CHOICES, 'max' => FormDraft::MAX_NAME]), 'id' => 'bm-o-'.$f['key']],
                default => null,
            };
            if ($msg !== null) {
                $out['f:'.$f['key']] = $msg;
            }
            if ($this->needsPeriod($f)) {
                $out['k:'.$f['key']] = ['msg' => __('form_builder.cv_keep_error'), 'id' => 'bm-k-'.$f['key']];
            }
        }
        if (mb_strlen(trim($this->success)) > FormDraft::MAX_SUCCESS) {
            $out['success'] = ['msg' => __('form_builder.too_long', ['max' => FormDraft::MAX_SUCCESS]), 'id' => 'bm-thx'];
        }
        if ($this->afterPage) {
            $page = trim($this->thanksPage);
            if ($page === '') {
                $out['redirect'] = ['msg' => __('form_builder.thanks_page_error'), 'id' => 'bm-thp'];
            } elseif ($page !== ($this->saved['redirect'] ?? null) && $this->thanksPageState($page)['state'] !== 'live') {
                // a page chosen now must be one a visitor can open; one already saved may stay while other changes are saved
                $out['redirect'] = ['msg' => __('form_builder.thanks_page_only'), 'id' => 'bm-thp'];
            }
        }

        return $out;
    }

    /** @return Draft */
    private function draft(): array
    {
        return [
            'name' => trim($this->name),
            'success' => trim($this->success),
            'active' => $this->active,
            'emails' => $this->emails,
            'redirect' => $this->afterPage ? trim($this->thanksPage) : null,
            'fields' => array_map(fn (array $f): array => $this->fileSettings([
                'key' => Cast::string($f['key']),
                'type' => Cast::string($f['type']),
                'label' => trim(Cast::string($f['label'])),
                'required' => Cast::bool($f['required']),
                'choices' => ! FormFieldTypes::isChoice(Cast::string($f['type'])) ? '' : implode("\n", $this->translating()
                    ? FormDraft::translatedLines(Cast::string($f['choices']))
                    : FormDraft::lines(Cast::string($f['choices']), unique: false)), // repeats kept: two choices can show the same words
                'accept' => Cast::string($f['accept']),
                'max_files' => Cast::int($f['max_files']),
                'keep_months' => CvKeepingPeriod::months($f['keep_months'] ?? null),
            ]), $this->fields),
        ];
    }

    /**
     * @param  Draft  $draft
     * @return array<string, mixed>
     */
    private function draftProps(array $draft): array
    {
        return ['name' => $draft['name'], 'success' => $draft['success'], 'active' => $draft['active'], 'emails' => $draft['emails'], 'fields' => $draft['fields'],
            'afterPage' => ($draft['redirect'] ?? null) !== null, 'thanksPage' => $draft['redirect'] ?? ''];
    }

    /**
     * The page $ulid names, whatever its state: `live` (a page of this website visitors can open), `off` (not
     * published, or `shut`: published with no version visitors can open), `gone` (in the Trash, another kind of entry or another website's: nothing of this site).
     * Looked up once per request, whoever asks (the check on save, the picker, the notes).
     *
     * @return array{state: string, entry: Entry|null}
     */
    private function thanksPageState(string $ulid): array
    {
        if (isset($this->pageStates[$ulid])) {
            return $this->pageStates[$ulid];
        }
        $entry = Entry::query()->withTrashed()->where('ulid', $ulid)->where('type', 'page')
            ->with(['translations' => fn ($q) => $q->select(['id', 'entry_id', 'locale', 'title', 'status'])])->first();
        $state = match (true) {
            $entry === null || $entry->trashed() => 'gone',
            // live with no version visitors can open is off too: they are shown the fallback sentence
            $entry->status !== 'published', app(PublicVersions::class)->insteadOfDefault($entry) === [] => 'off',
            default => 'live',
        };

        return $this->pageStates[$ulid] = ['state' => $state, 'entry' => $state === 'gone' ? null : $entry];
    }

    /** A page's title in the website's main language, else the language open, else any. */
    private function pageTitle(Entry $entry): string
    {
        $titles = $entry->translations->pluck('title', 'locale');

        return Cast::string($titles[$this->source] ?? $titles[$this->locale] ?? $titles->first() ?? '');
    }

    /**
     * What the «Trang cảm ơn» picker and its notes show, only in page mode. Up to THANKS_PICKER_MAX published
     * pages: a select of all of them, each as «title — address» in the main language, the chosen page put
     * first whatever its state. Past that: a search (ThanksPageSearch) in their place. The chosen page's
     * address is given in the language open. The published pages are found by the (site_id, type, status)
     * index; no index serves a recency order, so the newest are picked from that one website's published
     * pages, and one more than the select holds is read to know which of the two to show.
     *
     * The search is asked again on every update of the editor while a text is in its box, so the list never
     * shows a page renamed, unpublished or added meanwhile as it was before; ThanksPageSearch bounds what
     * that costs whatever the website holds.
     *
     * @return array{options: list<array{ulid: string, title: string, disabled: bool}>, search: array{chosen: array{title: string, path: string|null}|null, rows: list<array{ulid: string, title: string, path: string|null}>, query: string, more: bool, partial: bool}|null, state: string, shut: bool, title: string, path: string|null, missing: bool}|null
     */
    private function thanksView(): ?array
    {
        if (! $this->afterPage) {
            return null;
        }
        $chosen = trim($this->thanksPage);
        $current = $chosen !== '' ? $this->thanksPageState($chosen) : ['state' => '', 'entry' => null];
        $pages = app(PublicVersions::class)->open(Entry::query()->where('type', 'page'))
            ->orderByDesc('updated_at')->orderByDesc('id')->limit(self::THANKS_PICKER_MAX + 1)->get(['id', 'ulid', 'status']);
        $many = $pages->count() > self::THANKS_PICKER_MAX;
        $query = SearchQuery::from($this->thanksSearch);
        $found = $many ? app(ThanksPageSearch::class)->find($query, self::THANKS_FOUND_MAX) : null;
        $shown = match (true) {
            ! $many => $pages,
            $found !== null => $found['pages'],
            default => $pages->take(self::THANKS_RECENT),
        };
        if ($found === null) {
            $shown->load(['translations' => fn ($q) => $q->select(['id', 'entry_id', 'locale', 'title'])]);
        }
        $titles = [];
        foreach ($shown as $page) {
            $titles[$page->ulid] = $this->pageTitle($page);
        }
        $chosenLive = $current['state'] === 'live' && $current['entry'] !== null;
        $links = app(PageLinks::class);
        $mainPaths = $links->paths(array_values(array_unique([...array_keys($titles), ...($chosenLive ? [$chosen] : [])])), $this->source);

        // published still, with no version visitors can open: it never stopped, so it is not said to have
        $shut = $current['state'] === 'off' && $current['entry']?->status === 'published';
        // the chosen page as it is named whatever its state: published, not open to visitors, or deleted
        $chosenTitle = match (true) {
            $chosen === '' => null,
            $chosenLive => $this->pageTitle($current['entry']),
            $current['entry'] !== null && $current['state'] === 'off' => (string) __($shut ? 'form_builder.thanks_page_shut_option' : 'form_builder.thanks_page_off_option', ['title' => $this->pageTitle($current['entry'])]),
            default => (string) __('form_builder.thanks_page_gone_option'),
        };

        $options = [];
        $search = null;
        if ($many) {
            $rows = [];
            foreach ($titles as $ulid => $title) {
                $rows[] = ['ulid' => $ulid, 'title' => $title, 'path' => $mainPaths[$ulid] ?? null];
            }
            $search = [
                'chosen' => $chosenTitle === null ? null : ['title' => $chosenTitle, 'path' => $chosenLive ? ($mainPaths[$chosen] ?? null) : null],
                'rows' => $rows,
                'query' => $found === null ? '' : $query->text,
                'more' => $found !== null && $found['more'],
                'partial' => $found !== null && $found['partial'],
            ];
        } else {
            foreach ($titles as $ulid => $title) {
                $options[$ulid] = ['ulid' => $ulid, 'title' => isset($mainPaths[$ulid]) ? $title.' — '.$mainPaths[$ulid] : $title, 'disabled' => false];
            }
            // the chosen page leads the list, as the board shows it
            if ($chosenTitle !== null) {
                $lead = $chosenLive && isset($options[$chosen]) ? $options[$chosen] : ['ulid' => $chosen, 'title' => $chosenTitle, 'disabled' => ! $chosenLive];
                unset($options[$chosen]);
                $options = [$chosen => $lead] + $options;
            }
        }
        $path = null;
        $missing = false;
        if ($chosenLive) {
            $own = $this->locale === $this->source ? ($mainPaths[$chosen] ?? null) : ($links->paths([$chosen], $this->locale)[$chosen] ?? null);
            // a page the open language has no version of: its main-language address is shown, and the note says so
            $missing = $own === null;
            $path = $own ?? ($this->translating() ? ($mainPaths[$chosen] ?? null) : null);
        }

        return [
            'options' => array_values($options),
            'search' => $search,
            'state' => $current['state'],
            'shut' => $shut,
            'title' => $current['entry'] !== null ? $this->pageTitle($current['entry']) : '',
            'path' => $path,
            'missing' => $missing,
        ];
    }

    /**
     * The kinds of field offered here: every one, the file type only while the website may newly add
     * some kind of file (a row that is or was a file field keeps it in its own type list: keepsFile).
     *
     * @return array<string, string>
     */
    private function kinds(): array
    {
        return FormFieldTypes::addableFileKinds() === [] ? array_diff_key(self::KINDS, [FormFieldTypes::FILE => true]) : self::KINDS;
    }

    /**
     * Whether $field is, or was when last saved, a file field: its type list keeps the file type even
     * while the website may take no kind of file (a field kept with its kind, shown as it is; choosing
     * the type again for it is allowed). Not behind config('forms.attachments_by_plan') on purpose: keeping
     * a field's own kind is a fix that holds with the switch either way.
     *
     * @param  DraftField  $field
     */
    private function keepsFile(array $field): bool
    {
        return $field['type'] === FormFieldTypes::FILE || $this->savedKind($field['key']) !== null;
    }

    /** The kind the field of $key had when last saved, if it was a file field. */
    private function savedKind(string $key): ?string
    {
        foreach ($this->saved['fields'] as $f) {
            if ($f['key'] === $key && $f['type'] === FormFieldTypes::FILE) {
                return $f['accept'];
            }
        }

        return null;
    }

    /**
     * $field with its file settings made whole: a file field gets a kind it may have (unless it has one,
     * the kind it was saved with, else the first the website takes) and 1 to 5 files (3 unless set), a CV
     * field the keeping period chosen for it, if any; any other field '', 0 and none.
     *
     * @param  DraftField  $field
     * @return DraftField
     */
    private function fileSettings(array $field): array
    {
        if ($field['type'] !== FormFieldTypes::FILE) {
            return [...$field, 'accept' => '', 'max_files' => 0, 'keep_months' => null];
        }
        $kinds = FormFieldTypes::addableFileKinds();
        $saved = $this->savedKind($field['key']);
        $accept = in_array($field['accept'], $kinds, true) || $field['accept'] === $saved
            ? $field['accept']
            : ($saved ?? $kinds[0] ?? FormFieldTypes::DEFAULT_KIND);
        $max = (int) $field['max_files'];

        return [
            ...$field,
            'accept' => $accept,
            'max_files' => $max >= 1 && $max <= FormFieldTypes::MAX_FILES ? $max : FormFieldTypes::DEFAULT_MAX_FILES,
            'keep_months' => $accept === CvKeepingPeriod::KIND ? CvKeepingPeriod::months($field['keep_months'] ?? null) : null,
        ];
    }

    /**
     * Whether $field takes CVs and has no keeping period chosen: such a form is not saved (SaveForm).
     *
     * @param  DraftField  $field
     */
    private function needsPeriod(array $field): bool
    {
        return $field['type'] === FormFieldTypes::FILE && $field['accept'] === CvKeepingPeriod::KIND
            && CvKeepingPeriod::required() && CvKeepingPeriod::months($field['keep_months'] ?? null) === null;
    }

    /**
     * The fields that show «Thời hạn giữ CV», none while the platform takes no CV: key => whether the
     * period now chosen is another one than the form was saved with.
     *
     * @return array<string, bool>
     */
    private function cvPeriods(): array
    {
        if (! CvKeepingPeriod::required()) {
            return [];
        }
        $saved = array_column($this->saved['fields'], 'keep_months', 'key');
        $out = [];
        foreach ($this->fields as $f) {
            if ($f['type'] === FormFieldTypes::FILE && $f['accept'] === CvKeepingPeriod::KIND) {
                $months = CvKeepingPeriod::months($f['keep_months'] ?? null);
                $before = $saved[$f['key']] ?? null;
                $out[$f['key']] = $months !== null && $before !== null && $months !== $before;
            }
        }

        return $out;
    }

    /**
     * The consent box's sentence as the website shows it for this draft, in the language open: with a CV
     * field, how long a CV is kept follows it (the shortest period of its CV fields), or where to choose it.
     */
    private function consentText(): string
    {
        $keys = $this->cvPeriods();
        if ($keys === []) {
            return $this->consentLabel;
        }
        $months = CvKeepingPeriod::shortest(array_map(
            fn (array $f): ?int => isset($keys[$f['key']]) ? CvKeepingPeriod::months($f['keep_months'] ?? null) : null,
            $this->fields,
        ));
        $kept = $months === null ? (string) __('form_builder.cv_kept_none', [], $this->locale) : CvKeepingPeriod::sentence($months, $this->locale);

        return trim($this->consentLabel.' '.$kept);
    }

    private function indexOf(string $key): ?int
    {
        foreach ($this->fields as $i => $f) {
            if ($f['key'] === $key) {
                return $i;
            }
        }

        return null;
    }

    /** Another language than the site's main one is open: only its texts are edited. */
    private function translating(): bool
    {
        return $this->locale !== $this->source;
    }

    /** Why a shared setting is locked here: where to change it (the editors' words). */
    private function sharedWhy(): string
    {
        return Cast::string(__('entries.ed.shared_guard', ['lang' => LangBar::name($this->source)]));
    }

    /**
     * In another language than the main one, what every language shares is not changed (its controls
     * are locked there, so only a hand-made request gets here): say where it is changed. Returns
     * whether it refused.
     */
    private function sharedRefused(): bool
    {
        if (! $this->translating()) {
            return false;
        }
        $this->toast($this->sharedWhy(), 'error');

        return true;
    }

    /**
     * The errors of another language's texts: none is required (an empty one shows the main
     * language's), each keeps its length, and a choices box never has more lines than its field
     * has choices.
     *
     * @return array<string, array{msg: string, id: string}>
     */
    private function translationErrors(): array
    {
        $out = [];
        if (mb_strlen(trim($this->name)) > FormDraft::MAX_NAME) {
            $out['name'] = ['msg' => __('form_builder.too_long', ['max' => FormDraft::MAX_NAME]), 'id' => 'bm-name'];
        }
        foreach ($this->fields as $f) {
            $lines = FormDraft::translatedLines($f['choices']);
            $choices = count($this->choiceValues[$f['key']] ?? []);
            $msg = match (true) {
                mb_strlen(trim($f['label'])) > FormDraft::MAX_NAME => ['msg' => __('form_builder.too_long', ['max' => FormDraft::MAX_NAME]), 'id' => 'bm-l-'.$f['key']],
                FormFieldTypes::isChoice($f['type']) && count($lines) > $choices => ['msg' => trans_choice('form_builder.choices_count_error', $choices, ['n' => $choices, 'lang' => LangBar::name($this->source)]), 'id' => 'bm-o-'.$f['key']],
                FormFieldTypes::isChoice($f['type']) && array_filter($lines, fn (string $l): bool => mb_strlen($l) > FormDraft::MAX_NAME) !== [] => ['msg' => __('form_builder.too_long', ['max' => FormDraft::MAX_NAME]), 'id' => 'bm-o-'.$f['key']],
                default => null,
            };
            if ($msg !== null) {
                $out['f:'.$f['key']] = $msg;
            }
        }
        if (mb_strlen(trim($this->success)) > FormDraft::MAX_SUCCESS) {
            $out['success'] = ['msg' => __('form_builder.too_long', ['max' => FormDraft::MAX_SUCCESS]), 'id' => 'bm-thx'];
        }

        return $out;
    }

    /** The main language's texts of $form (its fields loaded), as they are stored, and its choice values with their main-language labels. */
    private function readSourceTexts(Form $form): void
    {
        $source = FormDraft::fromForm($form, $this->source);
        $this->sourceTexts = [
            'name' => $source['name'],
            'success' => $source['success'],
            'labels' => array_column($source['fields'], 'label', 'key'),
            'choices' => array_column($source['fields'], 'choices', 'key'),
        ];
        $this->choiceValues = [];
        $this->choiceSources = [];
        foreach ($form->fields as $field) {
            if ($field->key !== Form::CONSENT_KEY && FormFieldTypes::isChoice($field->type)) {
                $choices = FormFieldTypes::choices($field);
                $this->choiceValues[$field->key] = array_column($choices, 'value');
                $this->choiceSources[$field->key] = array_map(fn (array $c): string => FormDraft::own($c['label'], $this->source), $choices);
            }
        }
    }

    /**
     * The language bar of a saved form on a site with more than one language: each language's state
     * from what $form (its fields loaded) has written in it (FormLangStates), each opening this editor
     * in that language (the main one without `?locale=`); with the AI button and the words it would use.
     */
    private function readLangBar(Form $form): void
    {
        $languages = app(SiteLocale::class);
        $enabled = $languages->enabled();
        if (count($enabled) < 2) {
            $this->langBar = [];
            $this->aiBar = [];
            $this->aiMarks = [];

            return;
        }
        $states = FormLangStates::read($form, $this->source, $enabled);
        $rows = [];
        foreach ($enabled as $code) {
            $rows[$code] = ['done' => $code === $this->source ? $states['total'] : $states['done'][$code], 'mark' => null, 'live' => false];
        }
        $ulid = $form->ulid;
        $source = $this->source;
        $others = array_values(array_diff($enabled, [$source]));
        $this->aiMarks = FormAiItem::marks($ulid, $others);
        $this->langBar = LangBar::items($rows, $enabled, $source, $languages->public(), $this->locale, $states['total'],
            static fn (string $code): string => route('admin.form-builder.edit', ['ulid' => $ulid] + ($code !== $source ? ['locale' => $code] : [])),
            array_keys($this->aiMarks));
        // for who may change this form (asked only while AI is on)
        $this->aiBar = $this->readAiBar(fn (): bool => Gate::allows('update', $form), $this->langBar, missing: FormAiItem::costs($form, $source, $others));
    }

    /**
     * The line under the bar on the main language while AI can fill the others (board 15): it ends with the
     * button instead of typing them in. Null: the shared bar's own line.
     */
    private function aiSourceLine(): ?string
    {
        // the words are read only while AI is on, the plan gives it and this member may change the form
        if ($this->translating() || ($this->aiBar['quota'] ?? null) === null || ($this->aiBar['left'] ?? 0) <= 0) {
            return null;
        }
        $others = count($this->langBar) - 1;
        $short = count(array_filter($this->langBar, static fn (array $l): bool => ! $l['source'] && $l['done'] < $l['total']));

        return trans_choice('form_builder.ai.n_source', $others, ['lang' => LangName::short($this->source), 'count' => $others])
            .($short > 0 ? ' '.Cast::string(__('admin.lb.n_source_missing', ['count' => $short])) : '');
    }

    /** The form open in this editor as stored in the current website (404 when it is not there), its fields too. */
    private function storedForm(): Form
    {
        return $this->stored ??= Form::query()->where('ulid', (string) $this->ulid)->with('fields')->firstOrFail();
    }

    /** «Dịch bằng AI» (TranslatesWithAi): the gate of a save of the stored form. */
    private function aiAuthorize(): void
    {
        abort_unless($this->entitled(), 403);
        $this->ulid === null ? $this->authorize('create', Form::class) : $this->authorize('update', $this->storedForm());
    }

    private function aiClosed(): null
    {
        return null; // a plan opens or closes the forms as a whole: aiAuthorize() asks it
    }

    private function aiItem(): AiTranslatable
    {
        return new FormAiItem($this->storedForm());
    }

    private function aiUnsaved(): bool
    {
        return $this->changeCount() > 0;
    }

    private function aiEditUrl(string $code): string
    {
        return route('admin.form-builder.edit', ['ulid' => $this->ulid, 'locale' => $code]);
    }

    private function aiRefreshBar(): void
    {
        // read again: the run just wrote it
        $this->stored = null;
        $this->readLangBar($this->storedForm());
    }

    /** Board 15 draws «Dịch — đang khóa» while the plan gives no AI words and no paid lot is live. */
    private function aiLockable(): bool
    {
        return true;
    }

    /** A form has no «Dịch lại bản X»: AI fills only what a language misses. */
    private function aiAgainEffect(string $code, ?Model $item = null): string
    {
        return '';
    }

    private function aiAgainNote(bool $done, string $effect): string
    {
        return '';
    }

    private function aiAgainNoteIcon(string $effect): string
    {
        return '';
    }

    private function toast(string $message, string $tone = 'success'): void
    {
        // «Hoàn tác» belongs to the message on the screen: the caller that offers it says so after this
        $this->removed = null;
        $this->switchUndo = null;
        $this->toastMsg = $message;
        $this->toastTone = $tone;
        $this->toastSeq++;
    }

    private function mayAskToDelete(string $ulid): bool
    {
        return $ulid === $this->ulid; // this editor deletes only the form it has open
    }

    private function deleted(string $message, bool $later): void
    {
        // «Đang xóa…» tells what goes on after this: it stays until it is read
        $this->leaveForList(['text' => $message] + ($later ? $this->untilClosed() : []));
    }

    private function formGone(): void
    {
        $this->leaveForList([
            'text' => (string) __('form_builder.toast_gone'),
            'icon' => Blade::render('<x-bs-admin::icon name="ri-error-warning" class="size-4" />'),
        ] + $this->untilClosed());
    }

    /** @return array{stay: true, close: string} a message on the next screen that stays until it is closed */
    private function untilClosed(): array
    {
        return ['stay' => true, 'close' => (string) __('admin.close')];
    }

    /**
     * To the list, where the message is shown. The draft goes with the form, so the unsaved-changes
     * guard lets go (bsLeaveTo).
     *
     * @param  array{text: string, icon?: string, stay?: bool, close?: string}  $toast
     */
    private function leaveForList(array $toast): void
    {
        $this->skipRender();
        $this->js('window.bsLeaveTo('.Js::encode(route('admin.form-builder.index')).', '.Js::encode($toast).')');
    }

    private function switchOff(string $ulid): void
    {
        // a switch the member had not touched comes back on; an unsaved one comes back as it was drawn
        $draft = $this->active === $this->saved['active'] || $this->active;
        if ($this->setStatus($ulid, false) === true) {
            $this->switchUndo = $draft;
        }
    }

    /**
     * The form's switch written at once, as on the list; the draft's switch follows, so nothing counts as
     * changed. Returns what the switch was, or null when nothing was written.
     */
    private function setStatus(string $ulid, bool $active): ?bool
    {
        $form = $this->writable($ulid);
        if ($form === null) {
            return null;
        }
        $before = $form->status === 'active';
        if (! app(SetFormStatus::class)->handle($form, $active)) {
            $this->formGone();

            return null;
        }
        $this->active = $this->saved['active'] = $active;
        $this->toast((string) __($active ? 'form_builder.toast_on' : 'form_builder.toast_off', ['name' => $this->nameOf($form)]));

        return $before;
    }

    private function titled(View $view, ?string $title = null): View
    {
        $view->title($title ?? __('form_builder.title'));

        return $view;
    }
}
