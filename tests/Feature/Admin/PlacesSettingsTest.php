<?php

declare(strict_types=1);

use App\Modules\Admin\Livewire\Settings\Places;
use App\Modules\Admin\Support\Settings\BranchList;
use App\Modules\Admin\Support\Settings\SetPlaces;
use App\Modules\Admin\Support\Settings\SetSiteChrome;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\Media;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\SafeLink;
use App\Modules\Tenancy\Context\SiteLocale as SiteLocaleContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteProfile;
use App\Modules\Tenancy\Models\SiteProfileTranslation;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Chrome\StorefrontChrome;
use Dom\HTMLDocument;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * «Địa điểm & chi nhánh», a screen of its own under «Thông tin chung»: the one list of places the footer, the
 * maps and the contact page read (storefront.footer.factories). Who may change the website's settings may
 * change it. An untouched save writes nothing, one edit changes one value of one place, whatever the form
 * cannot show stays as stored, and saving places never changes the look of a footer nobody has set up.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    config(['cms.map_hosts' => ['maps.app.goo.gl']]);
});

afterEach(function (): void {
    Livewire::flushState();
});

function placesScreenMember(array $permissions = ['settings.manage', 'media.view'], int $site = 1): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter($site, fn () => grantRole($user, 'site-admin', $permissions));

    return $user->fresh();
}

function placesScreenPut(array $footer, int $site = 1): void
{
    app(Tenancy::class)->enter($site, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'footer'], ['value' => $footer]));
}

function placesScreenFooter(int $site = 1): ?array
{
    return app(Tenancy::class)->enter($site, fn () => SiteSetting::query()->where('group_name', 'storefront')->where('key', 'footer')->first()?->value);
}

function placesScreenAudits(): int
{
    return app(Tenancy::class)->enter(1, fn (): int => AuditLog::query()->where('action', 'settings.places.changed')->count());
}

function placesScreenEnglish(): void
{
    app(Tenancy::class)->enter(1, fn () => SiteLocale::query()->updateOrCreate(['locale' => 'en'], ['is_default' => false, 'enabled' => true, 'is_public' => true]));
    app(SiteLocaleContext::class)->forget();
}

function placesScreenPicture(string $slug, string $mime = 'image/png', int $site = 1): Media
{
    $hash = hash('sha256', $slug);

    return app(Tenancy::class)->enter($site, fn (): Media => Media::query()->create([
        'collection' => 'brand', 'slug' => $slug, 'hash' => $hash, 'original_filename' => $slug.'.png',
        'storage_key' => 's/brand/'.$slug.'-'.substr($hash, 0, 12).'.png',
        'mime' => $mime, 'size' => 1_000, 'width' => 512, 'height' => 512,
    ]));
}

/** $n places «Nơi 1»… */
function placesScreenMany(int $n): array
{
    return array_map(static fn (int $i): array => ['key' => "noi-{$i}", 'title' => ['vi' => "Nơi {$i}"], 'address' => ['vi' => "Số {$i} phố Mới"]], $n > 0 ? range(1, $n) : []);
}

/** Two places in every shape an older writer may have left. */
function placesScreenAwkward(): array
{
    $footer = [
        'about' => 'Giới thiệu chung', 'columns_menu_region' => 'footer', 'own_key' => true,
        'factories' => [
            ['key' => 'xuong-1', 'title' => 'XƯỞNG 1', 'phone' => '0243 000 000', 'image_media_id' => placesScreenPicture('xuong')->id, 'area_m2' => 2000, 'lat' => 21.0655337, 'lng' => 105.45],
            ['title' => ['vi' => 'XƯỞNG 2', 'zh' => '二厂'], 'approximate' => true],
        ],
    ];
    placesScreenPut($footer);

    return $footer;
}

/** @param  Closure(Testable): void  $do */
function placesScreenOn(Closure $do, ?User $who = null, int $site = 1): void
{
    $who ??= placesScreenMember(site: $site);
    app(Tenancy::class)->enter($site, fn () => $do(Livewire::actingAs($who)->test(Places::class)));
}

it('leaves everything as stored on an untouched save, whatever shape it is in', function (): void {
    placesScreenEnglish();
    $footer = placesScreenAwkward();

    placesScreenOn(fn (Testable $lw) => $lw->call('setLocale', 'en')->call('toggle', $lw->instance()->order[0])->call('save')->assertHasNoErrors()->assertReturned(true));

    expect(placesScreenFooter())->toEqual($footer)->and(placesScreenAudits())->toBe(0);
});

it('writes only the value that was edited', function (Closure $edit, Closure $expected): void {
    placesScreenEnglish();
    $footer = placesScreenAwkward();

    placesScreenOn(function (Testable $lw) use ($edit): void {
        $edit($lw, ...$lw->instance()->order);
        $lw->call('save')->assertHasNoErrors()->assertReturned(true)->assertSee('Đã lưu địa điểm');
    });

    $footer['factories'][1] = ['key' => 'xuong-2'] + $footer['factories'][1];   // a place stored without a key gets its own for good
    $expected($footer['factories']);
    expect(placesScreenFooter())->toEqual($footer)->and(placesScreenAudits())->toBe(1);
})->with([
    'the order' => [
        fn (Testable $lw, string $a, string $b) => $lw->call('move', $b, -1)->assertDispatched('places-focus', ids: ["pl-{$b}-up", "pl-{$b}-down"]),
        function (array &$f): void {
            $f = array_reverse($f);
        },
    ],
    'an area, an emptied phone number' => [
        fn (Testable $lw, string $a) => $lw->call('toggle', $a)->set("places.{$a}.area_m2", ' 1800 ')->set("places.{$a}.phone", ''),
        function (array &$f): void {
            $f[0]['area_m2'] = 1800;
            unset($f[0]['phone']);
        },
    ],
    'a new name keeps the key' => [
        fn (Testable $lw, string $a) => $lw->call('toggle', $a)->set("places.{$a}.title.vi", 'KHO'),
        function (array &$f): void {
            $f[0]['title'] = ['vi' => 'KHO'];
        },
    ],
    'one language beside one this website no longer has' => [
        fn (Testable $lw, string $a, string $b) => $lw->call('toggle', $b)->set("places.{$b}.title.en", 'WORKSHOP 2'),
        function (array &$f): void {
            $f[1]['title'] = ['vi' => 'XƯỞNG 2', 'zh' => '二厂', 'en' => 'WORKSHOP 2'];
        },
    ],
    'a place less' => [
        fn (Testable $lw, string $a) => $lw->call('remove', $a),
        function (array &$f): void {
            $f = [$f[1]];
        },
    ],
]);

