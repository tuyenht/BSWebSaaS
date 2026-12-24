<?php

use App\Modules\Admin\Notifications\EmailChangedNotification;
use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Monitoring\Support\NoticeMailer;
use App\Modules\Shared\Support\PlatformBrand;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;

/*
 * The one reader of the platform's name, tagline and support channels: what staff saved, field by
 * field, else the server's configuration; read once per request, shared between processes for a minute, and
 * answered from the last known values while the database does not answer.
 */

const PB_CACHE = 'platform-brand:v1';

function pbClear(): void
{
    DB::connection('pgsql_admin')->table('platform_settings')->where('group_name', PlatformBrand::GROUP)->delete();
}

beforeEach(function (): void {
    pbClear();
    config([
        'admin.brand.name' => 'Máy chủ', 'admin.brand.tagline' => 'Khẩu hiệu máy chủ',
        'support.mailbox' => 'may-chu@nen-tang.test', 'support.phone' => '1900 0000', 'support.zalo' => '0900 000 000',
    ]);
    $this->reads = 0;
    DB::listen(function (QueryExecuted $q): void {
        $this->reads += (int) (str_contains($q->sql, 'platform_settings') && str_starts_with($q->sql, 'select') && in_array(PlatformBrand::GROUP, $q->bindings, true));
    });
});

afterEach(fn () => pbClear());

/** Writes the row the way another process would: neither the model's hooks nor this process hears of it. */
function pbElsewhere(string $json): void
{
    pbClear();
    DB::connection('pgsql_admin')->table('platform_settings')->insert(['group_name' => PlatformBrand::GROUP, 'key' => PlatformBrand::KEY,
        'value' => $json, 'created_at' => now(), 'updated_at' => now()]);
}

/** The reader as the next request gets it. */
function pbNext(): PlatformBrand
{
    app()->forgetScopedInstances();

    return app(PlatformBrand::class);
}

/** @return list<string> name, tagline, support e-mail, phone, Zalo, help mailbox */
function pbAll(PlatformBrand $brand): array
{
    return [$brand->name(), $brand->tagline(), $brand->supportEmail(), $brand->supportPhone(), $brand->supportZalo(), $brand->helpMailbox()];
}

const PB_SERVER = ['Máy chủ', 'Khẩu hiệu máy chủ', 'may-chu@nen-tang.test', '1900 0000', '0900 000 000', 'may-chu@nen-tang.test'];

/** Makes every read of the table fail, as when the database does not answer. */
function pbBreakDatabase(): void
{
    DB::connection()->beforeExecuting(function (string $sql): void {
        if (str_contains($sql, 'platform_settings')) {
            throw new RuntimeException('the database does not answer');
        }
    });
}

it('follows the server\'s configuration while nothing is saved, and asks once for many values', function (): void {
    expect(pbAll(pbNext()))->toBe(PB_SERVER)->and($this->reads)->toBe(1);

    // "nothing saved" is shared too: the next request does not ask again
    expect(pbAll(pbNext()))->toBe(PB_SERVER)->and($this->reads)->toBe(1);
});

it('remembers the row only: a changed configuration shows at once', function (): void {
    $brand = pbNext();
    $brand->name();
    config(['admin.brand.name' => 'Máy chủ mới']);

    expect($brand->name())->toBe('Máy chủ mới');
});

it('uses the sender\'s address when the server names no support mailbox', function (): void {
    config(['support.mailbox' => '', 'mail.from.address' => 'gui@nen-tang.test']);

    expect(pbNext()->supportEmail())->toBe('gui@nen-tang.test')->and(pbNext()->helpMailbox())->toBe('gui@nen-tang.test');
});

it('gives each saved field, the others still from the server', function (): void {
    pbElsewhere('{"name":"Nền tảng mới","support_email":"giup@nen-tang.test"}');

    expect(pbAll(pbNext()))->toBe(['Nền tảng mới', 'Khẩu hiệu máy chủ', 'giup@nen-tang.test', '1900 0000', '0900 000 000', 'giup@nen-tang.test']);
});

it('shows no channel saved blank, keeps the help mailbox, and never a blank name', function (): void {
    pbElsewhere('{"name":"","tagline":" ","support_email":"","support_phone":"","support_zalo":""}');

    expect(pbAll(pbNext()))->toBe(['Máy chủ', 'Khẩu hiệu máy chủ', '', '', '', 'may-chu@nen-tang.test']);
});

