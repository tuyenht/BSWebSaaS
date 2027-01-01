<?php

declare(strict_types=1);

use App\Modules\Admin\Support\Settings\ContactDetails;
use App\Modules\Admin\Support\Settings\SetContactDetails;
use App\Modules\Admin\Support\Settings\SettingsChangeRejected;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\SiteIdentity;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteProfile;
use App\Modules\Tenancy\Models\SiteProfileTranslation;
use App\Modules\Tenancy\Support\MorePhones;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/*
 * The contact details another settings screen edits in place: one write, over the same values «Thông tin
 * chung» shows. Website 1 speaks Vietnamese and English.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    contactIn(fn () => SiteLocale::query()->updateOrCreate(['locale' => 'en'], ['enabled' => true, 'is_public' => true, 'is_default' => false]));
    contactIn(function (): void {
        $profile = SiteProfile::query()->updateOrCreate([], [
            'brand_name' => 'Cơ Khí Mẫu', 'legal_name' => 'CÔNG TY MẪU', 'phone' => '0901 234 567', 'hotline' => '1900 1234', 'email' => 'cu@mau.test',
            'license_issued_at' => '2020-03-04', 'social_links' => ['facebook' => 'https://facebook.com/mau'],
        ]);
        SiteProfileTranslation::query()->updateOrCreate(['site_profile_id' => $profile->id, 'locale' => 'vi'], ['address_line' => 'Số 1 Đường Cũ', 'short_description' => 'Mô tả cũ', 'tagline' => 'Khẩu hiệu']);
        SiteProfileTranslation::query()->updateOrCreate(['site_profile_id' => $profile->id, 'locale' => 'en'], ['address_line' => '1 Old Street', 'tagline' => 'Motto']);
    });
});

function contactIn(Closure $do, int $site = 1): mixed
{
    return app(Tenancy::class)->enter($site, $do);
}

function contactAdmin(array $permissions = ['settings.manage'], int $site = 1): User
{
    $user = User::factory()->create();
    contactIn(fn () => grantRole($user, 'site-admin', $permissions), $site);

    return $user->fresh();
}

/** One save over what is stored now, unless $seen says the screen opened on something else. */
function contactSave(array $changes, ?string $seen = null, int $site = 1): void
{
    contactIn(fn () => app(SetContactDetails::class)->handle($changes, $seen ?? ContactDetails::fingerprint(app(ContactDetails::class)->read())), $site);
}

function contactRead(int $site = 1): array
{
    return contactIn(fn () => app(ContactDetails::class)->read(), $site);
}

function contactShown(string $locale, int $site = 1): array
{
    return contactIn(fn () => app(SiteIdentity::class)->for($locale), $site) ?? [];
}

function contactPhone(string $key, string $number, array $label = []): array
{
    return ['key' => $key, 'number' => $number, 'label' => $label];
}

it('writes only what is given; every other value of «Thông tin chung» stays', function (): void {
    $this->actingAs(contactAdmin());
    contactSave(['email' => ' moi@mau.test ', 'address_line' => ['en' => '2 New Street']]);

    $read = contactRead();
    expect($read['email'])->toBe('moi@mau.test')->and($read['phone'])->toBe('0901 234 567')
        ->and($read['address_line'])->toBe(['vi' => 'Số 1 Đường Cũ', 'en' => '2 New Street'])
        ->and($read['description'])->toBe(['vi' => 'Mô tả cũ', 'en' => '']);
    $profile = contactIn(fn () => SiteProfile::query()->firstOrFail());
    expect($profile->legal_name)->toBe('CÔNG TY MẪU')->and($profile->hotline)->toBe('1900 1234')
        ->and(substr((string) $profile->getRawOriginal('license_issued_at'), 0, 10))->toBe('2020-03-04')
        ->and($profile->social_links)->toBe(['facebook' => 'https://facebook.com/mau']);
    expect(contactShown('en')['tagline'])->toBe('Motto')->and(contactShown('vi')['tagline'])->toBe('Khẩu hiệu');
});

