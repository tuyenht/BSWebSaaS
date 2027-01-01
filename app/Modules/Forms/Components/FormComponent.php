<?php

namespace App\Modules\Forms\Components;

use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormField;
use App\Modules\Forms\Support\CvKeepingPeriod;
use App\Modules\Forms\Support\FormDraft;
use App\Modules\Forms\Support\FormFieldTypes;
use App\Modules\Forms\Support\LeadFileStorage;
use App\Modules\Shared\Contracts\Component;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\LeadForms;
use App\Modules\Shared\Support\PreviewMode;
use App\Modules\Shared\Support\TurnstileHosts;
use App\Modules\Theme\Chrome\BranchMap;
use App\Modules\Theme\Components\SectionProps;

/**
 * Data-bound page component: embeds a lead-capture form (resolved by key within the current site,
 * RLS) into a Page-JSON page — e.g. the contact / quote form on /lien-he alongside the NAP block.
 * The view renders the form's fields, a hidden honeypot, and (only when configured, and only on a host
 * the platform's widget serves) the Turnstile widget; the success / error state is read from the session by the view. In the admin's preview of a
 * page (PreviewMode) the form is drawn switched off: no address to send to, no Turnstile, no outcome. Fail-safe: an
 * unknown/inactive form_key yields a null action so the view renders nothing (the block-type
 * allow-list already gates rendering).
 */
final class FormComponent implements Component
{
    /** The form a block without a key shows. */
    public const string DEFAULT_KEY = 'contact';

    /** What the id of every form's block starts with. */
    public const string ID_PREFIX = 'lf-';

    /** A prop no page can save: the ulid of the form to show, for a place that points at a form and not at its key. */
    public const string BY_ULID = 'form_ulid';

    /**
     * What a form of the footer adds to the address it is sent to: which of them it is (`ft`, `ft2`…), as the
     * page's body may hold the same form. In the address and not in a field: a post over PHP's size limit
     * arrives with no fields at all. No form field can have this name: theirs start with a letter.
     */
    public const string FROM = '_from';

    /** The id a form's block prints (sections/form): the key reduced to [a-z0-9_]. */
    public static function domId(string $key): string
    {
        return self::ID_PREFIX.trim((string) preg_replace('/[^a-z0-9]+/', '_', mb_strtolower($key)), '_');
    }

    public function view(): string
    {
        return 'theme::sections.form';
    }

    /**
     * The name a sent form goes by in the session, so only the form that was used shows what came of it: its
     * key, after the place it stands in when that is the footer.
     */
    public static function sentName(string $key, mixed $from): string
    {
        return is_string($from) && preg_match('/\Aft[2-9]?\z/', $from) === 1 ? $from.':'.$key : $key;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function schema(): array
    {
        return [
            'form_key' => ['type' => 'text', 'default' => self::DEFAULT_KEY, 'translate' => false],
            // The form's title on this page; empty means the form's own name.
            'heading' => ['type' => 'text'],
            // Optional, opt-in: a line under the heading, and a map that puts the form in a card beside it.
            'description' => ['type' => 'textarea'],
            'map_embed' => ['type' => 'url'],
            // Where the map beside the form comes from: the address above (embed, the default) or the site's
            // branches and factories, drawn with a chooser (branches).
            'map_source' => ['type' => 'enum', 'options' => SectionProps::MAP_SOURCES, 'default' => 'embed'],
        ];
    }

    /**
     * @param  array<string, mixed>  $props
     * @return array<string, mixed>
     */
    public function data(array $props): array
    {
        $key = is_string($props['form_key'] ?? null) && $props['form_key'] !== '' ? $props['form_key'] : self::DEFAULT_KEY;

        $ulid = $props[self::BY_ULID] ?? null;

        $form = LeadForms::closed() ? null : Form::query()
            ->where(is_string($ulid) ? 'ulid' : 'key', is_string($ulid) ? strtoupper($ulid) : $key)
            ->where('status', 'active')
            ->with('fields')
            ->first();

        $locale = app()->getLocale();
        $preview = PreviewMode::on();
        // Only fields a visitor can answer: the lead request validates and keeps exactly these.
        $fields = $form?->fields->filter(FormFieldTypes::isCollectable(...))->values();
        $cvMonths = CvKeepingPeriod::shortest($fields?->map(CvKeepingPeriod::of(...))->all() ?? []);
        $cvKept = CvKeepingPeriod::sentence($cvMonths);

        return [
            'props' => $props,
            'action' => $form !== null ? '/forms/'.$form->key : null,
            'locale' => $locale,
            'heading' => $form !== null ? SectionProps::text($props, 'heading', $this->localized($form->name, $locale)) : '',
            'fields' => $fields?->map(fn (FormField $field): array => [
                'key' => $field->key,
                'type' => $field->type,
                // the consent box says how long a CV is kept after its own sentence, as SubmitForm keeps it with the lead
                'label' => trim($this->localized($field->label, $locale).($field->key === Form::CONSENT_KEY ? ' '.$cvKept : '')),
                'is_required' => $field->is_required,
                'choices' => FormFieldTypes::isChoice($field->type) ? FormFieldTypes::choiceLabels($field, $locale) : [],
                'placeholder' => $this->localized(Cast::arr($field->options)['placeholder'] ?? null, $locale),
                // a file field: its kind, the input's `accept`, how many files it takes and how large, and its hint's wording
                'file_kind' => $field->type === FormFieldTypes::FILE ? FormFieldTypes::fileKind($field) : '',
                'accept' => $field->type === FormFieldTypes::FILE ? FormFieldTypes::accept(FormFieldTypes::fileKind($field)) : '',
                'max_files' => $field->type === FormFieldTypes::FILE ? FormFieldTypes::maxFiles($field) : 0,
                'max_bytes' => $field->type === FormFieldTypes::FILE ? LeadFileStorage::maxBytes() : 0,
                'file_hint' => $field->type === FormFieldTypes::FILE ? $this->fileHint($field) : '',
                // a CV field: the months just said, posted back with the lead (CvKeepingPeriod::POSTED)
                'keep_months' => CvKeepingPeriod::of($field) === null ? null : $cvMonths,
            ])->all() ?? [],
            'branchMap' => SectionProps::choice($props, 'map_source', SectionProps::MAP_SOURCES) === 'branches'
                ? app(BranchMap::class)->forForm($locale, $props)
                : [],
            'callLink' => BranchMap::callLink(),
            'callLine' => BranchMap::callLine(),
            // Only on a host the platform's Turnstile widget serves; a customer's own domain gets no widget.
            'turnstileSiteKey' => $preview || ! TurnstileHosts::covers(request()->getHost()) ? '' : Cast::string(config('services.turnstile.site_key')),
            'preview' => $preview,
        ];
    }

    /** «STEP, IGES, DWG, DXF, PDF · tối đa 3 tệp, mỗi tệp 20 MB», in the page's language. */
    private function fileHint(FormField $field): string
    {
        $max = FormFieldTypes::maxFiles($field);

        return trans_choice('forms.file_hint', $max, [
            'types' => __('forms.file_types.'.FormFieldTypes::fileKind($field)),
            'count' => $max,
            'mb' => LeadFileStorage::maxBytes() / (1024 * 1024),
        ]);
    }

    /**
     * Pick the value for the active locale from a per-locale JSONB map (site default language fallback).
     */
    private function localized(mixed $value, string $locale): string
    {
        return FormDraft::text($value, $locale);
    }
}
