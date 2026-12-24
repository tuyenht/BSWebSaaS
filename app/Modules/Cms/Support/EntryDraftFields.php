<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Cms\Data\EntryDraftData;
use App\Modules\Cms\Data\EntryLanguageDraftData;
use App\Modules\Cms\Exceptions\EntryDraftTeamMismatchException;
use App\Modules\Cms\Validation\EntryContentRules;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\PlainText;
use Closure;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;

/**
 * What the two actions that write a draft without the form share (CreateEntryDraft: a new page or
 * post; AddEntryLanguageDraft: one more language of one): the member's rights read for the current
 * website, and one language's text cleaned, checked and laid out in its columns as the editor's save
 * does it. Holds no state.
 */
final readonly class EntryDraftFields
{
    public function __construct(private EntryContentRules $rules, private EntryProseBody $prose) {}

    /**
     * The gate that answers for $actor in website $siteId. Their roles and direct rights are read
     * again: those the User object loaded for another website would answer with that website's rights.
     *
     * @throws EntryDraftTeamMismatchException the permission team in use is not that website
     */
    public static function gateFor(User $actor, int $siteId): GateContract
    {
        $team = app(PermissionRegistrar::class)->getPermissionsTeamId();
        if ($team !== $siteId) {
            throw new EntryDraftTeamMismatchException($siteId, $team);
        }
        $actor->unsetRelation('roles')->unsetRelation('permissions');

        return Gate::forUser($actor);
    }

    /**
     * Every field that is not UTF-8 text refused under its key (the caller's bytes are never stored or
     * cleaned as text: the cleaning reads them as UTF-8 and would keep them as they are).
     *
     * @param  array<string, string|null>  $fields
     *
     * @throws ValidationException
     */
    public static function refuseBadEncoding(array $fields): void
    {
        $errors = [];
        foreach ($fields as $key => $value) {
            if ($value !== null && ! mb_check_encoding($value, 'UTF-8')) {
                $errors[$key] = __('entries.err_not_utf8');
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * One language's words, keyed by column: no control character is stored, the Google fields and the
     * cover's words are one line.
     *
     * @return array{title: string, slug: string, excerpt: string, seo_title: string, seo_description: string, cover_alt: string}
     */
    public function clean(EntryDraftData|EntryLanguageDraftData $data): array
    {
        return [
            'title' => PlainText::line($data->title),
            'slug' => PlainText::line($data->slug),
            'excerpt' => PlainText::lines($data->excerpt),
            'seo_title' => PlainText::singleLine($data->seoTitle),
            'seo_description' => PlainText::singleLine($data->seoDescription),
            'cover_alt' => PlainText::label($data->coverAlt),
        ];
    }

    /**
     * The body to store for a «Soạn thảo» text, sanitized.
     *
     * @return list<array{type: string, props: array<string, mixed>}>
     *
     * @throws ValidationException a picture that is not one of the website's library pictures
     */
    public function blocks(string $bodyHtml): array
    {
        $written = $this->prose->write(PlainText::lines($bodyHtml, trim: false), []);
        if ($written['foreign'] > 0) {
            throw ValidationException::withMessages(['body' => __('entries.ed.body_foreign_images', ['n' => $written['foreign']])]);
        }

        return $written['blocks'];
    }

    /**
     * The editor's rules on the cleaned words and the body, with the caller's own fields beside them.
     *
     * @param  array{title: string, slug: string, excerpt: string, seo_title: string, seo_description: string, cover_alt: string}  $text
     * @param  list<array{type: string, props: array<string, mixed>}>  $blocks
     * @param  array<string, mixed>  $values
     * @param  array<string, list<string|Closure>>  $rules
     * @param  array<string, mixed>  $messages
     *
     * @throws ValidationException keyed by column, every refusal of the body under `body`
     */
    public function check(array $text, array $blocks, array $values = [], array $rules = [], array $messages = []): void
    {
        $validator = Validator::make(
            ['title' => $text['title'], 'slug' => $text['slug'], 'blocks' => $blocks] + self::optional($text) + $values,
            [
                ...$this->rules->rules(),
                'cover_alt' => [
                    'nullable', 'string', 'max:'.EntryContentRules::COVER_ALT_MAX,
                    static function (string $attribute, mixed $value, Closure $fail): void {
                        if (is_string($value) && PlainText::hasMarkup($value)) {
                            $fail(__('entries.ed.cover_alt_markup'));
                        }
                    },
                ],
                ...$rules,
            ],
            [...$this->rules->messages(), 'cover_alt.max' => __('entries.ed.cover_alt_too_long'), ...$messages],
        );
        if ($validator->fails()) {
            throw ValidationException::withMessages(self::bodyKeyed($validator->errors()->messages()));
        }
    }

    /**
     * The columns of a language's draft row; the cover's words are kept only while there is a cover.
     *
     * @param  array{title: string, slug: string, excerpt: string, seo_title: string, seo_description: string, cover_alt: string}  $text
     * @param  list<array{type: string, props: array<string, mixed>}>  $blocks
     * @return array<string, mixed>
     */
    public static function columns(string $locale, array $text, array $blocks, bool $hasCover): array
    {
        return [
            'locale' => $locale,
            'title' => $text['title'],
            'slug' => $text['slug'],
            'body' => ['blocks' => $blocks],
            ...self::optional(['cover_alt' => $hasCover ? $text['cover_alt'] : ''] + $text),
            'focus_keyword' => null,
            'status' => 'draft',
        ];
    }

    /**
     * The optional words, null when empty.
     *
     * @param  array{excerpt: string, seo_title: string, seo_description: string, cover_alt: string, title?: string, slug?: string}  $text
     * @return array{excerpt: string|null, seo_title: string|null, seo_description: string|null, cover_alt: string|null}
     */
    private static function optional(array $text): array
    {
        return [
            'excerpt' => $text['excerpt'] !== '' ? $text['excerpt'] : null,
            'seo_title' => $text['seo_title'] !== '' ? $text['seo_title'] : null,
            'seo_description' => $text['seo_description'] !== '' ? $text['seo_description'] : null,
            'cover_alt' => $text['cover_alt'] !== '' ? $text['cover_alt'] : null,
        ];
    }

    /**
     * The rules' errors as the actions report them: the body is checked as its stored block list
     * (`blocks`, `blocks.*`), but the caller sent `bodyHtml`, so every one of those is said under `body`.
     *
     * @param  array<string, array<string>>  $errors
     * @return array<string, list<string>>
     */
    private static function bodyKeyed(array $errors): array
    {
        $keyed = [];
        foreach ($errors as $key => $messages) {
            $field = $key === 'blocks' || str_starts_with($key, 'blocks.') ? 'body' : $key;
            $keyed[$field] = [...($keyed[$field] ?? []), ...array_values($messages)];
        }

        return $keyed;
    }
}
