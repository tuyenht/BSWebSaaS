<?php

namespace App\Modules\Forms\Actions;

use App\Modules\Forms\Models\Form;
use App\Modules\Shared\Support\Cast;

/**
 * Idempotently seed the lead-capture contact form (key 'contact') + its fields for the CURRENT
 * site (caller is inside the tenant context → site_id is stamped + RLS-scoped). Shared by
 * ProvisionSite (every new site, owner as recipient) and SeedAnVinhContent (An Vinh, business
 * inbox). Anchored on the unique (site_id, key) and each field's (form_id, key) — a re-run never
 * duplicates and never clobbers a tenant's later-customized recipients.
 *
 * A new form gets name and phone first, then email, message and the consent box, with an example in
 * the empty name, phone, email and message fields; an existing form keeps its order and its examples
 * (a field added later takes its default place, a default field without an example gets one).
 *
 * The default wording (form name, thank-you sentence, field labels and examples) is written in every interface
 * language, so a visitor reading the site in English sees English labels. A form created before
 * that — Vietnamese only — gets its missing languages filled on the next run; a language the site
 * already has is never rewritten.
 */
final class EnsureContactForm
{
    /**
     * The default fields, their wording keyed by the lang/*.json entry it comes from. Name and phone
     * share the first row, the email takes the next with the "at least one" hint under it.
     */
    private const array FIELDS = [
        ['key' => 'name', 'type' => 'text', 'label' => 'forms.lead_field_name', 'is_required' => true, 'sort_order' => 1],
        ['key' => 'phone', 'type' => 'tel', 'label' => 'forms.lead_field_phone', 'is_required' => false, 'sort_order' => 2],
        ['key' => 'email', 'type' => 'email', 'label' => 'forms.lead_field_email', 'is_required' => false, 'sort_order' => 3],
        ['key' => 'message', 'type' => 'textarea', 'label' => 'forms.lead_field_message', 'is_required' => true, 'sort_order' => 4],
        // Personal data is collected only with the visitor's explicit agreement; the ticked
        // sentence is stored with the lead as the evidence (SubmitForm).
        ['key' => 'consent', 'type' => 'checkbox', 'label' => 'forms.consent_label', 'is_required' => true, 'sort_order' => 5],
    ];

    /** The example shown inside an empty field of a new form, keyed like FIELDS' labels. */
    private const array PLACEHOLDERS = [
        'name' => 'forms.placeholder_name',
        'phone' => 'forms.placeholder_phone',
        'email' => 'forms.placeholder_email',
        'message' => 'forms.placeholder_message',
    ];

    /**
     * @param  list<string>  $notifyEmails  lead-notification recipients (set on first creation)
     */
    public function handle(array $notifyEmails): Form
    {
        $form = Form::query()->firstOrCreate(
            ['key' => 'contact'],
            [
                'name' => $this->inEveryLanguage('forms.contact_form_name'),
                'success_message' => $this->inEveryLanguage('forms.submit_success'),
                'notify_emails' => $notifyEmails,
                'status' => 'active',
            ],
        );

        // A form changed on the «Biểu mẫu» screen is the site's own: its fields and wording stay as the
        // site left them (a field it removed is not brought back); only the consent box is kept, and a
        // default field still under its default label gets the example it lacks (that screen does not
        // edit examples, so a missing one was never the site's choice).
        if (self::isEdited($form)) {
            $this->ensureConsent($form);
            $this->fillMissingExamples($form, onlyUnderDefaultLabel: true);

            return $form;
        }

        foreach (self::FIELDS as $field) {
            $placeholder = isset(self::PLACEHOLDERS[$field['key']]) ? ['placeholder' => $this->inEveryLanguage(self::PLACEHOLDERS[$field['key']])] : [];
            $form->fields()->firstOrCreate(['key' => $field['key']], [...$field, 'label' => $this->inEveryLanguage($field['label']), 'options' => $placeholder]);
        }

        $this->fillMissingLanguages($form);

        return $form;
    }

    /**
     * Give $form its consent box when it has none (the platform's sentence in every interface
     * language, required, after its last field). Every form a visitor fills in ends with one.
     */
    public function ensureConsent(Form $form): void
    {
        $form->fields()->firstOrCreate(['key' => Form::CONSENT_KEY], [
            'type' => 'checkbox',
            'label' => $this->inEveryLanguage('forms.consent_label'),
            'is_required' => true,
            'sort_order' => Cast::int($form->fields()->max('sort_order')) + 1,
        ]);
    }

