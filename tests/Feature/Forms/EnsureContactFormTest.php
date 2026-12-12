<?php

use App\Modules\Forms\Actions\EnsureContactForm;
use App\Modules\Forms\Models\Form;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\DB;

/*
 * The default contact form a new site gets: name and phone share the first row, the email takes the
 * next, and the name, phone, email and message carry an example in every interface language. A form a
 * site already has keeps its order and wording; missing fields and missing examples are added, and an
 * example the site already has is never rewritten.
 */

beforeEach(function (): void {
    seedTenancy(); // sites 1 (a.test) / 2 (b.test)
    DB::connection('pgsql_admin')->statement('truncate form_submissions, form_fields, forms restart identity cascade');
});

/** @return array<string, array{sort: int, options: mixed}> */
function contactFieldsOfSite1(): array
{
    return app(Tenancy::class)->enter(1, fn (): array => Form::query()->where('key', 'contact')->firstOrFail()->fields()->get()
        ->mapWithKeys(fn ($field): array => [$field->key => ['sort' => $field->sort_order, 'options' => $field->options]])->all());
}

it('gives a new form name and phone first, then email, message and the consent box', function (): void {
    app(Tenancy::class)->enter(1, fn () => app(EnsureContactForm::class)->handle(['sales@a.test']));

    expect(array_keys(contactFieldsOfSite1()))->toBe(['name', 'phone', 'email', 'message', 'consent']);
});

it('writes the examples of the name, phone, email and message in every interface language', function (): void {
    app(Tenancy::class)->enter(1, fn () => app(EnsureContactForm::class)->handle([]));
    $fields = contactFieldsOfSite1();

    expect($fields['phone']['options']['placeholder']['vi'])->toBe('0912 345 678')
        ->and($fields['email']['options']['placeholder']['vi'])->toBe('ten@congty.vn')
        ->and($fields['message']['options']['placeholder']['vi'])->toBe('Ví dụ: sản phẩm, số lượng, thời gian cần…')
        ->and(array_keys($fields['phone']['options']['placeholder']))->toBe(['en', 'ja', 'vi', 'zh'])
        ->and($fields['message']['options']['placeholder']['en'])->not->toBe($fields['message']['options']['placeholder']['vi'])
        ->and($fields['name']['options']['placeholder'])->toBe(['en' => 'John Smith', 'ja' => '山田 太郎', 'vi' => 'Nguyễn Văn An', 'zh' => '王小明'])
        ->and($fields['consent']['options'])->not->toHaveKey('placeholder');
});

it('keeps the order and the examples of a form the site already has, and fills the examples it lacks', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        Form::query()->create(['key' => 'contact', 'name' => ['vi' => 'Liên hệ'], 'status' => 'active'])->fields()->createMany([
            ['key' => 'name', 'type' => 'text', 'label' => ['vi' => 'Họ tên'], 'is_required' => true, 'sort_order' => 1],
            ['key' => 'email', 'type' => 'email', 'label' => ['vi' => 'Email'], 'sort_order' => 2, 'options' => ['placeholder' => ['vi' => 'ban@congty.vn']]],
            ['key' => 'phone', 'type' => 'tel', 'label' => ['vi' => 'Số điện thoại'], 'sort_order' => 3, 'options' => ['placeholder' => ['vi' => '0909 000 000', 'en' => '+84 909 000 000']]],
            ['key' => 'message', 'type' => 'textarea', 'label' => ['vi' => 'Nội dung'], 'is_required' => true, 'sort_order' => 4],
        ]);
    });

    app(Tenancy::class)->enter(1, fn () => app(EnsureContactForm::class)->handle([]));
    $after = contactFieldsOfSite1();

    expect(array_keys($after))->toBe(['name', 'email', 'phone', 'message', 'consent'])
        ->and(array_map(fn (array $field): int => $field['sort'], $after))->toBe(['name' => 1, 'email' => 2, 'phone' => 3, 'message' => 4, 'consent' => 5])
        // a field with no example (a form made before the name example existed) gets it in every language
        ->and($after['name']['options']['placeholder'])->toBe(['en' => 'John Smith', 'ja' => '山田 太郎', 'vi' => 'Nguyễn Văn An', 'zh' => '王小明'])
        ->and($after['message']['options']['placeholder']['vi'])->toBe('Ví dụ: sản phẩm, số lượng, thời gian cần…')
        // the site's own examples stay word for word; only the languages they lack are added
        ->and($after['email']['options']['placeholder']['vi'])->toBe('ban@congty.vn')
        ->and(array_keys($after['email']['options']['placeholder']))->toBe(['en', 'ja', 'vi', 'zh'])
        ->and($after['phone']['options']['placeholder']['vi'])->toBe('0909 000 000')
        ->and($after['phone']['options']['placeholder']['en'])->toBe('+84 909 000 000');

    // a second run changes nothing
    app(Tenancy::class)->enter(1, fn () => app(EnsureContactForm::class)->handle([]));
    expect(contactFieldsOfSite1())->toBe($after);
});

