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
 * fields and choices, and past a bound of sends a minute from one address nothing typed is kept.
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

    // bytes that are no text are cut the same way
    keptSend(['name' => str_repeat("\xff", 30_000)])->assertSessionHasErrors('name');
    expect(strlen(session('_old_input')['name']))->toBeLessThanOrEqual(80);
});

it('keeps the original contact fields of a form with no field of its own', function (): void {
    keptSend(['name' => 'Khách A', 'email' => 'khong-phai-email', 'phone' => '0901', 'message' => ['danh sách'], 'x' => 'thừa'], 'lien-he')->assertSessionHasErrors(['email', 'message']);

    expect(session('_old_input'))->toBe(['lead_form' => 'lien-he', 'name' => 'Khách A', 'email' => 'khong-phai-email', 'phone' => '0901']);
});

it('keeps the same answers when the controller refuses the send', function (): void {
    keptSend(['name' => 'Khách A', 'x' => 'thừa'], headers: ['Sec-Fetch-Site' => 'cross-site'])->assertSessionHasErrors('form');

    expect(session('_old_input'))->toBe(['lead_form' => 'bao-gia', 'name' => 'Khách A'])->and(keptLeads())->toBe(0);
});

it('gives one message for the picks of a field, however many came', function (): void {
    $many = array_map(static fn (int $i): string => 'pick'.$i, range(1, 500));
    keptSend(['name' => 'Khách A', 'need' => $many])->assertSessionHasErrors('need');
    expect(array_keys(session('errors')->getMessages()))->toBe(['need', 'need.0']);

    keptSend(['name' => 'Khách A', 'need' => ['lạ', 'khác']])->assertSessionHasErrors('need.0');
    expect(array_keys(session('errors')->getMessages()))->toBe(['need.0']);

    keptSend(['name' => 'Khách A', 'need' => [str_repeat('k', 50_000) => 'cnc']])->assertSessionHasErrors('need');
    expect(strlen(serialize(session('errors')->getMessages())))->toBeLessThan(2_000);
    expect(keptLeads())->toBe(0);
});

it('leaves out the longest answers past twenty thousand letters in all, never a short one', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $long = array_map(static fn (int $i): array => ['key' => 'p'.$i, 'type' => 'textarea', 'label' => ['vi' => 'Đoạn '.$i], 'is_required' => false, 'sort_order' => $i], range(1, 3));
        Form::query()->create(['key' => 'dai', 'name' => ['vi' => 'Dài'], 'status' => 'active'])->fields()->createMany([...$long, ['key' => 'name', 'type' => 'text', 'label' => ['vi' => 'Họ tên'], 'is_required' => false, 'sort_order' => 4]]);
    });
    keptSend(array_fill_keys(['p1', 'p2', 'p3'], str_repeat('ộ', 10_000)) + ['name' => 'Khách A'], 'dai')->assertSessionHasErrors(['p1', 'p2', 'p3']);

    expect(array_keys(session('_old_input')))->toBe(['lead_form', 'p1', 'name']);
});

it('still keeps a whole lead, with every answer as it was sent', function (): void {
    keptSend(['name' => 'Khách A', 'note' => str_repeat('ộ', 5000), 'need' => ['han', 'cnc'], 'x' => 'thừa'])->assertSessionHasNoErrors();

    $data = app(Tenancy::class)->enter(1, fn (): array => (array) FormSubmission::query()->sole()->data);
    expect($data['note'])->toBe(str_repeat('ộ', 5000))->and($data['need'])->toBe(['han', 'cnc'])->and($data)->not->toHaveKey('x');
});

it('stops keeping what was typed past thirty sends a minute from one address, over every form, and still takes the send', function (): void {
    foreach (range(1, 15) as $i) {
        keptSend(['name' => '', 'note' => 'Lần '.$i]);
        keptSend(['name' => '', 'message' => 'Lời '.$i], 'lien-he');
    }
    expect(session('_old_input'))->toBe(['lead_form' => 'lien-he', 'message' => 'Lời 15']);

    keptSend(['name' => '', 'note' => 'Lần 16'])->assertSessionHasErrors('name');
    expect(session('_old_input'))->toBe(['lead_form' => 'bao-gia']);
    keptSend(['name' => 'Khách A', 'note' => 'Lần 17'])->assertSessionHasNoErrors();
    expect(keptLeads())->toBe(1);

    // another address keeps its own
    keptSend(['name' => '', 'note' => 'Nơi khác'], ip: '203.0.113.21')->assertSessionHasErrors('name');
    expect(session('_old_input'))->toBe(['lead_form' => 'bao-gia', 'note' => 'Nơi khác']);
});