it('saves, moves and reads back a list of any length', function (int $n): void {
    placesScreenPut(['factories' => placesScreenMany($n)]);

    placesScreenOn(function (Testable $lw) use ($n): void {
        $lw->call('add');
        $id = $lw->instance()->order[$n];
        $lw->assertSet('open', $id)->assertDispatched('places-added', ids: ["pl-{$id}-title"])
            ->set("places.{$id}.title.vi", 'Nơi 1')->set("places.{$id}.lat", '21.1')->set("places.{$id}.lng", '105')
            ->call('save')->assertHasNoErrors()->assertReturned(true)->assertSet('open', fn (string $open): bool => $open === $lw->instance()->order[$n]);
        for ($i = $n; $i > 0; $i--) {
            $lw->call('move', $lw->instance()->order[$i], -1);
        }
        $lw->call('save')->assertReturned(true);
    });

    $new = ['key' => $n > 0 ? 'noi-1-2' : 'noi-1', 'title' => ['vi' => 'Nơi 1'], 'lat' => 21.1, 'lng' => 105.0];
    expect(placesScreenFooter()['factories'])->toEqual([$new, ...placesScreenMany($n)]);
})->with(['none' => 0, 'one' => 1, 'nine' => 9]);

it('holds the limit, and refuses a row it does not have', function (): void {
    placesScreenPut(['factories' => placesScreenMany(BranchList::MAX_ITEMS)]);

    placesScreenOn(function (Testable $lw): void {
        $before = $lw->instance()->order;
        $lw->assertSee(__('admin.places.full', ['max' => BranchList::MAX_ITEMS]))->call('add')->assertSet('order', $before)
            ->call('move', $before[0], -1)->call('move', $before[0], 2)->call('move', 'zz', 1)->call('remove', 'zz')->call('toggle', 'zz')
            ->assertSet('order', $before)->assertSet('open', '');
    });
});

it('sends to the page the words of the open place alone, and saves the last of two hundred', function (): void {
    placesScreenPut(['factories' => placesScreenMany(BranchList::MAX_ITEMS - 1)]);

    placesScreenOn(function (Testable $lw): void {
        $ids = $lw->instance()->order;
        expect($ids)->toHaveCount(199)->and($lw->instance()->places)->toBe([]);
        $lw->call('toggle', $ids[49]);
        expect(array_keys($lw->instance()->places))->toBe([$ids[49]]);
        $lw->set("places.{$ids[49]}.phone", '0912 345 678')->call('toggle', $ids[0])->call('toggle', $ids[198]);
        expect(array_keys($lw->instance()->places))->toBe([$ids[49], $ids[198]]);   // the changed one and the open one
        $lw->call('move', $ids[198], -1)->call('add');
        $lw->set("places.{$lw->instance()->order[199]}.title.vi", 'Nơi 200')->call('save')->assertHasNoErrors()->assertReturned(true)
            ->assertSee(__('admin.places.full', ['max' => 200]));
    });

    $stored = placesScreenFooter()['factories'];
    $was = placesScreenMany(200);
    $was[49]['phone'] = '0912 345 678';
    [$was[197], $was[198]] = [$was[198], $was[197]];
    $was[199] = ['key' => 'noi-200', 'title' => ['vi' => 'Nơi 200']];
    expect($stored)->toEqual($was);
});