it('gives a form changed on the forms screen the examples it lacks, only where a field keeps its default label', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        Form::query()->create(['key' => 'contact', 'name' => ['vi' => 'Liên hệ'], 'status' => 'active', 'settings' => ['edited' => true]])->fields()->createMany([
            ['key' => 'name', 'type' => 'text', 'label' => ['vi' => 'Họ tên', 'en' => 'Name'], 'is_required' => true, 'sort_order' => 1],
            ['key' => 'phone', 'type' => 'tel', 'label' => ['vi' => 'Số máy bàn công ty'], 'sort_order' => 2],
            ['key' => 'email', 'type' => 'email', 'label' => ['vi' => 'Email'], 'sort_order' => 3, 'options' => ['placeholder' => ['vi' => '']]],
            ['key' => 'message', 'type' => 'select', 'label' => ['vi' => 'Nội dung'], 'sort_order' => 4, 'options' => ['choices' => [['value' => 'a', 'label' => ['vi' => 'A']]]]],
            ['key' => 'consent', 'type' => 'checkbox', 'label' => ['vi' => 'Tôi đồng ý'], 'is_required' => true, 'sort_order' => 5],
        ]);
    });

    app(Tenancy::class)->enter(1, fn () => app(EnsureContactForm::class)->handle([]));
    $after = contactFieldsOfSite1();

    expect(array_keys($after))->toBe(['name', 'phone', 'email', 'message', 'consent'])
        // a field turned into another kind keeps no default example
        ->and($after['message']['options'])->not->toHaveKey('placeholder')
        // the default label is kept, so the default example fits: it is added (the screen cannot edit examples)
        ->and($after['name']['options']['placeholder']['vi'])->toBe('Nguyễn Văn An')
        // a relabelled field asks for something else: no example is put in it
        ->and($after['phone']['options'])->toBeEmpty()
        // a blank example counts as none
        ->and($after['email']['options']['placeholder']['vi'])->toBe('ten@congty.vn')
        // nothing else of the site's form moves: no field brought back, labels as written
        ->and(app(Tenancy::class)->enter(1, fn () => Form::query()->where('key', 'contact')->firstOrFail()->fields()->pluck('label', 'key')->all()))
        ->toBe(['name' => ['en' => 'Name', 'vi' => 'Họ tên'], 'phone' => ['vi' => 'Số máy bàn công ty'], 'email' => ['vi' => 'Email'], 'message' => ['vi' => 'Nội dung'], 'consent' => ['vi' => 'Tôi đồng ý']]);
});

it('leaves a field of a changed form alone when its label is in a language the defaults have no wording for', function (): void {
    app(Tenancy::class)->enter(1, fn () => Form::query()->create(['key' => 'contact', 'name' => ['fr' => 'Contact'], 'status' => 'active', 'settings' => ['edited' => true]])->fields()->create(
        ['key' => 'name', 'type' => 'text', 'label' => ['fr' => "Nom de l'entreprise"], 'is_required' => true, 'sort_order' => 1],
    ));

    app(Tenancy::class)->enter(1, fn () => app(EnsureContactForm::class)->handle([]));

    expect(contactFieldsOfSite1()['name']['options'])->not->toHaveKey('placeholder');
});

it('keeps a field whose example is not a per-language list as it is', function (): void {
    app(Tenancy::class)->enter(1, fn () => Form::query()->create(['key' => 'contact', 'name' => ['vi' => 'Liên hệ'], 'status' => 'active'])->fields()->create(
        ['key' => 'name', 'type' => 'text', 'label' => ['vi' => 'Họ tên'], 'is_required' => true, 'sort_order' => 1, 'options' => ['placeholder' => 'Họ và tên']],
    ));

    app(Tenancy::class)->enter(1, fn () => app(EnsureContactForm::class)->handle([]));

    expect(contactFieldsOfSite1()['name']['options']['placeholder'])->toBe('Họ và tên');
});
