<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Forms;

use App\Modules\Admin\Support\Ai\AiFillsMissing;
use App\Modules\Admin\Support\Ai\AiTranslatable;
use App\Modules\Admin\Support\Ai\AiTranslationRun;
use App\Modules\Admin\Support\Ai\AiWordQuota;
use App\Modules\Admin\Support\Ai\AiWriteRefused;
use App\Modules\Admin\Support\Ai\SiteTranslationBrief;
use App\Modules\Admin\Support\LangBar;
use App\Modules\Forms\Actions\SaveForm;
use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormField;
use App\Modules\Forms\Support\FormDraft;
use App\Modules\Forms\Support\FormFieldTypes;
use App\Modules\Forms\Support\FormLangStates;
use App\Modules\Shared\Ai\TranslationContext;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PlainText;
use App\Modules\Tenancy\Context\SiteLocale;
use InvalidArgumentException;

/**
 * One form as «Dịch bằng AI» fills its other languages (board 15, Ai\AiTranslationRun): its name, its
 * thank-you sentence, each field's label and each choice of a choice field, every one a text of its own.
 * Only a text the main language has and the version misses is sent and written. Never the consent box
 * (the platform's sentence) nor anything every language shares (emails, thank-you page, kinds, order).
 *
 * The version is stored the way the member's own «Lưu» in that language stores it (SaveForm::translate,
 * with its log entry), under the form's row lock: visitors read it at once, as they read any saved form.
 * A text the AI did not answer stays empty, so visitors keep reading the main language there. A version
 * that already holds a text over its box's limit is refused before the call (unstorable()). Until that
 * version is saved from an editor that shows all its texts, with or without an edit, it is marked «AI vừa
 * dịch — chưa kiểm».
 *
 * @phpstan-import-type Saved from AiTranslatable
 * @phpstan-import-type Segment from AiTranslatable
 * @phpstan-import-type Written from AiTranslatable
 */