it('shows the head office first, read only, with the way to where it is entered', function (): void {
    placesScreenEnglish();
    $profile = app(Tenancy::class)->enter(1, fn () => SiteProfile::query()->updateOrCreate([], ['phone' => '0901 234 567', 'province' => 'TP Hà Nội']));
    app(Tenancy::class)->enter(2, fn () => SiteProfile::query()->updateOrCreate([], ['phone' => '0999 999 999', 'address_line' => 'Số 9 phố Khác']));
    $text = fn (string $locale, array $values) => app(Tenancy::class)->enter(1, fn () => SiteProfileTranslation::query()->updateOrCreate(['site_profile_id' => $profile->id, 'locale' => $locale], $values));
    $row = function (string $locale = 'vi'): array {
        $html = '';
        placesScreenOn(function (Testable $lw) use (&$html, $locale): void {
            $html = $lw->call('setLocale', $locale)->html();
        });
        $doc = HTMLDocument::createFromString("<!doctype html><body>{$html}", LIBXML_NOERROR);
        $hq = $doc->querySelectorAll('[data-hq]');
        expect($hq->length)->toBe(1)->and($hq->item(0)?->querySelectorAll('input, button')->length)->toBe(0);
        $words = fn (string $at): string => trim((string) preg_replace('/\\s+/u', ' ', (string) $hq->item(0)?->querySelector($at)?->textContent));

        return [$words('#pl-hq-t'), $words('#pl-hq-d'), $words('a'), (string) $hq->item(0)?->querySelector('a')?->getAttribute('href'), $hq->item(0)?->getAttribute('data-find')];
    };
    $way = route('admin.settings.general').'#address';

    $text('vi', ['address_line' => 'Số 1 phố Mẫu']);
    expect($row())->toBe(['Trụ sở chính', 'Số 1 phố Mẫu, TP Hà Nội · 0901 234 567', 'Sửa ở Thông tin chung', $way, 'Trụ sở chính Số 1 phố Mẫu, TP Hà Nội'])
        ->and($row('en')[0])->toBe('Head office');

    $text('vi', ['address_label' => 'Cửa hàng Hà Nội']);
    expect($row()[0])->toBe('Cửa hàng Hà Nội')->and($row('en')[0])->toBe('Cửa hàng Hà Nội');
    $text('en', ['address_label' => 'Hanoi store', 'address_line' => '1 Sample Street']);
    expect(array_slice($row('en'), 0, 2))->toBe(['Hanoi store', '1 Sample Street, TP Hà Nội · 0901 234 567']);

    $text('vi', ['address_line' => null]);
    app(Tenancy::class)->enter(1, fn () => $profile->update(['province' => null]));
    expect(array_slice($row(), 0, 4))->toBe(['Trụ sở chính', 'Chưa nhập địa chỉ', 'Nhập ở Thông tin chung', $way]);
});

it('reminds of a place that has the head office’s address, and lets the customer decide', function (): void {
    placesScreenEnglish();
    app(Tenancy::class)->enter(1, fn () => SiteProfile::query()->updateOrCreate([], ['address_line' => 'Số 1 phố Mẫu', 'province' => 'TP Hà Nội']));
    placesScreenPut(['factories' => [
        ['key' => 'vp', 'title' => ['vi' => 'Văn phòng'], 'address' => ['vi' => 'số 1, phố mẫu'], 'locality' => ['vi' => 'TP. Hà Nội']],
        ['key' => 'kho', 'title' => ['vi' => 'Kho'], 'address' => ['vi' => 'Số 11 phố Mẫu']],
    ]]);

    placesScreenOn(function (Testable $lw): void {
        [$office, $store] = $lw->instance()->order;
        expect(substr_count($lw->html(), 'Trùng địa chỉ trụ sở chính'))->toBe(1);
        $lw->assertDontSee('Nơi này cùng địa chỉ với trụ sở chính.')
            ->call('toggle', $store)->assertDontSee('Nơi này cùng địa chỉ với trụ sở chính.')
            ->call('toggle', $office)->assertSee('Nơi này cùng địa chỉ với trụ sở chính.')->assertSee('Xoá nơi này')
            // also while another language is edited, whose visitors read the main one's words
            ->call('setLocale', 'en')->assertSee('Trùng địa chỉ trụ sở chính')->call('setLocale', 'vi')
            // it stops no save, and goes by itself
            ->set("places.$office.phone", '0901 234 567')->call('save')->assertHasNoErrors()->assertReturned(true)->assertSee('Trùng địa chỉ trụ sở chính')
            // the place stays open after a save
            ->set('places.'.$lw->instance()->open.'.address.vi', 'Số 2 phố Mẫu')->assertDontSee('Trùng địa chỉ trụ sở chính');
    });
    expect(array_column(placesScreenFooter()['factories'], 'key'))->toBe(['vp', 'kho']);
});

it('counts and writes only the other places, the head office aside', function (): void {
    app(Tenancy::class)->enter(1, fn () => SiteProfile::query()->updateOrCreate([], ['address_line' => 'Số 1 phố Mẫu']));
    placesScreenOn(function (Testable $lw): void {
        $lw->assertSeeHtml('data-hq')->assertSee('0 nơi')->assertSee('Chưa có địa điểm nào khác')
            ->call('add')->set('places.'.$lw->instance()->order[0].'.title.vi', 'Kho')->call('save')->assertReturned(true);
    });
    expect(placesScreenFooter()['factories'] ?? null)->toHaveCount(1);
});

it('asks for a save before the changes outgrow one request, and the save goes through', function (): void {
    $long = str_repeat('Đường Mẫu ', 25);
    placesScreenEnglish();
    $places = array_map(static fn (array $place): array => [...$place, 'address' => ['vi' => $long, 'en' => $long], 'name' => ['vi' => $long, 'en' => $long]], placesScreenMany(200));
    $places[199]['phone'] = 'gọi tôi';   // stored long ago, and refused today
    placesScreenPut(['factories' => $places]);
    $picture = placesScreenPicture('kho');

    placesScreenOn(function (Testable $lw) use ($picture): void {
        $changed = 0;
        $last = $lw->instance()->order[199];
        foreach ($lw->instance()->order as $id) {
            $lw->call('toggle', $id);
            if ($lw->instance()->open !== $id) {
                break;
            }
            $lw->set("places.{$id}.phone", '0912 345 678');
            $changed++;
        }
        expect($changed)->toBeGreaterThan(20)->toBeLessThan(200);
        $lw->assertSee(__('admin.places.err.save_first'))->call('add')->assertCount('order', 200);
        expect(strlen((string) json_encode(json_encode($lw->snapshot))))->toBeLessThan(Cast::int(config('livewire.payload.max_size')) * 9 / 10);

        $lw->call('dismissToast')->call('chooseImage', $last)->call('pickImage', $picture->id)->assertSee(__('admin.places.err.save_first'));
        expect($lw->instance()->images)->not->toHaveKey($last);

        // the place that keeps the save from going through opens all the same, to be put right
        $lw->call('save')->assertReturned(false)->assertSet('open', $last)->assertHasErrors("places.{$last}.phone")
            ->call('toggle', $last)->call('showError')->assertSet('open', $last)->set("places.{$last}.phone", '0912 345 678')
            ->call('save')->assertHasNoErrors()->assertReturned(true)->call('toggle', $lw->instance()->order[0])->assertSet('open', $lw->instance()->order[0]);
        expect(array_filter(array_column(placesScreenFooter()['factories'], 'phone')))->toHaveCount($changed + 1);
    });
});