it('falls back to the server on a row that is not a set of texts', function (string $json): void {
    pbElsewhere($json);

    expect(pbAll(pbNext()))->toBe(PB_SERVER);
})->with(['a text' => '"abc"', 'a list' => '["a","b"]', 'null' => 'null', 'a number' => '5', 'fields of another kind' => '{"name":["x"],"support_phone":7,"support_email":null}']);

it('uses the shared copy for a minute, then sees what another process wrote', function (): void {
    $this->freezeSecond();
    pbNext()->name();
    pbElsewhere('{"name":"Từ nơi khác"}');

    $this->travel(PlatformBrand::FRESH - 1)->seconds();
    expect(pbNext()->name())->toBe('Máy chủ')->and($this->reads)->toBe(1);

    $this->travel(1)->seconds();
    expect(pbNext()->name())->toBe('Từ nơi khác')->and($this->reads)->toBe(2);
});

it('sees another process\'s write in the next request once the shared copy is dropped', function (): void {
    pbNext()->name();
    pbElsewhere('{"name":"Từ nơi khác"}');
    Cache::forget(PB_CACHE);

    expect(pbNext()->name())->toBe('Từ nơi khác');
});

it('answers a failed read from the last known values for a day, then from the server\'s, and reports it', function (): void {
    Exceptions::fake();
    $this->freezeSecond();
    pbElsewhere('{"name":"Đã lưu","support_phone":""}');
    pbNext()->name();
    pbBreakDatabase();

    $this->travel(PlatformBrand::KEEP - 1)->seconds();
    $brand = pbNext();
    expect($brand->name())->toBe('Đã lưu')->and($brand->supportPhone())->toBe('');
    Exceptions::assertReportedCount(1); // once for the request, not once per value

    $this->travel(2)->seconds();
    expect(pbNext()->name())->toBe('Máy chủ');
});

it('leaves the database alone when told to, using the last known values however old they are', function (): void {
    $this->freezeSecond();
    pbElsewhere('{"name":"Đã lưu"}');
    pbNext()->name();
    $this->travel(PlatformBrand::FRESH + 5)->seconds();
    $reads = $this->reads;

    $brand = pbNext();
    $brand->stayOffDatabase();
    expect($brand->name())->toBe('Đã lưu');

    Cache::forget(PB_CACHE);
    $brand = pbNext();
    $brand->stayOffDatabase();
    expect(pbAll($brand))->toBe(PB_SERVER)->and($this->reads)->toBe($reads);

    // the next request asks again
    expect(pbNext()->name())->toBe('Đã lưu');
});

it('still answers when the shared cache fails', function (): void {
    Exceptions::fake();
    pbElsewhere('{"name":"Đã lưu"}');
    $store = Mockery::mock(Store::class);
    foreach (['get', 'put', 'forget', 'many', 'putMany', 'forever'] as $method) {
        $store->shouldReceive($method)->andThrow(new RuntimeException('the cache does not answer'));
    }
    $store->shouldReceive('getPrefix')->andReturn('');
    $brand = new PlatformBrand(new Repository($store));

    expect($brand->name())->toBe('Đã lưu');
    $brand->forget();
    expect($brand->name())->toBe('Đã lưu');
});

it('drops the shared copy once a write is committed, and shows the writer its own value before that', function (): void {
    pbNext()->name();

    DB::transaction(function (): void {
        app(PlatformSettings::class)->put(PlatformBrand::GROUP, PlatformBrand::KEY, ['name' => 'Đang ghi']);
        expect(app(PlatformBrand::class)->name())->toBe('Đang ghi')
            ->and(Cache::get(PB_CACHE)['value'])->toBe([]);
    });

    expect(Cache::get(PB_CACHE))->toBeNull()->and(pbNext()->name())->toBe('Đang ghi');
});

it('leaves the shared copy as it was when the write is rolled back', function (): void {
    pbNext()->name();
    $before = Cache::get(PB_CACHE);

    try {
        DB::transaction(function (): void {
            app(PlatformSettings::class)->put(PlatformBrand::GROUP, PlatformBrand::KEY, ['name' => 'Bỏ dở']);
            app(PlatformBrand::class)->name();
            throw new RuntimeException('rolled back');
        });
    } catch (RuntimeException) {
    }

    expect(Cache::get(PB_CACHE))->toBe($before);
    Cache::forget(PB_CACHE);
    $reads = $this->reads;
    // the same request remembers and shares the row again: one read for every value
    expect(pbAll(app(PlatformBrand::class)))->toBe(PB_SERVER)->and($this->reads)->toBe($reads + 1)
        ->and(pbNext()->name())->toBe('Máy chủ')->and($this->reads)->toBe($reads + 1);
});