final readonly class FormAiItem implements AiFillsMissing
{
    private const array WORDS = [
        'source' => 'form_builder.ai.err_source',
        'long' => 'form_builder.ai.err_long',
        'size' => 'form_builder.ai.err_size',
        'filled' => 'form_builder.ai.none',
        'left' => 'form_builder.ai.r_left',
        'cut' => 'form_builder.ai.r_cut',
        'short' => '',
    ];

    public function __construct(private Form $form) {}

    /**
     * The AI words each version of $codes still needs, by language, from $form as loaded (its fields
     * too): what one part of a run would send, counted as the run counts it.
     *
     * @param  list<string>  $codes
     * @return array<string, int>
     */
    public static function costs(Form $form, string $from, array $codes): array
    {
        $missing = self::missingOf($form, $from, $codes);
        $costs = [];
        foreach ($codes as $code) {
            $costs[$code] = AiWordQuota::words(array_values(array_unique(array_column($missing[$code]['segments'] ?? [], 'text'))));
        }

        return $costs;
    }

    public function fields(): array
    {
        return []; // every text is one of missing()'s, stored only when it came back translated
    }

    public function lines(): array
    {
        return [];
    }

    public function saved(string $from): ?array
    {
        return $this->missing($from, [''])[''] ?? null; // no version is '': everything the main language has
    }

    public function missing(string $from, array $codes): array
    {
        $form = $this->stored();

        return $form === null ? [] : self::missingOf($form, $from, $codes);
    }

    public function unstorable(string $from, array $codes): array
    {
        $form = $this->stored();
        if ($form === null) {
            return [];
        }
        // each text by language, the name of its box in the editor and the most characters it stores
        $boxes = [
            [$form->name, Cast::string(__('form_builder.name_label')), FormDraft::MAX_NAME],
            [$form->success_message, Cast::string(__('form_builder.success_label')), FormDraft::MAX_SUCCESS],
        ];
        foreach ($form->fields as $field) {
            if ($field->key === Form::CONSENT_KEY) {
                continue;
            }
            $label = FormDraft::own($field->label, $from);
            $box = $label !== '' ? $label : Cast::string(__('form_builder.field_unnamed'));
            $boxes[] = [$field->label, $box, FormDraft::MAX_NAME];
            foreach (FormFieldTypes::isChoice($field->type) ? FormFieldTypes::choices($field) : [] as $choice) {
                $boxes[] = [$choice['label'], $box, FormDraft::MAX_NAME];
            }
        }
        $refused = [];
        foreach ($codes as $code) {
            foreach ($boxes as [$map, $box, $max]) {
                if (mb_strlen(FormDraft::own($map, $code)) > $max) {
                    $refused[$code] = Cast::string(__('form_builder.ai.err_held', ['lang' => LangBar::name($code), 'box' => $box, 'max' => $max]));

                    break;
                }
            }
        }

        return $refused;
    }

    public function filled(): array
    {
        $form = $this->stored();
        if ($form === null) {
            return [];
        }
        $languages = app(SiteLocale::class);
        $source = $languages->default();
        $codes = $languages->enabled();
        $states = FormLangStates::read($form, $source, $codes);
        $missing = self::missingOf($form, $source, $codes);
        $filled = [];
        foreach ($codes as $code) {
            $filled[$code] = ($missing[$code]['segments'] ?? []) === [] ? $states['done'][$code] : 0;
        }

        return $filled;
    }

    public function partKey(string $to): string
    {
        return 'form:'.$this->form->id.':'.$to;
    }

    public function context(string $from, string $to, array $fields, array $texts): TranslationContext
    {
        // a form stands on a page of the website; its short texts have no role of their own there
        $site = app(SiteTranslationBrief::class)->site($from, $to);

        return new TranslationContext(kind: 'page', brand: $site['brand'], targetBrand: $site['targetBrand'],
            tagline: $site['tagline'], about: $site['about']);
    }

    public function writable(array $segment, string $answer): bool
    {
        return PlainText::hasVisible($answer);
    }

    public function lock(): void
    {
        Form::query()->whereKey($this->form->id)->lockForUpdate()->value('id');
    }

    public function writeRefusal(array $codes): ?string
    {
        // a form is never scheduled; one deleted while the AI worked, or whose leads are being deleted before
        // it (hidden from this query), takes no version
        return Form::query()->whereKey($this->form->id)->exists() ? null : Cast::string(__('admin.ai_form.gone'));
    }

    public function replaceRefusal(string $to): string
    {
        return 'entries.ai.err_language'; // the editor offers no «Dịch lại bản X»: only what is missing is filled
    }

    public function version(string $to): string
    {
        $form = $this->stored();

        return AiTranslationRun::fingerprint([$form?->getAttributes(), ...array_map(static fn (FormField $field): array => $field->getAttributes(), array_values($form?->fields->all() ?? []))]);
    }

    public function write(string $from, string $to, array $saved, array $values, array $byId, int $fieldsDone, bool $replace = false): array
    {
        // the form as stored now, under its row lock: what the version holds is kept, an answer fills what
        // it misses, and each choice keeps its place beside the choice it names
        $form = $this->stored() ?? throw new AiWriteRefused(Cast::string(__('admin.ai_form.gone')));
        $cut = 0;
        $text = static function (string $id, string $held, int $max) use ($byId, &$cut): string {
            if ($held !== '' || ! isset($byId[$id])) {
                return $held;
            }
            $whole = $id === 'success' ? PlainText::lines($byId[$id]) : PlainText::singleLine($byId[$id]);
            $kept = AiTranslationRun::fit($whole, $max);
            $cut += $kept !== $whole ? 1 : 0;

            return $kept;
        };

        $draft = FormDraft::translation($form, $to, $from);
        $draft['name'] = $text('name', $draft['name'], FormDraft::MAX_NAME);
        $draft['success'] = $text('success', $draft['success'], FormDraft::MAX_SUCCESS);
        $byKey = $form->fields->keyBy('key');
        $choiceValues = [];
        $choiceSources = [];
        foreach ($draft['fields'] as $i => $f) {
            $key = $f['key'];
            $draft['fields'][$i]['label'] = $text('label:'.$key, $f['label'], FormDraft::MAX_NAME);
            $field = $byKey->get($key);
            if ($field === null || ! FormFieldTypes::isChoice($field->type)) {
                continue;
            }
            $lines = [];
            foreach (FormFieldTypes::choices($field) as $choice) {
                $lines[] = $text('choice:'.$key.':'.$choice['value'], FormDraft::own($choice['label'], $to), FormDraft::MAX_NAME);
                $choiceValues[$key][] = $choice['value'];
                $choiceSources[$key][] = FormDraft::own($choice['label'], $from);
            }
            $draft['fields'][$i]['choices'] = implode("\n", $lines);
        }

        try {
            app(SaveForm::class)->translate($form, $draft, $to, $from, $choiceValues, $choiceSources);
        } catch (InvalidArgumentException $e) {
            // the version now holds what its box cannot store (unstorable() found nothing before the call):
            // the member's own save would be refused too
            throw new AiWriteRefused(Cast::string(__('form_builder.toast_failed')), previous: $e);
        }

        return [
            'head' => Cast::string(__('entries.ai.r_prose', ['lang' => LangBar::name($to), 'texts' => count($byId)])),
            'left' => count($saved['segments']) - count($byId),
            'tail' => [],
            'cut' => $cut,
        ];
    }

    public function words(string $what): string
    {
        return self::WORDS[$what] ?? 'entries.ai.err_failed';
    }

    public function markKey(int $siteId, string $locale): string
    {
        return self::markKeyOf($siteId, $this->form->ulid, $locale);
    }

    /**
     * The «AI vừa dịch» marks of one form's versions, by language: the source language and the report.
     *
     * @param  list<string>  $locales
     * @return array<string, array{from: string, lines: list<string>}>
     */
    public static function marks(string $ulid, array $locales): array
    {
        return AiTranslationRun::marks(static fn (int $siteId, string $locale): string => self::markKeyOf($siteId, $ulid, $locale), $locales);
    }

    /** The version was saved from the editor: it is no longer «AI vừa dịch — chưa kiểm». */
    public static function forget(string $ulid, string $locale): void
    {
        AiTranslationRun::forget(static fn (int $siteId, string $locale): string => self::markKeyOf($siteId, $ulid, $locale), $locale);
    }

    private static function markKeyOf(int $siteId, string $ulid, string $locale): string
    {
        return "form-ai-translated:v1:{$siteId}:{$ulid}:{$locale}";
    }

    /** The form and its fields as the database holds them now; null once it is gone. */
    private function stored(): ?Form
    {
        return Form::query()->whereKey($this->form->id)->with('fields')->first();
    }

    /**
     * What each version of $codes misses of the texts $form (its fields loaded) has in $from; empty when
     * the form has no name in $from.
     *
     * @param  list<string>  $codes
     * @return array<string, Saved>
     */
    private static function missingOf(Form $form, string $from, array $codes): array
    {
        if (FormDraft::own($form->name, $from) === '') {
            return [];
        }
        /** @var array<string, mixed> $texts the texts by language, by id */
        $texts = ['name' => $form->name, 'success' => $form->success_message];
        foreach ($form->fields as $field) {
            if ($field->key === Form::CONSENT_KEY) {
                continue;
            }
            $texts['label:'.$field->key] = $field->label;
            foreach (FormFieldTypes::isChoice($field->type) ? FormFieldTypes::choices($field) : [] as $choice) {
                $texts['choice:'.$field->key.':'.$choice['value']] = $choice['label'];
            }
        }
        $missing = [];
        foreach ($codes as $code) {
            $segments = [];
            foreach ($texts as $id => $map) {
                $source = FormDraft::own($map, $from);
                if (PlainText::hasVisible($source) && FormDraft::own($map, $code) === '') {
                    $segments[] = ['id' => $id, 'type' => 'text', 'text' => $source];
                }
            }
            $missing[$code] = ['fields' => [], 'body' => [], 'segments' => $segments];
        }

        return $missing;
    }
}