    /** Whether the form was changed on the «Biểu mẫu» screen (SaveForm marks it). */
    public static function isEdited(Form $form): bool
    {
        return (Cast::arr($form->settings)['edited'] ?? false) === true;
    }

    /**
     * Rewrite the consent box's sentence from the current interface translations. The sentence is
     * the platform's legal wording, not the site's copy, so a reworded version (after a legal
     * review) has to reach every site; handle() never rewrites an existing field. Leads keep the
     * sentence the visitor actually ticked (SubmitForm stores it), so earlier evidence stays as is.
     *
     * @return bool whether the stored sentence changed
     */
    public function refreshConsentLabel(Form $form): bool
    {
        $field = $form->fields()->where('key', Form::CONSENT_KEY)->first();
        if ($field === null) {
            return false;
        }

        $label = $this->inEveryLanguage('forms.consent_label');
        $stored = $field->label;
        ksort($stored);
        if ($stored === $label) {
            return false;
        }

        $field->update(['label' => $label]);

        return true;
    }

    /**
     * Add the languages the default wording is missing — form name, thank-you sentence and the
     * default fields' labels — keeping every language the site already has exactly as written.
     */
    private function fillMissingLanguages(Form $form): void
    {
        $name = $this->withMissing($form->name, 'forms.contact_form_name');
        $success = $this->withMissing($form->success_message, 'forms.submit_success');
        if ($name !== null || $success !== null) {
            $form->update(array_filter(['name' => $name, 'success_message' => $success], static fn (?array $value): bool => $value !== null));
        }

        $defaults = array_column(self::FIELDS, 'label', 'key');
        foreach ($form->fields()->whereIn('key', array_keys($defaults))->get() as $field) {
            $label = $this->withMissing($field->label, $defaults[$field->key]);
            if ($label !== null) {
                $field->update(['label' => $label]);
            }
        }

        $this->fillMissingExamples($form, onlyUnderDefaultLabel: false);
    }

    /**
     * Give each default field the example languages it has none of (a form made before its example
     * existed), keeping every example the site already has word for word. A blank example counts as
     * none; an example that is not a per-language list is the site's own and stays. With
     * $onlyUnderDefaultLabel, a field the site relabelled (any language differing from the default
     * label, or written in a language the defaults have no wording for) or turned into another kind of
     * field is left alone: the default example may not fit what it now asks for.
     */
    private function fillMissingExamples(Form $form, bool $onlyUnderDefaultLabel): void
    {
        $labels = array_column(self::FIELDS, 'label', 'key');
        $types = array_column(self::FIELDS, 'type', 'key');
        foreach ($form->fields()->whereIn('key', array_keys(self::PLACEHOLDERS))->get() as $field) {
            if ($onlyUnderDefaultLabel) {
                $default = $this->inEveryLanguage($labels[$field->key]);
                $label = Cast::arr($field->label);
                // another kind of field, or a label in a language the defaults have no wording for
                if ($field->type !== $types[$field->key] || array_diff_key($label, $default) !== []) {
                    continue;
                }
                $own = array_intersect_key($label, $default);
                $shared = array_intersect_key($default, $own);
                ksort($own);
                ksort($shared);
                if ($own !== $shared) {
                    continue;
                }
            }
            $options = Cast::arr($field->options);
            $current = $options['placeholder'] ?? [];
            if (! is_array($current)) {
                continue;
            }
            $kept = array_filter($current, static fn (mixed $text): bool => is_string($text) && trim($text) !== '');
            $placeholder = $this->withMissing($kept, self::PLACEHOLDERS[$field->key]);
            if ($placeholder !== null) {
                $field->update(['options' => [...$options, 'placeholder' => $placeholder]]);
            }
        }
    }

    /**
     * $current plus the languages of $key it lacks, or null when it lacks none.
     *
     * @return array<string, string>|null
     */
    private function withMissing(mixed $current, string $key): ?array
    {
        $current = Cast::arr($current);
        $merged = $current + $this->inEveryLanguage($key);
        ksort($merged);

        return count($merged) === count($current) ? null : array_map(static fn (mixed $text): string => Cast::string($text), $merged);
    }

    /**
     * A per-locale label map from the interface translations (lang/*.json), so a visitor reading
     * the site in any of those languages sees the sentence in it.
     *
     * @return array<string, string>
     */
    private function inEveryLanguage(string $key): array
    {
        $labels = [];
        foreach (glob(lang_path('*.json')) ?: [] as $file) {
            $locale = basename($file, '.json');
            $labels[$locale] = (string) __($key, [], $locale);
        }
        ksort($labels);

        return $labels;
    }
}