it('counts senders whose address is unknown together, website by website', function (): void {
    config(['tenancy.base_domains' => ['platform.test'], 'tenancy.primary_base' => 'platform.test', 'services.cloudflare.edge_ranges' => ['198.51.100.0/24']]);
    foreach (range(1, 30) as $i) {
        keptSend(['name' => '', 'note' => 'Lần '.$i], ip: '198.51.100.'.$i);
    }
    expect(session('_old_input'))->toBe(['lead_form' => 'bao-gia', 'note' => 'Lần 30']);

    keptSend(['name' => '', 'note' => 'Lần 31'], ip: '198.51.100.99')->assertSessionHasErrors('name');
    expect(session('_old_input'))->toBe(['lead_form' => 'bao-gia']);
    keptSend(['name' => '', 'note' => 'Địa chỉ rõ'])->assertSessionHasErrors('name');
    expect(session('_old_input'))->toBe(['lead_form' => 'bao-gia', 'note' => 'Địa chỉ rõ']);

    // another website has its own count
    app(Tenancy::class)->enter(2, fn () => Form::query()->create(['key' => 'lien-he', 'name' => ['vi' => 'Liên hệ'], 'status' => 'active']));
    test()->withServerVariables(['REMOTE_ADDR' => '198.51.100.99'])->from('http://b.test/lien-he')->post('http://b.test/forms/lien-he', ['name' => 'Khách B', 'email' => 'sai'])->assertSessionHasErrors('email');
    expect(session('_old_input'))->toBe(['lead_form' => 'lien-he', 'name' => 'Khách B', 'email' => 'sai']);
});

it('keeps the same answers when the form took too many sends', function (): void {
    foreach (range(1, 20) as $i) {
        keptSend(['name' => 'Khách '.$i]);
    }
    keptSend(['name' => 'Khách 21', 'x' => 'thừa'])->assertSessionHasErrors('form');

    expect(session('_old_input'))->toBe(['lead_form' => 'bao-gia', 'name' => 'Khách 21'])->and(keptLeads())->toBe(20);
});

it('reads a JSON body whole and keeps only the form\'s own answers of it', function (): void {
    $json = static fn (array $data): TestResponse => test()->withServerVariables(['REMOTE_ADDR' => '203.0.113.20'])->from('http://a.test/bao-gia')
        ->call('POST', 'http://a.test/forms/bao-gia', [], [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode($data));

    $json(['name' => 'Khách A', 'need' => ['lạ'], 'x' => 'thừa', '_error_bag' => 'khac'])->assertRedirect('http://a.test/bao-gia')->assertSessionHasErrors('need.0');
    expect(session('_old_input'))->toBe(['lead_form' => 'bao-gia', 'name' => 'Khách A', 'need' => []])
        ->and(session('errors')->getBags())->toHaveKeys(['default'])->not->toHaveKey('khac');

    $json(['name' => 12, 'note' => true])->assertSessionHasErrors(['name', 'note']);
    expect(session('_old_input'))->toBe(['lead_form' => 'bao-gia', 'name' => '12', 'note' => '1']);

    // the honeypot of the body is still read
    $json(['name' => 'Máy', 'company_website' => 'https://spam.test'])->assertSessionHasNoErrors();
    expect(app(Tenancy::class)->enter(1, fn (): ?string => FormSubmission::query()->sole()->status))->toBe('spam');
});

it('keeps nothing of a send to a form that is not there, and only the form of a send over the size limit', function (): void {
    keptSend(['name' => 'Khách A', 'x' => 'thừa'], 'khong-co')->assertNotFound()->assertSessionMissing('_old_input');

    test()->withServerVariables(['REMOTE_ADDR' => '203.0.113.20', 'CONTENT_LENGTH' => (string) (10 * 1024 ** 3)])
        ->from('http://a.test/bao-gia')->post('http://a.test/forms/bao-gia', ['x' => 'thừa'])->assertSessionHasErrors('form');
    expect(session('_old_input'))->toBe(['lead_form' => 'bao-gia']);
});
