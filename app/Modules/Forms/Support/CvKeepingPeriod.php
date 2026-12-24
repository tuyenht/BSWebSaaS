<?php

declare(strict_types=1);

namespace App\Modules\Forms\Support;

use App\Modules\Forms\Models\FormField;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteTime;
use DateTimeInterface;
use Illuminate\Support\Carbon;

/**
 * How long a CV sent with a lead is kept: the one place that knows the periods a website may choose, where
 * a CV field holds its own (form_fields.validation.keep_months, beside max_files) and when a period ends.
 * A CV field without a period takes no CV: it is neither drawn nor collected (FormFieldTypes), and «Biểu
 * mẫu» does not save one while the platform takes CVs (SaveForm). Changing it changes nothing for a CV
 * already received, whose own period is on its row (StoreLeadFile).
 *
 * A visitor is held to what they read: the form posts the months it showed them (POSTED), and a CV is kept
 * for the smaller of that and the field's setting when it arrives (agreed()). The page is kept at the edge,
 * so one older than the setting is the ordinary case. The sentence they read about it (sentence()) stands
 * after the consent box's own, on the form and in the consent kept with the lead. It says one number, so
 * a form with several CV fields keeps every CV for the shortest of their periods (shortest()).
 */
final class CvKeepingPeriod
{
    /** The kind of file it applies to (LeadFileKinds::KINDS); no other kind has a period. */
    public const string KIND = 'cv';

    /** @var list<int> the periods in months, as form_submission_files_keep_check lists them */
    public const array MONTHS = [1, 3, 6, 12];

    /** The form's hidden values, one per CV field by its key: a name no field may take (FormFieldTypes::KEY_PATTERN). */
    public const string POSTED = '_cv_months';

    /** $value as one of MONTHS, a whole number or its plain digits (what a page posts); null for anything else. */
    public static function months(mixed $value): ?int
    {
        foreach (self::MONTHS as $months) {
            if ($value === $months || $value === (string) $months) {
                return $months;
            }
        }

        return null;
    }

    /** The period $field gives the CVs it receives; null when it is not a CV field or has none. */
    public static function of(FormField $field): ?int
    {
        return $field->type === FormFieldTypes::FILE && FormFieldTypes::fileKind($field) === self::KIND
            ? self::months(Cast::arr($field->validation)['keep_months'] ?? null)
            : null;
    }

    /**
     * How many months a CV sent through $field is kept, its sender having been shown $shown: the smaller of
     * the two. Null when the page showed none of MONTHS or the field has none: no CV is kept then.
     */
    public static function agreed(FormField $field, mixed $shown): ?int
    {
        $shown = self::months($shown);
        $set = self::of($field);

        return $shown === null || $set === null ? null : min($shown, $set);
    }

    /**
     * The one period of a form: the shortest of its CV fields'; null when none has one.
     *
     * @param  array<array-key, int|null>  $months  the period of each field, null for one without
     */
    public static function shortest(array $months): ?int
    {
        $months = array_filter($months);

        return $months === [] ? null : min($months);
    }

    /** What a visitor reads about it, in $locale (the page's language unless given); '' for a form that keeps no CV. */
    public static function sentence(?int $months, ?string $locale = null): string
    {
        return $months === null ? '' : trans_choice('forms.cv_kept', $months, ['count' => $months], $locale);
    }

    /** Whether the platform takes CVs (config('forms.file_kinds')), so that a CV field must have a period. */
    public static function required(): bool
    {
        return in_array(self::KIND, Cast::strings(config('forms.file_kinds')), true);
    }

    /**
     * The moment a CV sent at $sent is no longer kept: the same day of the month $months later on the
     * website's own calendar, or that month's last day when it is shorter (31/01 + 1 month = 28/02).
     */
    public static function endsAt(DateTimeInterface $sent, int $months): Carbon
    {
        return Carbon::instance($sent)->setTimezone(app(SiteTime::class)->zone())->addMonthsNoOverflow($months)->utc();
    }
}
