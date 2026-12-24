<?php

declare(strict_types=1);

use App\Modules\Forms\Actions\SaveForm;
use App\Modules\Forms\Exceptions\CvPeriodMissing;
use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormField;
use App\Modules\Forms\Support\CvKeepingPeriod;
use App\Modules\Forms\Support\FormDraft;
use App\Modules\Forms\Support\FormFieldTypes;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Carbon;

/*
 * A CV field says how many months a CV is kept: 1, 3, 6 or 12. While the platform takes CVs, a form with a
 * CV field that says none of them is not saved, and such a field is neither drawn nor collected. While it
 * does not, an old form with a CV field is saved as before.
 */

beforeEach(function (): void {
    seedTenancy();
    config(['forms.file_kinds' => ['cad', 'cv', 'img'], 'forms.attachments_by_plan' => false]);
    enableFormAttachments(1);
});

/** Saves a form with one file field and reads it back. @param array<string, mixed> $file */
function cksSave(?Form $form, array $file): FormField
{
    return app(Tenancy::class)->enter(1, function () use ($form, $file): FormField {
        $saved = app(SaveForm::class)->handle($form, [
            'name' => 'Tuyển dụng', 'success' => '', 'active' => true, 'emails' => [], 'redirect' => null,
            'fields' => [
                ['key' => 'name', 'type' => 'text', 'label' => 'Họ tên', 'required' => true, 'choices' => '', 'accept' => '', 'max_files' => 0, 'keep_months' => null],
                [...['key' => 'cv', 'type' => 'file', 'label' => 'CV', 'required' => false, 'choices' => '', 'accept' => 'cv', 'max_files' => 1], ...$file],
            ],
        ], 'vi');

        return FormField::query()->where('form_id', $saved->id)->where('key', 'cv')->firstOrFail();
    });
}

it('saves each period beside the number of files, gives it back to the editor, and collects the field', function (int $months): void {
    $field = cksSave(null, ['keep_months' => $months]);
    $draft = app(Tenancy::class)->enter(1, fn (): array => FormDraft::fromForm(Form::query()->with('fields')->findOrFail($field->form_id), 'vi'));

    expect($field->validation)->toEqual(['max_files' => 1, 'keep_months' => $months])
        ->and($draft['fields'][0]['keep_months'])->toBeNull()
        ->and($draft['fields'][1]['keep_months'])->toBe($months)
        ->and(app(Tenancy::class)->enter(1, fn (): bool => FormFieldTypes::isCollectable($field)))->toBeTrue();
})->with([1, 3, 6, 12]);

it('refuses a CV field without one of the four periods, naming the field, and writes nothing', function (mixed $months): void {
    $thrown = null;
    try {
        cksSave(null, ['keep_months' => $months]);
    } catch (CvPeriodMissing $e) {
        $thrown = $e;
    }

    expect($thrown?->field)->toBe('cv')
        ->and(app(Tenancy::class)->enter(1, fn (): int => Form::query()->count()))->toBe(0);
})->with(['none' => null, 'zero' => 0, 'not offered' => 2, 'too long' => 24, 'text' => 'mãi mãi', 'a decimal' => 3.0, 'signed' => '+3', 'a list' => [[3]]]);

it('drops the period with the kind, and asks for none on another kind', function (): void {
    $field = cksSave(null, ['keep_months' => 3]);
    $form = app(Tenancy::class)->enter(1, fn (): Form => Form::query()->findOrFail($field->form_id));

    expect(cksSave($form, ['accept' => 'cad', 'keep_months' => 3])->validation)->toBe(['max_files' => 1]);
    cksSave($form, ['keep_months' => 12]);
    expect(cksSave($form, ['type' => 'text', 'accept' => '', 'max_files' => 0, 'keep_months' => 12])->validation)->toBe([]);
});

it('neither draws nor collects a CV field that has no period', function (array $validation, bool $collected): void {
    $field = new FormField(['key' => 'cv', 'type' => 'file', 'label' => ['vi' => 'CV'], 'options' => ['accept' => 'cv'], 'validation' => $validation]);

    expect(app(Tenancy::class)->enter(1, fn (): bool => FormFieldTypes::isCollectable($field)))->toBe($collected);
})->with([
    'none' => [['max_files' => 1], false],
    'one not offered' => [['keep_months' => 5], false],
    'a list' => [['keep_months' => [3]], false],
    'one of the four' => [['keep_months' => 3], true],
]);

it('still saves an old form with a CV field while the platform takes no CV', function (): void {
    $field = cksSave(null, ['keep_months' => 6]);
    $form = app(Tenancy::class)->enter(1, function () use ($field): Form {
        $field->update(['validation' => ['max_files' => 2]]); // as saved before periods existed

        return Form::query()->findOrFail($field->form_id);
    });
    config(['forms.file_kinds' => ['cad', 'img']]);

    $saved = cksSave($form, ['label' => 'Hồ sơ', 'max_files' => 2, 'keep_months' => null]);
    expect($saved->label)->toBe(['vi' => 'Hồ sơ'])->and($saved->options)->toBe(['accept' => 'cv'])->and($saved->validation)->toBe(['max_files' => 2])
        // and a period it has is kept for the day CVs come back
        ->and(cksSave($form, ['keep_months' => 6])->validation)->toEqual(['max_files' => 1, 'keep_months' => 6]);
});

it('ends a period on the same day of the website\'s calendar, or the month\'s last day', function (string $sent, int $months, string $ends): void {
    $at = app(Tenancy::class)->enter(1, fn (): Carbon => CvKeepingPeriod::endsAt(Carbon::parse($sent, 'Asia/Ho_Chi_Minh')->utc(), $months));

    expect($at->copy()->setTimezone('Asia/Ho_Chi_Minh')->format('Y-m-d H:i'))->toBe($ends)->and($at->getTimezone()->getName())->toBe('UTC');
})->with([
    'a plain day' => ['2027-01-15 09:00', 3, '2027-04-15 09:00'],
    '31/01 + 1' => ['2027-01-31 09:00', 1, '2027-02-28 09:00'],
    '31/01 + 1, leap year' => ['2028-01-31 09:00', 1, '2028-02-29 09:00'],
    '30/11 + 3' => ['2027-11-30 23:59', 3, '2028-02-29 23:59'],
    '31/08 + 6' => ['2027-08-31 12:00', 6, '2028-02-29 12:00'],
    '29/02 + 12' => ['2028-02-29 12:00', 12, '2029-02-28 12:00'],
    'before 7 in the morning, still the day before in UTC' => ['2027-03-31 01:00', 1, '2027-04-30 01:00'],
]);