it('shares nothing while an earlier write is still open after a later one was undone', function (): void {
    DB::transaction(function (): void {
        app(PlatformSettings::class)->put(PlatformBrand::GROUP, PlatformBrand::KEY, ['name' => 'Lần một']);
        try {
            DB::transaction(function (): void {
                app(PlatformSettings::class)->put(PlatformBrand::GROUP, PlatformBrand::KEY, ['name' => 'Lần hai']);
                throw new RuntimeException('only the second');
            });
        } catch (RuntimeException) {
        }
        expect(app(PlatformBrand::class)->name())->toBe('Lần một')->and(Cache::get(PB_CACHE))->toBeNull();
    });

    expect(pbNext()->name())->toBe('Lần một');
});

it('names the sender of an error notice without asking the database, which may be what failed', function (): void {
    $prefix = enableMonitoring();
    config(['mail.mailers.monitoring.from.name' => '']);
    pbElsewhere('{"name":"Đã lưu"}');
    Cache::forget(PB_CACHE);
    pbNext();

    try {
        // the database answers here, so a reader that asked it would show the saved name
        report(new RuntimeException('the database does not answer'));
        sendMonitoringNotices();
        expect(monitoringMails()[0]->getFrom()[0]->getName())->toBe('Máy chủ')->and($this->reads)->toBe(0);

        Cache::put(PB_CACHE, ['at' => now()->subHour()->getTimestamp(), 'value' => ['name' => 'Đã lưu']], 600);
        app()->forgetScopedInstances();
        report(new LogicException('another fault'));
        sendMonitoringNotices();
        expect(monitoringMails()[1]->getFrom()[0]->getName())->toBe('Đã lưu')->and($this->reads)->toBe(0);
    } finally {
        forgetMonitoringKeys($prefix);
    }
});

it('leaves the rest of the unit of work its stored name after a notice sent inline', function (): void {
    $prefix = enableMonitoring();
    config(['mail.mailers.monitoring.from.name' => '']);
    pbElsewhere('{"name":"Đã lưu"}');
    Cache::forget(PB_CACHE);
    pbNext();

    try {
        app(NoticeMailer::class)->sendPlain('Thư', 'Nội dung');
        expect(monitoringMails()[0]->getFrom()[0]->getName())->toBe('Máy chủ')
            ->and(app(PlatformBrand::class)->name())->toBe('Đã lưu');
    } finally {
        forgetMonitoringKeys($prefix);
    }
});

it('is a new reader for every request', function (): void {
    $first = app(PlatformBrand::class);
    expect(app(PlatformBrand::class))->toBe($first)->and(pbNext())->not->toBe($first);

    $statics = array_filter((new ReflectionClass(PlatformBrand::class))->getProperties(), fn (ReflectionProperty $p): bool => $p->isStatic());
    expect($statics)->toBe([]);
});

it('gives the address chosen for support, and never the sender\'s in its place', function (): void {
    config(['mail.from.address' => 'gui@trang-khac.test']);
    expect(pbNext()->chosenSupportEmail())->toBe('may-chu@nen-tang.test'); // the server's
    config(['support.mailbox' => '']);
    expect(pbNext()->chosenSupportEmail())->toBe('')
        ->and(pbNext()->supportEmail())->toBe('gui@trang-khac.test');

    $mail = fn (): string => implode("\n", (new EmailChangedNotification('09:30 25/12/2026', 'n***@congty.vn'))->toMail(new AnonymousNotifiable)->introLines);
    app(PlatformSettings::class)->put(PlatformBrand::GROUP, PlatformBrand::KEY, ['support_email' => 'ho-tro@nen-tang.test']);
    expect(pbNext()->chosenSupportEmail())->toBe('ho-tro@nen-tang.test')
        ->and($mail())->toContain('ho-tro@nen-tang.test');
    app(PlatformSettings::class)->put(PlatformBrand::GROUP, PlatformBrand::KEY, ['support_email' => '']); // hidden by staff
    expect(pbNext()->chosenSupportEmail())->toBe('')
        ->and($mail())->not->toContain('@nen-tang.test')->not->toContain('@trang-khac.test');
});