it('keeps several numbers in their order, each with its name per language, and the pages read them', function (): void {
    $this->actingAs(contactAdmin());
    contactSave([
        'phone_label' => ['vi' => 'Bán hàng', 'en' => 'Sales'],
        'more_phones' => [contactPhone('kho', '0902 222 222', ['vi' => 'Kho']), contactPhone('bh', '1900 1234', ['vi' => 'Bảo hành', 'en' => 'Warranty'])],
        'app_store' => 'https://apps.apple.com/vn/app/mau/id1', 'google_play' => 'https://play.google.com/store/apps/details?id=vn.mau',
    ]);

    expect(contactShown('vi'))->toMatchArray([
        'phone' => '0901 234 567', 'phone_label' => 'Bán hàng',
        'more_phones' => [['key' => 'kho', 'number' => '0902 222 222', 'label' => 'Kho'], ['key' => 'bh', 'number' => '1900 1234', 'label' => 'Bảo hành']],
        'apps' => ['app_store' => 'https://apps.apple.com/vn/app/mau/id1', 'google_play' => 'https://play.google.com/store/apps/details?id=vn.mau'],
    ])->and(contactShown('en')['phone_label'])->toBe('Sales')
        ->and(array_column(contactShown('en')['more_phones'], 'label'))->toBe(['Kho', 'Warranty']);

    $list = contactRead()['more_phones'];
    contactSave(['more_phones' => array_reverse($list)]);
    expect(array_column(contactRead()['more_phones'], 'key'))->toBe(['bh', 'kho'])
        ->and(contactRead()['more_phones'][1]['label'])->toBe(['vi' => 'Kho', 'en' => '']);
});

it('says nothing on the pages for what the website has not given', function (): void {
    expect(array_intersect_key(contactShown('vi'), ['phone_label' => 1, 'more_phones' => 1, 'apps' => 1]))->toBe([]);
});

it('takes an emptied value away', function (): void {
    $this->actingAs(contactAdmin());
    contactSave(['phone_label' => ['vi' => 'Bán hàng'], 'more_phones' => [contactPhone('kho', '0902 222 222')], 'app_store' => 'https://apps.apple.com/a']);
    contactSave(['phone_label' => ['vi' => ''], 'more_phones' => [], 'app_store' => '', 'phone' => '']);

    expect(array_intersect_key(contactShown('vi'), ['phone_label' => 1, 'more_phones' => 1, 'apps' => 1, 'phone' => 1]))->toBe([]);
});

it('keeps the name a number has in a language the website switched off', function (): void {
    $this->actingAs(contactAdmin());
    contactSave(['more_phones' => [contactPhone('kho', '0902 222 222', ['vi' => 'Kho', 'en' => 'Warehouse'])]]);
    contactIn(fn () => SiteLocale::query()->where('locale', 'en')->update(['enabled' => false, 'is_public' => false]));
    app()->forgetScopedInstances();
    expect(contactRead()['more_phones'][0]['label'])->toBe(['vi' => 'Kho']);

    contactSave(['more_phones' => [contactPhone('kho', '0903 333 333', ['vi' => 'Kho hàng'])]]);
    expect(contactIn(fn () => SiteProfile::query()->firstOrFail()->more_phones)[0])->toEqual(contactPhone('kho', '0903 333 333', ['vi' => 'Kho hàng', 'en' => 'Warehouse']));
});

it('refuses a value it cannot keep, naming its place, and writes nothing', function (array $changes, string $reason, string $field): void {
    $this->actingAs(contactAdmin());
    $before = contactRead();
    try {
        contactSave([...$changes, 'description' => ['vi' => 'Mô tả mới']]);
        $this->fail('saved');
    } catch (SettingsChangeRejected $e) {
        expect([$e->reason, $e->field])->toBe([$reason, $field]);
    }
    expect(contactRead())->toBe($before);
})->with([
    'a field of another screen' => [['legal_name' => 'X'], 'field_invalid', 'legal_name'],
    'a main number that is no number' => [['phone' => 'gọi tôi'], 'phone_invalid', 'phone'],
    'an email without a domain' => [['email' => 'a@b'], 'email_invalid', 'email'],
    'a number where its name belongs' => [['phone_label' => ['en' => '0912 345 678']], 'label_is_number', 'phone_label.en'],
    'a name too long' => [['phone_label' => ['vi' => str_repeat('a', MorePhones::MAX_LABEL + 1)]], 'label_long', 'phone_label.vi'],
    'a language the website does not have' => [['phone_label' => ['ja' => 'x']], 'text_invalid', 'phone_label'],
    'a street too long' => [['address_line' => ['vi' => str_repeat('a', 256)]], 'text_long', 'address_line.vi'],
    'an app link that is not https' => [['app_store' => 'http://apps.apple.com/a'], 'link_invalid', 'app_store'],
    'an app link too long' => [['google_play' => 'https://play.google.com/'.str_repeat('a', 240)], 'link_invalid', 'google_play'],
    'no number' => [['more_phones' => [contactPhone('a', '0902 222 222'), contactPhone('b', ' ')]], 'number_required', 'more_phones.1.number'],
    'letters in a number' => [['more_phones' => [contactPhone('a', '0902 abc')]], 'number_invalid', 'more_phones.0.number'],
    'a number as the name of another' => [['more_phones' => [contactPhone('a', '0902 222 222', ['vi' => '0902.222.222'])]], 'label_is_number', 'more_phones.0.label.vi'],
    'one key twice' => [['more_phones' => [contactPhone('a', '0902 222 222'), contactPhone('a', '0903 333 333')]], 'key_duplicate', 'more_phones.1.key'],
    'the word for the main number as a key' => [['more_phones' => [contactPhone('main', '0902 222 222')]], 'key_invalid', 'more_phones.0.key'],
    'more numbers than it keeps' => [['more_phones' => array_map(fn (int $i): array => contactPhone('k'.$i, '0902 222 222'), range(0, MorePhones::MAX))], 'phones_too_many', 'more_phones'],
    'a list that is none' => [['more_phones' => ['a' => 1]], 'field_invalid', 'more_phones'],
]);

