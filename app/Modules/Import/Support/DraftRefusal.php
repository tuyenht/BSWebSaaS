<?php

declare(strict_types=1);

namespace App\Modules\Import\Support;

use App\Modules\Cms\Exceptions\EntryCapReachedException;
use App\Modules\Cms\Exceptions\EntryLanguageRejectedException;
use App\Modules\Cms\Exceptions\PageMoveRejectedException;
use App\Modules\Cms\Exceptions\SectionReadOnlyException;
use App\Modules\Import\Enums\ImportProblem;
use App\Modules\Import\Exceptions\ImportRefused;
use App\Modules\Shared\Support\Cast;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

/** Why a page or post was not written: the code a program acts on and the sentence the member reads. */
final readonly class DraftRefusal
{
    public function __construct(public ImportProblem $code, public string $sentence) {}

    /**
     * $language: the item was one more language of a draft. A category that draft lacks is then not the
     * item's to give, so it is not called the item's category.
     */
    public static function of(AuthorizationException|ValidationException|PageMoveRejectedException|EntryLanguageRejectedException|ImportRefused $refused, bool $language = false): self
    {
        return match (true) {
            $refused instanceof ImportRefused => new self($refused->problem, $refused->getMessage()),
            $refused instanceof ValidationException => new self(
                self::fields(array_keys($refused->errors()), $language),
                implode(' ', array_unique(Cast::strings(Arr::flatten($refused->errors())))),
            ),
            $refused instanceof PageMoveRejectedException => match ($refused->reason) {
                'too_deep' => new self(ImportProblem::FieldsInvalid, (string) __('entries.move_depth_page')),
                'parent_home' => new self(ImportProblem::FieldsInvalid, (string) __('entries.move_refused_parent_home')),
                default => new self(ImportProblem::ParentMissing, (string) __('entries.ed.par_gone')),
            },
            $refused instanceof EntryLanguageRejectedException => match ($refused->reason) {
                'gone' => new self(ImportProblem::DraftDeleted, $refused->userMessage()),
                'trashed' => new self(ImportProblem::DraftInTrash, $refused->userMessage()),
                'language_exists' => new self(ImportProblem::LanguageMismatch, $refused->userMessage()),
                'subpage_scheduled' => new self(ImportProblem::Forbidden, $refused->userMessage()),
                default => new self(ImportProblem::EntryLive, $refused->userMessage()),
            },
            $refused instanceof EntryCapReachedException, $refused instanceof SectionReadOnlyException => new self(ImportProblem::PlanFull, $refused->getMessage()),
            default => new self(ImportProblem::Forbidden, $refused->getMessage()),
        };
    }

    /** @param  list<array-key>  $fields  the fields refused */
    private static function fields(array $fields, bool $language): ImportProblem
    {
        return match (true) {
            in_array('locale', $fields, true) => ImportProblem::LanguageOff,
            $fields === ['category_id'] && ! $language => ImportProblem::CategoryInvalid,
            default => ImportProblem::FieldsInvalid,
        };
    }
}