it('gives a new place a key of its own, also when it has the name of one just taken off', function (): void {
    placesScreenPut(['factories' => [['key' => 'kho', 'title' => ['vi' => 'Kho']], ['title' => ['vi' => 'Xưởng']]]]);

    placesScreenOn(function (Testable $lw): void {
        [$store, $shop] = $lw->instance()->order;
        // a place stored without a key keeps the one it is read under, whatever it is called from now on
        $lw->call('remove', $store)->call('toggle', $shop)->set("places.{$shop}.title.vi", 'Cửa hàng')->call('add');
        $lw->set("places.{$lw->instance()->open}.title.vi", 'Kho')->call('save')->assertHasNoErrors()->assertReturned(true);
    });
    expect(placesScreenFooter()['factories'])->toEqual([['key' => 'xuong', 'title' => ['vi' => 'Cửa hàng']], ['key' => 'kho-2', 'title' => ['vi' => 'Kho']]]);
});

it('offers back a removed place nobody had opened', function (): void {
    placesScreenPut(['factories' => placesScreenMany(3)]);
    placesScreenOn(function (Testable $lw): void {
        $ids = $lw->instance()->order;
        $lw->call('remove', $ids[1])->call('undoRemove')->assertSet('order', $ids)->call('toggle', $ids[1])->assertSet("places.{$ids[1]}.title.vi", 'Nơi 2');
    });
});

it('offers a removed place back where it was, with what was typed in it', function (): void {
    placesScreenPut(['factories' => placesScreenMany(3)]);

    placesScreenOn(function (Testable $lw): void {
        [$a, $b, $c] = $lw->instance()->order;
        $lw->call('toggle', $b)->set("places.{$b}.phone", '0912 345 678')
            ->call('remove', $b)->assertSet('order', [$a, $c])->assertSet('open', '')->assertSee('Đã xoá «Nơi 2»')
            ->assertDispatched('places-focus', ids: ["pl-{$c}-edit", 'pl-add'])
            ->call('undoRemove')->assertSet('order', [$a, $b, $c])->assertSet("places.{$b}.phone", '0912 345 678')
            ->assertDispatched('places-added', ids: ["pl-{$b}-edit"])
            ->call('remove', $b)->call('move', $c, -1)->call('undoRemove')->assertSet('order', [$c, $a]);   // the list has changed since
    });
});

it('draws the fields of the open place alone, and the search words of every one in each language', function (): void {
    placesScreenEnglish();
    placesScreenPut(['factories' => [
        ['key' => 'a', 'title' => ['vi' => 'Kho Hải Phòng', 'en' => 'Hai Phong warehouse'], 'address' => ['vi' => 'Số 5 Lê Lợi'], 'locality' => ['vi' => 'Ngô Quyền']],
        ['key' => 'b', 'title' => ['vi' => 'Văn phòng']],
    ]]);

    placesScreenOn(function (Testable $lw): void {
        [$a, $b] = $lw->instance()->order;
        $lw->assertSeeHtml('x-text="lost ?')   // «nothing found» counts the head office's row too
            ->assertDontSeeHtml("id=\"pl-{$a}-title\"")->assertSeeHtml('data-find="Kho Hải Phòng Hai Phong warehouse Số 5 Lê Lợi Ngô Quyền"')->assertSee('2 nơi')
            // on the element x-show is on, a redraw would leave the old words
            ->assertDontSeeHtml("wire:key=\"pl-{$a}\" data-find")->assertSeeHtml("wire:key=\"pl-{$a}\" x-show=\"hit(\$el.firstElementChild)\">")
            ->call('toggle', $a)->assertSeeHtml("id=\"pl-{$a}-title\"")->assertDontSeeHtml("id=\"pl-{$b}-title\"")
            ->call('toggle', $b)->assertDontSeeHtml("id=\"pl-{$a}-title\"")->assertSeeHtml("id=\"pl-{$b}-title\"")
            ->call('toggle', $b)->assertSet('open', '')
            ->call('setLocale', 'en')->assertSee('Văn phòng (chưa có bản Anh)')->assertSee('Để trống thì khách xem bản English thấy chữ bản Tiếng Việt.')
            ->call('setLocale', 'xx')->assertSet('locale', 'en');
    });
});

it('asks for coordinates only when there are some or they are asked for', function (): void {
    placesScreenPut(['factories' => [['key' => 'a', 'title' => 'Kho'], ['key' => 'b', 'title' => 'Xưởng', 'lat' => 21.5, 'lng' => 105.5]]]);

    placesScreenOn(function (Testable $lw): void {
        [$a, $b] = $lw->instance()->order;
        $lw->call('toggle', $a)->assertDontSeeHtml("id=\"pl-{$a}-lat\"")->call('typeCoordinates', $a)->assertSeeHtml("id=\"pl-{$a}-lat\"")
            ->assertDispatched('places-focus', ids: ["pl-{$a}-lat"])
            ->call('toggle', $b)->assertSeeHtml("id=\"pl-{$b}-lat\"");
    });
});

