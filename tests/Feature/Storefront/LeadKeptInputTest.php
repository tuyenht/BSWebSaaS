<?php

use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;

/*
 * What a refused send of a website's form keeps for the visitor: the form's own answers, each within its
 * field's length, and nothing else that came with the post. The error messages stay as few as the form's
 * fields and choices, and past a bound of sends a minute nothing typed is kept.
 */

beforeEach(function (): void {
    seedTenancy();
    Notification::fake();
    Cache::flush();
    DB::connection('pgsql_admin')->statement('truncate site_settings, platform_settings restart identity cascade');
    config(['services.turnstile.secret_key' => '', 'services.turnstile.site_key' => '']);
    $this->freezeSecond();
    app(Tenancy::class)->enter(1, function (): void {
        $choices = ['choices' => [['value' => 'cnc', 'label' => ['vi' => 'Gia công CNC']], ['value' => 'han', 'label' => ['vi' => 'Hàn']]]];
        Form::query()->create(['key' => 'bao-gia', 'name' => ['vi' => 'Báo giá'], 'status' => 'active'])->fields()->createMany([
            ['key' => 'name', 'type' => 'text', 'label' => ['vi' => 'Họ tên'], 'is_required' => true, 'sort_order' => 1, 'validation' => ['max_length' => 40]],
            ['key' => 'note', 'type' => 'textarea', 'label' => ['vi' => 'Nội dung'], 'is_required' => false, 'sort_order' => 2],
            ['key' => 'qty', 'type' => 'number', 'label' => ['vi' => 'Số lượng'], 'is_required' => false, 'sort_order' => 3],
            ['key' => 'need', 'type' => 'checkboxes', 'label' => ['vi' => 'Dịch vụ'], 'is_required' => false, 'sort_order' => 4, 'options' => $choices],
            ['key' => 'drawing', 'type' => 'file', 'label' => ['vi' => 'Bản vẽ'], 'is_required' => false, 'sort_order' => 5],
        ]);
        Form::query()->create(['key' => 'lien-he', 'name' => ['vi' => 'Liên hệ'], 'status' => 'active']);
    });
});

function keptSend(array $data, string $key = 'bao-gia', string $ip = '203.0.113.20', array $headers = []): TestResponse
{
    return test()->withServerVariables(['REMOTE_ADDR' => $ip])->from('http://a.test/bao-gia')->post('http://a.test/forms/'.$key.'?extra=x', $data, $headers);
}

function keptLeads(): int
{
    return app(Tenancy::class)->enter(1, fn (): int => FormSubmission::query()->count());
}

it('keeps only the form\'s own answers when a check refuses the send', function (): void {
    keptSend(['name' => '', 'note' => 'Cần 20 trục', 'qty' => '5', 'need' => ['han', 'lạ'], 'locale' => 'vi', 'x' => str_repeat('a', 100_000), 'y' => ['z' => 'b'], 'drawing' => 'chữ'])
        ->assertRedirect('http://a.test/bao-gia')->assertSessionHasErrors('name');

    expect(session('_old_input'))->toBe(['lead_form' => 'bao-gia', 'note' => 'Cần 20 trục', 'qty' => '5', 'need' => ['han']]);
});

it('keeps an answer that is too long up to twice its field\'s length, by letters', function (): void {
    keptSend(['name' => str_repeat('ễ', 60), 'note' => str_repeat('ộ', 30_000), 'qty' => str_repeat('9', 30_000)])->assertSessionHasErrors(['name', 'note', 'qty']);

    $old = session('_old_input');
    expect($old['name'])->toBe(str_repeat('ễ', 60))
        ->and(mb_strlen($old['note']))->toBe(10_000)
        ->and(mb_strlen($old['qty']))->toBe(510);
});

it('keeps the original contact fields of a form with no field of its own', function (): void {
    keptSend(['name' => 'Khách A', 'email' => 'khong-phai-email', 'phone' => '0901', 'message' => ['danh sách'], 'x' => 'thừa'], 'lien-he')->assertSessionHasErrors(['email', 'message']);

    expect(session('_old_input'))->toBe(['lead_form' => 'lien-he', 'name' => 'Khách A', 'email' => 'khong-phai-email', 'phone' => '0901']);
});

it('keeps the same answers when the controller refuses the send', function (): void {
    keptSend(['name' => 'Khách A', 'x' => 'thừa'], headers: ['Sec-Fetch-Site' => 'cross-site'])->assertSessionHasErrors('form');

    expect(session('_old_input'))->toBe(['lead_form' => 'bao-gia', 'name' => 'Khách A'])->and(keptLeads())->toBe(0);
});

it('gives no more messages than the choices of a field, however many picks came', function (): void {
    $many = array_map(static fn (int $i): string => 'pick'.$i, range(1, 500));
    keptSend(['name' => 'Khách A', 'need' => $many])->assertSessionHasErrors('need');
    expect(count(session('errors')->getMessages()))->toBeLessThanOrEqual(4);

    keptSend(['name' => 'Khách A', 'need' => [str_repeat('k', 50_000) => 'cnc']])->assertSessionHasErrors('need');
    expect(strlen(serialize(session('errors')->getMessages())))->toBeLessThan(2_000);
    expect(keptLeads())->toBe(0);
});

it('still keeps a whole lead, with every answer as it was sent', function (): void {
    keptSend(['name' => 'Khách A', 'note' => str_repeat('ộ', 5000), 'need' => ['han', 'cnc'], 'x' => 'thừa'])->assertSessionHasNoErrors();

    $data = app(Tenancy::class)->enter(1, fn (): array => (array) FormSubmission::query()->sole()->data);
    expect($data['note'])->toBe(str_repeat('ộ', 5000))->and($data['need'])->toBe(['han', 'cnc'])->and($data)->not->toHaveKey('x');
});

it('stops keeping what was typed past sixty sends a minute from one address, refused ones counted', function (): void {
    foreach (range(1, 60) as $i) {
        keptSend(['name' => '', 'note' => 'Lần '.$i]);
    }
    expect(session('_old_input')['note'])->toBe('Lần 60');

    keptSend(['name' => 'Khách A', 'note' => 'Lần 61'])->assertSessionHasErrors(['form' => __('forms.rate_limited', ['seconds' => 60], 'vi')]);
    expect(session('_old_input'))->toBe(['lead_form' => 'bao-gia'])->and(keptLeads())->toBe(0);

    // another address is not held back
    keptSend(['name' => 'Khách B'], ip: '203.0.113.21')->assertSessionHasNoErrors();
    expect(keptLeads())->toBe(1);
});

it('shares the bound between senders whose address is unknown, three times the sends the form takes a minute', function (): void {
    config(['forms.lead_ceilings.address_unknown_per_form_per_minute' => 1]);
    foreach (range(1, 3) as $i) {
        keptSend(['name' => '', 'note' => 'Lần '.$i], ip: '104.16.0.'.$i);
    }
    expect(session('_old_input')['note'])->toBe('Lần 3');

    keptSend(['name' => '', 'note' => 'Lần 4'], ip: '104.16.0.4')->assertSessionHasErrors('form');
    expect(session('_old_input'))->toBe(['lead_form' => 'bao-gia']);
});
