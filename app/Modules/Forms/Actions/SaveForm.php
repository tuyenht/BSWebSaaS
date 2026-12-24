<?php

declare(strict_types=1);

namespace App\Modules\Forms\Actions;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Forms\Exceptions\CvPeriodMissing;
use App\Modules\Forms\Exceptions\NotifyEmailRefused;
use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormField;
use App\Modules\Forms\Support\CvKeepingPeriod;
use App\Modules\Forms\Support\FormDraft;
use App\Modules\Forms\Support\FormFieldTypes;
use App\Modules\Forms\Support\LeadFileKinds;
use App\Modules\Forms\Support\NotifyRecipients;
use App\Modules\Shared\Support\Cast;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * «Lưu» on the «Biểu mẫu» editor: writes one form draft (FormDraft) in $locale — a new form when
 * $form is null. The draft's texts replace that language only; the other languages and the settings the editor does not show stay. Fields are matched by key: a kept field is updated
 * in place (its leads keep their answers), a new key is a new field, a key left out is removed. The
 * consent box is never part of a draft: it is kept (or added) as the last field, as the platform
 * wrote it. The caller has checked the member may do this (FormPolicy) and validated the draft's
 * texts; this action still refuses a draft that could not be stored (unknown type, unusable or
 * repeated key, too many fields), so a crafted request never reaches the tables.
 *
 * A new form gets a key from its name (unique on the site); the key is what pages and the visitor's
 * browser use to send a lead, so it never changes afterwards.
 *
 * A file field keeps its kind in options.accept and its most files in validation.max_files; a kind
 * the website may not newly give a field (FormFieldTypes::addableFileKinds: the platform's
 * config('forms.file_kinds'), the plan's forms.attachments whatever config('forms.attachments_by_plan')
 * says) is refused unless the field already had it. A CV field keeps its period in validation.keep_months;
 * while the platform takes CVs, one without a period throws CvPeriodMissing and nothing is written (while
 * CVs are off such a field stays as it is: neither drawn nor collected). A field of another kind has none.
 *
 * On the free trial every address the form's lead notices go to must be a verified email of a member of
 * the website (NotifyRecipients), checked in the transaction that writes them; a refused one throws
 * NotifyEmailRefused and nothing is written. Every other plan takes any well-formed address.
 *
 * @phpstan-import-type Draft from FormDraft
 * @phpstan-import-type DraftField from FormDraft
 */