it('shows the website’s own number where a place has none', function (): void {
    app(Tenancy::class)->enter(1, fn () => SiteProfile::query()->updateOrCreate([], ['hotline' => '0988 777 666']));
    placesScreenPut(['factories' => placesScreenMany(1)]);
    placesScreenOn(fn (Testable $lw) => $lw->call('toggle', $lw->instance()->order[0])->assertSeeHtml('placeholder="0988 777 666"'));
});

it('refuses a value it cannot keep, at its own field with its row open, and writes nothing', function (string $field, string $value, ?string $at = null): void {
    $footer = placesScreenAwkward();
    placesScreenOn(function (Testable $lw) use ($field, $value, $at): void {
        [$a, $b] = $lw->instance()->order;
        $name = fn (string $f): string => 'places.'.strtr($f, ['{A}' => $a, '{B}' => $b]);
        $lw->call('toggle', str_contains($field, '{A}') ? $a : $b)->set($name($field), $value)->call('save')->assertReturned(false)->assertHasErrors($name($at ?? $field))
            ->assertSet('open', str_contains($field, '{A}') ? $a : $b)->assertSee('1 lỗi')->assertDispatched('places-first-error', asked: true);
    });
    expect(placesScreenFooter())->toEqual($footer)->and(placesScreenAudits())->toBe(0);
})->with([
    'an area with separators' => ['{A}.area_m2', '1.800,5'],
    'a latitude that is no number' => ['{A}.lat', '21,06'],
    'a latitude with too many decimals' => ['{A}.lat', '21.12345678'],
    'a latitude out of range' => ['{A}.lat', '91'],
    'a latitude alone' => ['{B}.lat', '21.1', '{B}.lng'],
    'a map link elsewhere' => ['{A}.map_url', 'https://example.com/m'],
    'a script as the map link' => ['{A}.map_url', 'javascript:alert(1)'],
    'a phone number with letters' => ['{A}.phone', 'goi 123'],
    'too long an address' => ['{A}.address.vi', str_repeat('a', 301), '{A}.address'],
    'an emptied name' => ['{A}.title.vi', '', '{A}.title'],
]);

it('goes to the main language when the name missing there stops the save', function (): void {
    placesScreenEnglish();
    placesScreenPut(['factories' => [['key' => 'a', 'title' => ['vi' => 'Kho', 'en' => 'Warehouse']]]]);
    placesScreenOn(function (Testable $lw): void {
        $id = $lw->instance()->order[0];
        $lw->call('toggle', $id)->set("places.{$id}.title.vi", '')->call('setLocale', 'en')->call('save')->assertReturned(false)
            ->assertSet('locale', 'vi')->assertHasErrors("places.{$id}.title")->assertSee(__('admin.places.err.default_required', ['lang' => 'Tiếng Việt']));
    });
    expect(placesScreenFooter()['factories'][0]['title'])->toEqual(['vi' => 'Kho', 'en' => 'Warehouse']);
});

it('opens the row of the first error when no field in error is on the page', function (): void {
    placesScreenPut(['factories' => placesScreenMany(2)]);
    placesScreenOn(function (Testable $lw): void {
        [$a, $b] = $lw->instance()->order;
        $lw->call('toggle', $b)->set("places.{$b}.phone", 'goi')->assertHasErrors("places.{$b}.phone")
            ->call('toggle', $b)->call('showError')->assertSet('open', $b)->assertDispatched('places-first-error', asked: true)
            ->set("places.{$b}.phone", '0912 345 678')->assertHasNoErrors();
    });
});

it('refuses a list somebody else changed meanwhile, and keeps the draft', function (): void {
    placesScreenAwkward();
    placesScreenOn(function (Testable $lw): void {
        $id = $lw->instance()->order[0];
        $lw->call('toggle', $id)->set("places.{$id}.area_m2", '1800');
        SiteSetting::query()->where('key', 'footer')->first()->update(['value' => ['factories' => [['title' => 'Khác']]]]);
        $lw->call('save')->assertReturned(false)->assertSee('Có người vừa sửa danh sách này')->assertSet("places.{$id}.area_m2", '1800')
            ->call('resetChanges')->assertSee('Khác');
    });
    expect(placesScreenFooter()['factories'])->toBe([['title' => 'Khác']]);
});

it('saves nothing when a row\'s own place cannot be found in the stored list any more', function (int $lost): void {
    placesScreenPut(['factories' => placesScreenMany(2)]);
    placesScreenOn(function (Testable $lw) use ($lost): void {
        $ids = $lw->instance()->order;
        // with its name typed anew, a row written from its changed fields alone would pass every check
        $lw->call('toggle', $ids[0])->set("places.{$ids[0]}.title.vi", 'Tên mới')->set("places.{$ids[0]}.phone", '0912 345 678');
        // as in a page opened before a release that reads the keys of the same list another way
        $page = $lw->instance();
        $page->origin = [$ids[$lost] => 'khoa-cu'] + $page->origin;
        expect($page->save())->toBeFalse()->and($page->toast)->toBe(__('admin.places.err.conflict'))
            ->and($page->getErrorBag()->all())->toBe([])->and($page->places[$ids[0]]['phone'])->toBe('0912 345 678');
    });
    expect(placesScreenFooter()['factories'])->toEqual(placesScreenMany(2))->and(placesScreenAudits())->toBe(0);
})->with(['the one that was changed' => 0, 'one nobody opened' => 1]);

it('says so when a place to be opened was taken off the list by somebody else', function (): void {
    placesScreenPut(['factories' => placesScreenMany(3)]);
    placesScreenOn(function (Testable $lw): void {
        SiteSetting::query()->where('key', 'footer')->first()->update(['value' => ['factories' => placesScreenMany(2)]]);
        $lw->call('toggle', $lw->instance()->order[2])->assertSet('open', '')->assertSet('places', [])->assertSee('Có người vừa sửa danh sách này');
    });
});