it('refuses a save over values somebody changed since the screen opened', function (): void {
    $this->actingAs(contactAdmin());
    $seen = ContactDetails::fingerprint(contactRead());
    contactIn(fn () => SiteProfile::query()->firstOrFail()->update(['email' => 'nguoikhac@mau.test']));

    expect(fn () => contactSave(['more_phones' => []], $seen))->toThrow(SettingsChangeRejected::class, 'conflict');
    expect(contactRead()['email'])->toBe('nguoikhac@mau.test');
});

it('records a change once, and nothing when nothing changed', function (): void {
    $this->actingAs(contactAdmin());
    $records = fn (): int => contactIn(fn (): int => AuditLog::query()->where('action', 'settings.contact.changed')->count());
    contactSave(['email' => 'cu@mau.test', 'phone_label' => ['vi' => '']]);
    expect($records())->toBe(0);

    contactSave(['phone_label' => ['vi' => 'Bán hàng']]);
    expect($records())->toBe(1);
});

it('keeps both or neither with the save it runs in', function (): void {
    $this->actingAs(contactAdmin());
    try {
        contactIn(fn () => DB::transaction(function (): never {
            app(SetContactDetails::class)->handle(['email' => 'moi@mau.test', 'more_phones' => [contactPhone('kho', '0902 222 222')]], ContactDetails::fingerprint(app(ContactDetails::class)->read()));
            throw new RuntimeException('the other half was refused');
        }));
    } catch (RuntimeException) {
    }

    expect(contactRead()['email'])->toBe('cu@mau.test')->and(contactRead()['more_phones'])->toBe([]);
});

it('refuses a member without the settings permission', function (): void {
    $this->actingAs(contactAdmin(['menus.manage']));
    contactSave(['email' => 'moi@mau.test']);
})->throws(AuthorizationException::class);

it('writes and reads on the current website only', function (): void {
    contactIn(fn () => SiteProfile::query()->updateOrCreate([], ['phone' => '0908 888 888', 'email' => 'hai@mau.test', 'more_phones' => [contactPhone('kho', '0907 777 777')]]), 2);
    $two = contactRead(2);
    $this->actingAs(contactAdmin());
    contactSave(['phone' => '0911 111 111', 'more_phones' => [contactPhone('kho', '0902 222 222', ['vi' => 'Kho'])]]);

    expect(contactRead(2))->toBe($two)->and(contactShown('vi', 2)['more_phones'][0]['number'])->toBe('0907 777 777')
        ->and(contactShown('vi')['more_phones'][0]['number'])->toBe('0902 222 222')->and(contactShown('vi')['phone'])->toBe('0911 111 111');
});

it('leaves out a stored number that is not one', function (): void {
    expect(MorePhones::from([contactPhone('a', '0902 222 222', ['vi' => ' Kho ', 'en' => '', 'x' => 5]), contactPhone('a', '0903 333 333'), contactPhone('all', '0904 444 444'), contactPhone('b', 'x'), 'x', ['number' => '0905 555 555']]))
        ->toBe([contactPhone('a', '0902 222 222', ['vi' => 'Kho'])])
        ->and(MorePhones::from(null))->toBe([])->and(MorePhones::isKey(MorePhones::newKey()))->toBeTrue();
});