final readonly class SaveForm
{
    public function __construct(
        private EnsureContactForm $consent,
        private NotifyRecipients $recipients,
    ) {}

    /**
     * @param  Draft  $draft
     */
    public function handle(?Form $form, array $draft, string $locale): Form
    {
        $this->check($draft, $form, $locale);

        return DB::transaction(function () use ($form, $draft, $locale): Form {
            $created = $form === null;
            $refused = $this->recipients->firstRefused($draft['emails']);
            if ($refused !== null) {
                throw new NotifyEmailRefused($refused);
            }
            if ($form === null) {
                if (Form::query()->count() >= FormDraft::MAX_FORMS) {
                    throw new InvalidArgumentException('The site holds the most forms it may.');
                }
                $form = $this->create($draft, $locale);
            } else {
                $form = Form::query()->whereKey($form->getKey())->lockForUpdate()->firstOrFail();
                $success = Cast::arr($form->success_message);
                if ($draft['success'] !== '') {
                    $success[$locale] = $draft['success'];
                } else {
                    unset($success[$locale]);
                }
                $form->update([
                    'name' => [...Cast::arr($form->name), $locale => $draft['name']],
                    'success_message' => $success,
                    'notify_emails' => $draft['emails'],
                    'settings' => [...self::withRedirect(Cast::arr($form->settings), $draft), 'edited' => true],
                    'status' => $draft['active'] ? 'active' : 'disabled',
                ]);
            }

            $this->saveFields($form, $draft['fields'], $locale);

            Audit::record('forms.form.saved', [
                'auditable_type' => Form::class,
                'auditable_id' => $form->id,
                'meta' => ['key' => $form->key, 'created' => $created, 'fields' => count($draft['fields']), 'status' => $form->status],
            ]);

            return $form;
        });
    }

    /**
     * «Lưu» on the editor open in $locale, a language other than the site's main one: writes that
     * language's texts only — the form's name and thank-you sentence, each field's label and its
     * choices' labels. A text left empty removes that language's version, so visitors read the main
     * language there. Nothing shared by every language changes: the switch, the emails, which fields
     * there are, their kinds, order and settings, and the consent box. A field of the draft the form
     * no longer has is skipped (its typed choice lines count as dropped).
     *
     * A choices box holds one line per value in $choiceValues[field key] (the choices as they were
     * when the editor read them): line n is the label of the choice of value n, wherever that choice
     * stands now. So when the main language reorders or removes choices while this language is open,
     * no line lands on another choice: a removed choice's line is dropped, and a choice added since
     * keeps what it has. $choiceSources[field key][n] is the main language's label value n had then:
     * a choice of that value whose main-language label is no longer that one is another choice that
     * took a retired value again, so its line is dropped too. A box with more lines than those values
     * is refused (the caller says so first).
     *
     * $before is the version as the editor opened it, its choice lines beside the same values: only the
     * texts that differ from it are written (each choice line a text of its own), an emptied one removed,
     * and every other text stays as stored now, filled meanwhile by someone else or not. Without it the
     * whole draft is written.
     *
     * Returns the form as stored and how many typed choice lines were dropped that way.
     *
     * @param  Draft  $draft
     * @param  array<string, list<string>>  $choiceValues
     * @param  array<string, list<string>>  $choiceSources
     * @param  Draft|null  $before
     * @return array{form: Form, dropped: int}
     */
    public function translate(Form $form, array $draft, string $locale, string $source, array $choiceValues, array $choiceSources, ?array $before = null): array
    {
        if (mb_strlen($draft['name']) > FormDraft::MAX_NAME || mb_strlen($draft['success']) > FormDraft::MAX_SUCCESS || count($draft['fields']) > FormDraft::MAX_FIELDS) {
            throw new InvalidArgumentException('A text cannot be stored.');
        }

        return DB::transaction(function () use ($form, $draft, $locale, $source, $choiceValues, $choiceSources, $before): array {
            $form = Form::query()->whereKey($form->getKey())->lockForUpdate()->firstOrFail();
            $form->update([
                'name' => self::withText($form->name, $locale, $draft['name'], $before['name'] ?? null),
                'success_message' => self::withText($form->success_message, $locale, $draft['success'], $before['success'] ?? null),
                'settings' => [...Cast::arr($form->settings), 'edited' => true],
            ]);

            /** @var array<string, FormField> $existing */
            $existing = $form->fields()->get()->keyBy('key')->all();
            $opened = array_column($before['fields'] ?? [], null, 'key');
            $dropped = 0;
            foreach ($draft['fields'] as $f) {
                $field = $existing[$f['key']] ?? null;
                if ($field === null || $f['key'] === Form::CONSENT_KEY) {
                    $dropped += count(array_filter(FormDraft::translatedLines($f['choices']), fn (string $l): bool => $l !== ''));

                    continue;
                }
                if (mb_strlen($f['label']) > FormDraft::MAX_NAME) {
                    throw new InvalidArgumentException('A field label cannot be stored.');
                }
                $changes = ['label' => self::withText($field->label, $locale, $f['label'], $opened[$f['key']]['label'] ?? null)];
                if (FormFieldTypes::isChoice($field->type)) {
                    $choices = FormFieldTypes::choices($field);
                    $written = $choiceValues[$f['key']] ?? [];
                    $sources = $choiceSources[$f['key']] ?? [];
                    $lines = FormDraft::translatedLines($f['choices']);
                    if (count($lines) > count($written) || array_filter($lines, fn (string $l): bool => mb_strlen($l) > FormDraft::MAX_NAME) !== []) {
                        throw new InvalidArgumentException('The choices cannot be stored.');
                    }
                    $openedLines = isset($opened[$f['key']]) ? FormDraft::translatedLines($opened[$f['key']]['choices']) : null;
                    $kept = [];
                    foreach ($choices as $n => $choice) {
                        $at = array_search($choice['value'], $written, true);
                        if ($at !== false && ($sources[$at] ?? null) === FormDraft::own($choice['label'], $source)) {
                            $choices[$n]['label'] = self::withText($choice['label'], $locale, $lines[$at] ?? '', $openedLines === null ? null : $openedLines[$at] ?? '');
                            $kept[$at] = true;
                        }
                    }
                    foreach ($lines as $at => $line) {
                        if ($line !== '' && ! isset($kept[$at])) {
                            $dropped++;
                        }
                    }
                    $changes['options'] = [...Cast::arr($field->options), 'choices' => $choices];
                } else {
                    // the main language made it a kind without choices meanwhile: the typed lines have no choice to land on
                    $dropped += count(array_filter(FormDraft::translatedLines($f['choices']), fn (string $l): bool => $l !== ''));
                }
                $field->update($changes);
            }

            Audit::record('forms.form.saved', [
                'auditable_type' => Form::class,
                'auditable_id' => $form->id,
                'meta' => ['key' => $form->key, 'created' => false, 'locale' => $locale],
            ]);

            return ['form' => $form, 'dropped' => $dropped];
        });
    }

    /**
     * $settings with the thank-you page the draft names: a ulid sets it, null removes it (the thank-you
     * sentence is shown on the page), a draft without the key leaves what is stored.
     *
     * @param  array<array-key, mixed>  $settings
     * @param  Draft  $draft
     * @return array<array-key, mixed>
     */
    private static function withRedirect(array $settings, array $draft): array
    {
        if (! array_key_exists('redirect', $draft)) {
            return $settings;
        }
        if ($draft['redirect'] === null) {
            unset($settings['redirect_entry']);
        } else {
            $settings['redirect_entry'] = $draft['redirect'];
        }

        return $settings;
    }

    /**
     * $map with $locale's version set to $text, or removed when $text is empty; as it is while $text is
     * still $before, the text the editor opened with (null: always written).
     *
     * @return array<string, string>
     */
    private static function withText(mixed $map, string $locale, string $text, ?string $before = null): array
    {
        $out = [];
        foreach (Cast::arr($map) as $code => $value) {
            $out[(string) $code] = Cast::string($value);
        }
        $text = trim($text);
        if ($before !== null && $text === trim($before)) {
            return $out;
        }
        if ($text === '') {
            unset($out[$locale]);
        } else {
            $out[$locale] = $text;
        }

        return $out;
    }

    /**
     * @param  list<DraftField>  $fields
     */
    private function saveFields(Form $form, array $fields, string $locale): void
    {
        /** @var array<string, FormField> $existing */
        $existing = $form->fields()->get()->keyBy('key')->all();

        foreach ($fields as $i => $draft) {
            $field = $existing[$draft['key']] ?? new FormField(['form_id' => $form->id, 'key' => $draft['key'], 'label' => [], 'options' => [], 'validation' => []]);
            $options = Cast::arr($field->options);
            $validation = Cast::arr($field->validation);
            if (FormFieldTypes::isChoice($draft['type'])) {
                $options['choices'] = FormDraft::choicesFrom($draft['choices'], $locale, FormFieldTypes::choices($field));
            } else {
                unset($options['choices']);
            }
            if ($draft['type'] === FormFieldTypes::FILE) {
                // a kind the website may not take (held back by the platform or not in its plan) may stay
                // on a field that has it, never be newly picked: the plan is asked even with the switch off
                $kept = $field->exists && $field->type === FormFieldTypes::FILE && FormFieldTypes::fileKind($field) === $draft['accept'];
                if (! $kept && ! in_array($draft['accept'], FormFieldTypes::addableFileKinds(), true)) {
                    throw new InvalidArgumentException('That kind of file is not taken.');
                }
                $options['accept'] = $draft['accept'];
                $validation['max_files'] = $draft['max_files'];
                $months = $draft['accept'] === CvKeepingPeriod::KIND ? CvKeepingPeriod::months($draft['keep_months'] ?? null) : null;
                if ($months !== null) {
                    $validation['keep_months'] = $months;
                } else {
                    unset($validation['keep_months']);
                }
            } else {
                unset($options['accept'], $validation['max_files'], $validation['keep_months']);
            }
            $field->fill([
                'type' => $draft['type'],
                'label' => [...Cast::arr($field->label), $locale => $draft['label']],
                'is_required' => $draft['required'],
                'options' => $options,
                'validation' => $validation,
                'sort_order' => $i + 1,
            ]);
            $field->save();
            unset($existing[$draft['key']]);
        }

        $consent = $existing[Form::CONSENT_KEY] ?? null;
        unset($existing[Form::CONSENT_KEY]);
        if ($existing !== []) {
            FormField::query()->whereIn('id', array_map(fn (FormField $f): int => $f->id, array_values($existing)))->delete();
        }

        if ($consent === null) {
            $this->consent->ensureConsent($form);
        } else {
            $consent->update(['sort_order' => count($fields) + 1, 'is_required' => true, 'type' => 'checkbox']);
        }
    }

    /**
     * @return list<array{value: string, label: array<string, string>}>
     */
    private function storedChoices(?Form $form, string $key): array
    {
        $field = $form?->fields()->where('key', $key)->first();

        return $field === null ? [] : FormFieldTypes::choices($field);
    }

    /**
     * @param  Draft  $draft
     */
    private function check(array $draft, ?Form $form, string $locale): void
    {
        if (count($draft['fields']) > FormDraft::MAX_FIELDS) {
            throw new InvalidArgumentException('Too many fields.');
        }
        if (! FormDraft::hasAnswerField(array_column($draft['fields'], 'type'))) {
            throw new InvalidArgumentException('A form needs a field besides tick boxes.');
        }
        $keys = [];
        foreach ($draft['fields'] as $field) {
            if (! in_array($field['type'], FormFieldTypes::STORED_TYPES, true)
                || ! FormFieldTypes::isUsableKey($field['key'])
                || $field['key'] === Form::CONSENT_KEY
                || isset($keys[$field['key']])
                || trim($field['label']) === '' || mb_strlen($field['label']) > FormDraft::MAX_NAME
                || (FormFieldTypes::isChoice($field['type']) && FormDraft::storedChoiceCount($field['choices'], $locale, fn (): array => $this->storedChoices($form, $field['key'])) > FormDraft::MAX_CHOICES)
                || array_filter(FormDraft::lines($field['choices']), fn (string $c): bool => mb_strlen($c) > FormDraft::MAX_NAME) !== []
                || ($field['type'] === FormFieldTypes::FILE && (! array_key_exists($field['accept'], LeadFileKinds::KINDS)
                    || $field['max_files'] < 1 || $field['max_files'] > FormFieldTypes::MAX_FILES))) {
                throw new InvalidArgumentException('A field cannot be stored.');
            }
            if ($field['type'] === FormFieldTypes::FILE && $field['accept'] === CvKeepingPeriod::KIND
                && CvKeepingPeriod::required() && CvKeepingPeriod::months($field['keep_months'] ?? null) === null) {
                throw new CvPeriodMissing($field['key']);
            }
            $keys[$field['key']] = true;
        }
        if (trim($draft['name']) === '' || mb_strlen($draft['name']) > FormDraft::MAX_NAME || mb_strlen($draft['success']) > FormDraft::MAX_SUCCESS) {
            throw new InvalidArgumentException('A form needs a name of a usable length.');
        }
        // the page itself is the caller's to check (it lives in another module); here only that a ulid is named
        if (($draft['redirect'] ?? null) !== null && preg_match('/^[0-9a-z]{26}$/i', $draft['redirect']) !== 1) {
            throw new InvalidArgumentException('A thank-you page is a page\'s ulid.');
        }
        if (count($draft['emails']) > FormDraft::MAX_EMAILS
            || count(array_unique(array_map(mb_strtolower(...), $draft['emails']))) !== count($draft['emails'])) {
            throw new InvalidArgumentException('Too many or repeated emails.');
        }
        foreach ($draft['emails'] as $email) {
            if (! FormDraft::isEmail($email)) {
                throw new InvalidArgumentException('An email cannot be stored.');
            }
        }
    }

    /**
     * The new form row. Two members saving a new form of the same name at once may pick the same
     * key: the one that loses the unique (site_id, key) check picks again (each try a savepoint).
     *
     * @param  Draft  $draft
     */
    private function create(array $draft, string $locale): Form
    {
        for ($try = 1; ; $try++) {
            try {
                return DB::transaction(fn (): Form => Form::query()->create([
                    'key' => $this->newKey($draft['name']),
                    'name' => [$locale => $draft['name']],
                    'success_message' => $draft['success'] !== '' ? [$locale => $draft['success']] : [],
                    'notify_emails' => $draft['emails'],
                    'settings' => [...self::withRedirect([], $draft), 'edited' => true],
                    'status' => $draft['active'] ? 'active' : 'disabled',
                ]));
            } catch (UniqueConstraintViolationException $e) {
                if ($try >= 3) {
                    throw $e;
                }
            }
        }
    }

    /**
     * A key for a new form from its name: lowercase letters, digits and dashes, unique on the site,
     * never the system contact form's key (a site that has not made that form yet keeps it free).
     */
    private function newKey(string $name): string
    {
        $base = Str::limit(Str::slug($name), 60, '') ?: 'bieu-mau';
        $base = rtrim($base, '-') ?: 'bieu-mau';
        // a form still being deleted (hidden by its scope) keeps its key until its row goes
        $taken = array_flip([...Cast::strings(Form::query()->withoutGlobalScope(Form::NOT_DELETING)->where('key', 'like', $base.'%')->limit(500)->pluck('key')->all()), Form::SYSTEM_KEY]);
        $key = $base;
        for ($n = 2; isset($taken[$key]); $n++) {
            $key = $base.'-'.$n;
        }

        return $key;
    }
}