it('saves the places while the footer is changed on its own screen, and keeps that', function (): void {
    placesScreenPut(['about' => 'Cũ', 'factories' => placesScreenMany(1)]);
    placesScreenOn(function (Testable $lw): void {
        $lw->call('toggle', $lw->instance()->order[0])->set("places.{$lw->instance()->order[0]}.title.vi", 'Kho');
        SiteSetting::query()->where('key', 'footer')->first()->update(['value' => ['about' => 'Mới', 'factories' => placesScreenMany(1)]]);
        $lw->call('save')->assertReturned(true);
    });
    expect(placesScreenFooter()['about'])->toBe('Mới')->and(placesScreenFooter()['factories'][0]['title'])->toEqual(['vi' => 'Kho']);
});

it('puts a picture of the library on a place by its key, never its row id', function (): void {
    $footer = placesScreenAwkward();
    $new = placesScreenPicture('kho');

    placesScreenOn(function (Testable $lw) use ($new): void {
        $id = $lw->instance()->order[1];
        expect(json_encode([$lw->instance()->places, $lw->instance()->loaded, $lw->instance()->images]))->not->toContain('image_media_id');
        $lw->call('toggle', $id)->call('chooseImage', $id)->assertSet('showImagePicker', true)->call('pickImage', $new->id)
            ->assertSet("images.{$id}", $new->storage_key)->call('save')->assertHasNoErrors();
    });

    $stored = placesScreenFooter()['factories'];
    expect($stored[1]['image_media_id'])->toBe($new->id)->and($stored[0])->toEqual($footer['factories'][0]);
});

it('keeps the picture picked for a place when another was opened before the library came', function (): void {
    placesScreenPut(['factories' => placesScreenMany(2)]);
    $picture = placesScreenPicture('kho');

    placesScreenOn(function (Testable $lw) use ($picture): void {
        [$a, $b] = $lw->instance()->order;
        $lw->call('toggle', $a)->call('chooseImage', $a)->call('toggle', $b)->set("places.{$b}.phone", '')
            ->call('pickImage', $picture->id)->assertSet('open', $b)->assertSet("images.{$a}", $picture->storage_key)
            ->call('save')->assertHasNoErrors()->assertReturned(true);
    });
    expect(placesScreenFooter()['factories'][0]['image_media_id'] ?? null)->toBe($picture->id)
        ->and(placesScreenFooter()['factories'][1])->not->toHaveKey('image_media_id');
});

it('takes no picture of another website and none from the trash', function (): void {
    $footer = placesScreenAwkward();
    $theirs = placesScreenPicture('cua-site-hai', site: 2);
    $binned = placesScreenPicture('da-xoa');
    app(Tenancy::class)->enter(1, fn () => $binned->delete());

    placesScreenOn(function (Testable $lw) use ($theirs, $binned): void {
        $id = $lw->instance()->order[1];
        $lw->call('toggle', $id);
        foreach ([$theirs, $binned] as $media) {
            $lw->call('chooseImage', $id)->call('pickImage', $media->id);
            expect($lw->instance()->images)->not->toHaveKey($id);
        }
        $lw->call('save')->assertReturned(true);
    });
    expect(placesScreenFooter())->toEqual($footer)->and(placesScreenAudits())->toBe(0);
});

it('shows a text that is too long in the language it is too long in', function (string $how): void {
    placesScreenEnglish();
    placesScreenAwkward();
    placesScreenOn(function (Testable $lw) use ($how): void {
        $a = $lw->instance()->order[0];
        $lw->call('toggle', $a)->set("places.{$a}.address", ['vi' => 'Số 5 Lê Lợi', 'en' => str_repeat('a', StorefrontChrome::MAX_FOOTER_TEXT + 1)])
            ->call('save')->assertReturned(false)->assertHasErrors("places.{$a}.address")->assertSet('open', $a)->assertSet('locale', 'en');
        if ($how === 'later') {
            expect(substr_count($lw->html(), 'aria-invalid="true"'))->toBe(1);
            $lw->call('setLocale', 'vi')->assertHasErrors("places.{$a}.address")->assertDontSeeHtml('aria-invalid="true"')->call('close')->call('showError')->assertSet('open', $a)->assertSet('locale', 'en');
        }
    });
})->with(['at the save' => 'save', 'when its row is opened again' => 'later']);

it('says that a name is too long where it is, also when the main language has none', function (): void {
    placesScreenEnglish();
    placesScreenPut(['factories' => [['key' => 'a', 'title' => ['vi' => 'Kho', 'en' => 'Warehouse']]]]);
    placesScreenOn(function (Testable $lw): void {
        $id = $lw->instance()->order[0];
        $lw->call('toggle', $id)->set("places.{$id}.title", ['vi' => '', 'en' => str_repeat('a', StorefrontChrome::MAX_FOOTER_TEXT + 1)])
            ->call('save')->assertReturned(false)->assertSet('locale', 'en')->assertSeeHtml('aria-invalid="true"')
            ->call('setLocale', 'vi')->assertDontSeeHtml('aria-invalid="true"');
        $lw->set("places.{$id}.title.en", 'Warehouse')->call('save')->assertReturned(false)
            ->assertSet('locale', 'vi')->assertSeeHtml('aria-invalid="true"')->assertSee(__('admin.places.err.default_required', ['lang' => 'Tiếng Việt']));
    });
});

it('leaves the writing of the places to who may change the settings, whoever calls it', function (): void {
    $footer = placesScreenAwkward();
    $this->actingAs(placesScreenMember(['media.view']));
    $seen = SetSiteChrome::fingerprint($footer['factories']);
    expect(fn () => app(Tenancy::class)->enter(1, fn () => app(SetPlaces::class)->handle([['key' => 'kho', 'title' => ['vi' => 'Kho']]], $seen)))->toThrow(AuthorizationException::class);
    expect(placesScreenFooter())->toEqual($footer)->and(placesScreenAudits())->toBe(0);
});

it('saves a list an older writer stored under numbers of its own', function (): void {
    placesScreenPut(['about' => 'Cũ', 'factories' => ['1' => ['key' => 'kho', 'title' => ['vi' => 'Kho']], '4' => ['key' => 'xuong', 'title' => ['vi' => 'Xưởng']]]]);
    placesScreenOn(fn (Testable $lw) => $lw->call('toggle', $lw->instance()->order[1])->set("places.{$lw->instance()->order[1]}.phone", '0912 345 678')->call('save')->assertHasNoErrors()->assertReturned(true));
    expect(placesScreenFooter()['factories'])->toEqual([['key' => 'kho', 'title' => ['vi' => 'Kho']], ['key' => 'xuong', 'title' => ['vi' => 'Xưởng'], 'phone' => '0912 345 678']]);
});

it('opens the library only for a member who may see it', function (): void {
    placesScreenAwkward();
    placesScreenOn(fn (Testable $lw) => $lw->call('toggle', $lw->instance()->order[1])->assertSee('Chưa chọn ảnh')->assertDontSee('Chọn từ thư viện ảnh')
        ->call('chooseImage', $lw->instance()->order[1])->assertForbidden(), placesScreenMember(['settings.manage']));
});

it('keeps the classic footer of a website that never saved its own, and still gives it the places', function (): void {
    placesScreenOn(function (Testable $lw): void {
        $lw->call('add');
        $lw->set("places.{$lw->instance()->open}.title.vi", 'Kho Hải Phòng')->call('save')->assertReturned(true);
    });

    $footer = placesScreenFooter();
    expect($footer['factories'][0]['title'])->toEqual(['vi' => 'Kho Hải Phòng'])
        ->and(StorefrontChrome::hasFooter($footer))->toBeFalse()->and(StorefrontChrome::footer($footer, 'vi', 'vi', []))->toBeNull()
        ->and(StorefrontChrome::branches($footer, 'vi', 'vi', []))->toHaveCount(1);
});

it('is open to who may change the settings, closed to who may not', function (): void {
    placesScreenAwkward();
    $this->actingAs(placesScreenMember(['settings.manage']))->get('http://a.test/admin/settings/places')->assertOk()->assertSee('XƯỞNG 1');
    $this->flushSession();
    $this->actingAs(placesScreenMember(['entries.view']))->get('http://a.test/admin/settings/places')->assertForbidden();
    $this->flushSession();
    $this->actingAs(placesScreenMember(site: 2))->get('http://a.test/admin/settings/places')->assertForbidden();
});

it('refuses every action and every field once the right is gone, and writes nothing', function (string $action, array $with): void {
    $footer = placesScreenAwkward();
    $who = placesScreenMember();
    placesScreenOn(function (Testable $lw) use ($who, $action, $with): void {
        $lw->call('toggle', $lw->instance()->order[0])->set("places.{$lw->instance()->order[0]}.phone", '0912 345 678')->assertOk();
        $who->syncRoles([]);
        auth()->setUser($who->fresh());
        ($action === '$set' ? $lw->set(...$with) : $lw->call($action, ...$with))->assertForbidden();
    }, $who);
    expect(placesScreenFooter())->toEqual($footer)->and(placesScreenAudits())->toBe(0);
})->with([
    ['save', []], ['resetChanges', []], ['retry', []], ['setLocale', ['vi']], ['add', []], ['toggle', ['b0']], ['close', []], ['move', ['b0', 1]],
    ['remove', ['b0']], ['undoRemove', []], ['typeCoordinates', ['b0']], ['chooseImage', ['b0']], ['showError', []], ['$set', ['places.b0.phone', '1']],
    ['dismissToast', []], ['openImagePicker', ['single']], ['closeImagePicker', []], ['pickImage', [1]], ['$set', ['pickerSearch', 'kho']],
]);

it('takes from the browser only the fields of its own rows', function (): void {
    $footer = placesScreenAwkward();
    placesScreenOn(function (Testable $lw): void {
        $a = $lw->instance()->order[0];
        $lw->set('places.zz', ['title' => ['vi' => 'Lạ']])->set("places.{$a}.image_media_id", 99)->set("places.{$a}.key", 'khac')->call('save')->assertReturned(true);
        expect(fn () => $lw->set('images', [$a => 's/brand/khac.png']))->toThrow(CannotUpdateLockedPropertyException::class);
    });
    expect(placesScreenFooter())->toEqual($footer);
});

it('reads and writes the website it is on, and no other', function (): void {
    $footer = placesScreenAwkward();
    placesScreenPut(['about' => 'Site hai'], 2);

    placesScreenOn(function (Testable $lw): void {
        $lw->assertDontSee('XƯỞNG 1')->assertSet('order', [])->assertSee('Chưa có địa điểm nào khác')->call('add');
        $lw->set('places.'.$lw->instance()->order[0].'.title.'.app(SiteLocaleContext::class)->default(), 'Kho')->call('save')->assertHasNoErrors();
    }, site: 2);

    expect(placesScreenFooter())->toEqual($footer)
        ->and(placesScreenFooter(2)['about'])->toBe('Site hai')->and(placesScreenFooter(2)['factories'])->toHaveCount(1);
});

it('is a screen under the general information: a step of the trail, the way back, no line of its own in the menu', function (): void {
    $this->actingAs(placesScreenMember());
    $dom = new DOMDocument;
    @$dom->loadHTML('<?xml encoding="utf-8">'.$this->get('http://a.test/admin/settings/places')->assertOk()->getContent());
    $x = new DOMXPath($dom);
    $general = route('admin.settings.general');
    expect($x->query('//nav//a[contains(@href, "/admin/settings/general") and normalize-space()="Thông tin chung"]')->length)->toBeGreaterThan(0)
        ->and($x->query("//a[@data-set-back and @href='{$general}']")->length)->toBe(1)
        ->and($x->query('//*[@data-jump-back="/admin/settings/general#other-places"]')->length)->toBe(1)
        ->and($x->query('//a[@data-set-item="general" and @aria-current="true"]')->length)->toBe(1)
        ->and($x->query('//li[@x-cloak]/a[@data-set-item="places"]')->length)->toBe(1);

    $html = (string) $this->get('http://a.test/admin/settings/general')->assertOk()->assertSee('data-jump="other-places"', false)->assertSee(__('admin.gs.places_none'))->getContent();
    expect($html)->toContain('href="'.route('admin.settings.places').'"');
    placesScreenPut(['factories' => placesScreenMany(2)]);
    $this->get('http://a.test/admin/settings/general')->assertOk()->assertSee('Đang có 2 nơi.');
});

it('says that the footer shows the places only where it does', function (array $footer, bool $shown): void {
    placesScreenPut($footer + ['factories' => placesScreenMany(1)]);
    $this->actingAs(placesScreenMember());
    foreach (['places' => 'Chân trang, bản đồ và trang Liên hệ đều lấy từ đây.', 'general' => 'Chân trang, bản đồ và trang Liên hệ đều lấy từ danh sách này.'] as $screen => $sentence) {
        $page = $this->get("http://a.test/admin/settings/{$screen}")->assertOk();
        $shown ? $page->assertSee($sentence) : $page->assertDontSee($sentence);
    }
})->with([
    'the footer was saved' => [['about' => ['vi' => 'Giới thiệu']], true],
    'only the places were saved' => [[StorefrontChrome::PLACES_ONLY => true], false],
]);

it('is found in the settings search by every word for a place', function (string $word): void {
    DB::connection('pgsql_admin')->table('site_modules')->insertOrIgnore(['site_id' => 1, 'module_key' => 'settings', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    $this->actingAs(placesScreenMember());
    expect((string) json_encode($this->getJson('http://a.test/admin/search/quick?q='.urlencode($word))->assertOk()->json(), JSON_UNESCAPED_SLASHES))->toContain('/admin/settings/places');
})->with(['chi nhánh', 'cơ sở', 'cửa hàng', 'văn phòng', 'kho', 'xưởng', 'nhà máy', 'showroom', 'bản đồ']);

it('keeps a stored map link of the longest length whole when another field is edited', function (): void {
    config(['cms.map_hosts' => ['maps.app.goo.gl']]);
    $url = str_pad('https://maps.app.goo.gl/', SafeLink::MAX_LENGTH, 'a');
    placesScreenPut(['factories' => [['key' => 'kho', 'title' => ['vi' => 'Kho'], 'map_url' => $url]]]);
    placesScreenOn(function (Testable $lw): void {
        $id = $lw->instance()->order[0];
        $lw->call('toggle', $id)->set("places.{$id}.phone", '0912 345 678')->call('save')->assertHasNoErrors()->assertReturned(true);
    });
    expect(placesScreenFooter()['factories'][0])->toMatchArray(['map_url' => $url, 'phone' => '0912 345 678']);
});

it('says which map links it takes, as the platform is set', function (array $hosts, string $url, bool $taken): void {
    config(['cms.map_hosts' => $hosts]);
    placesScreenPut(['factories' => placesScreenMany(1)]);
    $names = __('admin.places.hint.map_url_hosts', ['hosts' => implode(', ', $hosts)]);
    placesScreenOn(function (Testable $lw) use ($hosts, $url, $taken, $names): void {
        $id = $lw->instance()->order[0];
        $lw->call('toggle', $id);
        $hosts === [] ? $lw->assertDontSee($names) : $lw->assertSee($names);
        $lw->set("places.{$id}.map_url", $url);
        $taken ? $lw->assertHasNoErrors() : $lw->assertHasErrors("places.{$id}.map_url")
            ->assertSee($hosts === [] ? __('admin.places.err.map_url_invalid') : __('admin.places.err.map_url_hosts', ['hosts' => implode(', ', $hosts)]));
    });
})->with([
    'no host set: any website' => [[], 'https://ban-do.example/m', true],
    'no host set: no web link' => [[], 'ban do', false],
    'a host set: that one' => [['maps.example', 'bando.example'], 'https://maps.example/m', true],
    'a host set: another' => [['maps.example', 'bando.example'], 'https://www.google.com/maps', false],
]);

it('opens with the same few reads however long the list is', function (): void {
    $reads = function (int $n): int {
        placesScreenPut(['factories' => array_map(static fn (array $place): array => $place + ['image_media_id' => placesScreenPicture("anh-{$n}-{$place['key']}")->id], placesScreenMany($n))]);
        $member = placesScreenMember();
        app()->forgetScopedInstances();
        DB::flushQueryLog();
        DB::enableQueryLog();
        placesScreenOn(fn (Testable $lw) => $lw->assertSet('failed', false), $member);
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    };
    $reads(2); // what the first page of a test run reads once
    $few = $reads(1);

    expect($reads(12))->toBe($few)->and($few)->toBeLessThanOrEqual(16);
});
