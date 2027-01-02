<?php

use App\Modules\Admin\Jobs\MakeSiteExport;
use App\Modules\Admin\Livewire\Settings\DataExport;
use App\Modules\Admin\Models\SiteExport;
use App\Modules\Admin\Navigation\SettingsMenu;
use App\Modules\Admin\Support\SiteExport\SiteExportAccess;
use App\Modules\Admin\Support\SiteExport\SiteExportOutcome;
use App\Modules\Admin\Support\SiteExport\SiteExportStorage;
use App\Modules\Cms\Models\MemberCategoryScope;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\Bytes;
use App\Modules\Tenancy\Context\Tenancy;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;

/*
 * «Dữ liệu & Phục hồi», group «Xuất dữ liệu»: the action row in each of its states, the press, and the
 * download, which asks for the rights again, writes its audit row and only then hands out a signed address.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate site_exports, audit_logs, users restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    Cache::flush();
    Storage::fake('exports');
    Queue::fake();
    app()->setLocale('vi');
    $this->travelTo('2027-01-01 03:00:00+00:00');
});

const DXS_RIGHTS = ['settings.manage', 'entries.view', 'entries.edit.any', 'catalog.view'];

/** @param  list<string>  $rights */
function dxsMember(int $site = 1, array $rights = DXS_RIGHTS): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter($site, fn () => grantRole($user, 'dxs-'.md5(implode(',', $rights)), $rights));
    app(TeamContext::class)->forget();

    return $user->fresh();
}

/** @param  array<string, mixed>  $with */
function dxsExport(string $status, array $with = [], int $site = 1): SiteExport
{
    return app(Tenancy::class)->enter($site, function () use ($status, $with): SiteExport {
        $ulid = (string) Str::ulid();
        $kept = in_array($status, ['ready', 'expired'], true);

        return SiteExport::query()->create([
            'ulid' => $ulid, 'scope' => 'content', 'format' => 'archive', 'status' => $status, 'locale' => 'vi', 'day' => '2027-01-01',
            'requested_at' => now(), 'started_at' => $status === 'queued' ? null : now(),
            'finished_at' => in_array($status, ['queued', 'running'], true) ? null : now(),
            'expires_at' => $kept ? now()->addDay() : null, 'bytes' => $kept ? 2048 : null,
            'storage_key' => $status === 'ready' ? SiteExportStorage::key((string) Str::ulid(), $ulid) : null,
            'error_code' => $status === 'failed' ? 'size' : null,
            ...$with,
        ]);
    });
}

/** @return array{state: string, says: string, act: string, button: string, polls: bool, off: bool} what the row shows */
function dxsRow(User $user, string $host = 'a.test'): array
{
    app(TeamContext::class)->forget();
    $html = (string) test()->actingAs($user)->withSession(['locale' => 'vi'])->get('http://'.$host.'/admin/settings/backup')->assertOk()->getContent();
    $dom = HTMLDocument::createFromString($html, LIBXML_NOERROR);
    $words = fn (string $css): string => trim((string) preg_replace('/\s+/', ' ', (string) $dom->querySelector($css)?->textContent));

    return [
        'state' => (string) $dom->querySelector('[data-export-state]')?->getAttribute('data-export-state'),
        'says' => $words('#dx-says'),
        'act' => (string) $dom->querySelector('#dx-go')?->getAttribute('data-act'),
        'button' => $words('#dx-go'),
        'polls' => $dom->querySelector('[wire\\:key="dx-poll"]:not([hidden])')?->hasAttribute('wire:poll.5s.visible') === true,
        'off' => $dom->querySelector('#dx-go')?->getAttribute('aria-disabled') === 'true' && $dom->querySelector('#dx-format')?->hasAttribute('disabled') === true,
    ];
}

/** @return list<string> the audit actions written so far */
function dxsAudits(): array
{
    return DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'like', 'settings.content_export.%')->orderBy('id')->pluck('action')->all();
}

function dxsDownload(User $user, SiteExport $export, string $query = ''): TestResponse
{
    app(TeamContext::class)->forget();

    return test()->actingAs($user)->get('http://a.test/admin/settings/backup/download/'.$export->ulid.$query);
}

it('says in the action row how the newest export stands, and asks again by itself only while one is waited for', function (): void {
    $user = dxsMember();

    expect(dxsRow($user))->toBe(['state' => 'none', 'says' => __('site_export.screen.none'), 'act' => 'create', 'button' => 'Tạo bản xuất', 'polls' => false, 'off' => false]);

    $export = dxsExport('queued');
    expect(dxsRow($user))->toBe(['state' => 'queued', 'says' => __('site_export.screen.queued'), 'act' => 'none', 'button' => 'Đang tạo…', 'polls' => true, 'off' => true]);

    app(Tenancy::class)->enter(1, fn () => $export->update(['status' => 'running', 'started_at' => now()]));
    expect(dxsRow($user))->toBe(['state' => 'running', 'says' => __('site_export.screen.running'), 'act' => 'none', 'button' => 'Đang tạo…', 'polls' => true, 'off' => true]);

    // the times are the website's own: 03:00 UTC is 10:00 there
    app(Tenancy::class)->enter(1, fn () => $export->update(['status' => 'ready', 'finished_at' => now(), 'expires_at' => now()->addDay(), 'storage_key' => 'exports/x/y', 'bytes' => 2048]));
    $row = dxsRow($user);
    expect($row)->toMatchArray(['state' => 'ready', 'act' => 'download', 'button' => 'Tải về', 'polls' => false])
        ->and($row['says'])->toContain('10:00', '01/01/2027', '02/01/2027');

    // its time over, not swept yet: no longer offered
    $this->travelTo('2027-01-02 03:00:01+00:00');
    expect(dxsRow($user))->toMatchArray(['state' => 'expired', 'act' => 'create', 'button' => 'Tạo bản xuất', 'polls' => false, 'off' => false]);
});

it('gives the reason of a failed export in words, with a new press', function (string $code): void {
    dxsExport('failed', ['error_code' => $code]);

    $row = dxsRow(dxsMember());
    expect($row)->toMatchArray(['state' => 'failed', 'act' => 'create', 'button' => 'Tạo bản xuất'])
        ->and($row['says'])->toContain(__('site_export.error.'.$code), '10:00, ');
})->with(['disk', 'size', 'time', 'storage', 'fault', 'busy', 'right', 'too_many', 'reading']);

it('says before the press that today is used up, when a file of today is gone already', function (): void {
    dxsExport('expired', ['expires_at' => now()->subMinute()]);

    expect(dxsRow(dxsMember()))->toMatchArray(['state' => 'used', 'says' => __('site_export.screen.used'), 'act' => 'none', 'button' => 'Tạo bản xuất']);
});

it('starts one export with the chosen format, and a second press says there is one already', function (): void {
    $user = dxsMember();
    $press = fn () => app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($user)->test(DataExport::class)->set('format', 'csv')->call('createExport'));

    $press()->assertSet('toast', __('site_export.screen.started'))->assertSee('Đang tạo…');
    $press()->assertSet('toast', __('site_export.screen.already'));

    $rows = DB::connection('pgsql_admin')->table('site_exports')->get(['site_id', 'format', 'status', 'requested_by']);
    expect($rows)->toHaveCount(1)
        ->and((array) $rows[0])->toBe(['site_id' => 1, 'format' => 'csv', 'status' => 'queued', 'requested_by' => $user->id])
        ->and(dxsAudits())->toBe(['settings.content_export.created']);
    Queue::assertPushed(MakeSiteExport::class, 1);
});

it('says it can be tried again tomorrow after three failed ones, and refuses the press', function (): void {
    $user = dxsMember();
    dxsExport('failed');
    dxsExport('failed');
    expect(dxsRow($user))->toMatchArray(['state' => 'failed', 'act' => 'create']);
    dxsExport('failed');

    expect(dxsRow($user))->toMatchArray(['state' => 'failed', 'says' => 'Website có nhiều nội dung hơn một tệp chứa được. Định dạng chỉ gồm các bảng nhẹ hơn nhiều. Hôm nay website đã thử 3 lần mà chưa thành công. Bạn có thể thử lại vào ngày mai.', 'act' => 'none', 'polls' => false, 'off' => true]);
    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($user)->test(DataExport::class)->call('createExport')
        ->assertSet('toast', 'Website có nhiều nội dung hơn một tệp chứa được. Định dạng chỉ gồm các bảng nhẹ hơn nhiều. Hôm nay website đã thử 3 lần mà chưa thành công. Bạn có thể thử lại vào ngày mai.'));
    expect(DB::connection('pgsql_admin')->table('site_exports')->count())->toBe(3);
    Queue::assertNothingPushed();

    $this->travelTo('2027-01-01 17:00:00+00:00');   // midnight there
    expect(dxsRow($user))->toMatchArray(['state' => 'failed', 'act' => 'create', 'off' => false]);
});

it('starts none while the file of an earlier day is still kept', function (): void {
    dxsExport('ready', ['day' => '2026-12-31', 'expires_at' => now()->addHours(3)]);
    $user = dxsMember();

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($user)->test(DataExport::class)->call('createExport')->assertSet('toast', __('site_export.screen.already')));
    expect(DB::connection('pgsql_admin')->table('site_exports')->count())->toBe(1);
});

it('refuses a scope or a format sent by hand', function (string $field, mixed $value): void {
    $user = dxsMember();
    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($user)->test(DataExport::class)->set($field, $value)->assertStatus(422));
    expect(DB::connection('pgsql_admin')->table('site_exports')->count())->toBe(0);
})->with([['format', 'pdf'], ['format', ['archive']], ['format', null], ['scope', 'everything'], ['scope', ['content']], ['scope', 'media'], ['scope', 'site']]);

it('starts nothing for a scope the member is not offered, or a format that does not fit, whatever the browser sends beside the press', function (array $rights, array $updates): void {
    $user = dxsMember(1, $rights);
    $html = (string) $this->actingAs($user)->withSession(['locale' => 'vi'])->get('http://a.test/admin/settings/backup')->assertOk()->getContent();
    expect(preg_match('/wire:snapshot="([^"]*data-export[^"]*)"/', $html, $found))->toBe(1);
    $this->withHeader('X-Livewire', '1')->postJson('http://a.test/livewire/update', ['components' => [[
        'snapshot' => html_entity_decode($found[1]), 'updates' => $updates, 'calls' => [['method' => 'createExport', 'params' => [], 'metadata' => []]],
    ]]])->assertStatus(422);

    expect(DB::connection('pgsql_admin')->table('site_exports')->count())->toBe(0);
    Queue::assertNothingPushed();
})->with([
    'the library without its right' => [DXS_RIGHTS, ['scope' => 'media']],
    'the whole website without the library' => [DXS_RIGHTS, ['scope' => 'site']],
    'the content without its rights' => [['settings.manage', 'media.view'], ['scope' => 'content']],
    'tables of the whole website' => [[...DXS_RIGHTS, 'media.view'], ['scope' => 'site', 'format' => 'csv']],
    'tables of the library' => [[...DXS_RIGHTS, 'media.view'], ['scope' => 'media', 'format' => 'csv']],
]);

it('lists the entry for who may take out the content, the library or both', function (array $rights): void {
    $this->actingAs(dxsMember(1, $rights));

    expect(app(Tenancy::class)->enter(1, fn (): array => array_column(SettingsMenu::sections(), 'key')))->toContain('backup');
})->with(['the content' => [DXS_RIGHTS], 'the library' => [['settings.manage', 'media.view']], 'both' => [[...DXS_RIGHTS, 'media.view']]]);

it('lists the entry not for who may take nothing out, and tells another settings manager what is missing', function (array $rights): void {
    $user = dxsMember(1, $rights);
    $this->actingAs($user);
    $keys = app(Tenancy::class)->enter(1, fn (): array => array_column(SettingsMenu::sections(), 'key'));
    expect($keys)->toContain('general')->not->toContain('backup');

    dxsExport('ready');
    $this->withSession(['locale' => 'vi'])->get('http://a.test/admin/settings/backup')->assertOk()
        ->assertSee('<title>Dữ liệu &amp; Phục hồi — ', false)->assertSee(__('site_export.screen.noperm_title'))->assertDontSee('id="dx-go"', false);
    app(TeamContext::class)->forget();
    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($user)->test(DataExport::class)->call('createExport')->assertForbidden());
    expect(dxsAudits())->toBe([]);
})->with([[['settings.manage', 'entries.view', 'entries.edit.any']], [['settings.manage', 'catalog.view']], [['settings.manage', 'entries.view', 'catalog.view']]]);

it('gives the whole file to no member limited to some categories, and tells them why', function (string $vocabulary): void {
    $user = dxsMember();
    $export = dxsExport('ready');
    app(Tenancy::class)->enter(1, function () use ($user, $vocabulary): void {
        $category = Taxonomy::query()->create(['vocabulary' => $vocabulary, 'position' => 0]);
        MemberCategoryScope::query()->create(['user_id' => $user->id, 'taxonomy_id' => $category->id]);
    });

    $this->actingAs($user)->withSession(['locale' => 'vi'])->get('http://a.test/admin/settings/backup')->assertOk()
        ->assertSee(__('site_export.screen.noperm_limited'))->assertDontSee('id="dx-go"', false);
    $keys = fn (): array => app(Tenancy::class)->enter(1, fn (): array => array_column(SettingsMenu::sections(), 'key'));
    expect($keys())->toContain('general')->not->toContain('backup');
    dxsDownload($user, $export)->assertForbidden();
    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($user)->test(DataExport::class)->call('createExport')->assertForbidden());
    expect(dxsAudits())->toBe([]);
})->with(['post_cat', 'product_cat']);

it('stays closed to a member who does not manage the settings', function (): void {
    $user = dxsMember(1, ['entries.view', 'catalog.view']);
    $export = dxsExport('ready');

    $this->actingAs($user)->get('http://a.test/admin/settings/backup')->assertForbidden();
    dxsDownload($user, $export)->assertForbidden();
    expect(dxsAudits())->toBe([]);
});

it('writes the audit row, then hands out a short signed address that saves the file under the website\'s name and the day', function (): void {
    $user = dxsMember();
    $export = dxsExport('ready');
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['name' => 'Nước sạch "Đo Đo" / Hà Nội']);
    $asked = [];
    Storage::disk('exports')->buildTemporaryUrlsUsing(function (string $path, DateTimeInterface $until, array $options) use (&$asked): string {
        $asked = [$path, $until->getTimestamp() - now()->getTimestamp(), $options, dxsAuditsInRequest()];

        return 'https://store.example.test/signed?X-Amz-Signature=abc';
    });

    $answer = dxsDownload($user, $export)->assertRedirect('https://store.example.test/signed?X-Amz-Signature=abc')
        ->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Content-Type-Options', 'nosniff');
    expect((string) $answer->headers->get('Cache-Control'))->toContain('no-store')
        ->and($asked)->toBe([$export->storage_key, 60, [
            'ResponseContentType' => 'application/octet-stream',
            'ResponseContentDisposition' => 'attachment; filename=nuoc-sach-do-do-ha-noi-2027-01-01.zip',
            'ResponseCacheControl' => 'no-store, private',
        ], 1])
        ->and(dxsAudits())->toBe(['settings.content_export.downloaded']);

    // the address is nowhere on the page
    expect((string) $this->actingAs($user)->get('http://a.test/admin/settings/backup')->getContent())
        ->not->toContain('X-Amz-Signature')->not->toContain($export->storage_key);
});

/** An export of the library in $files files, offered now. */
function dxsLibrary(int $files, string $scope = 'media'): SiteExport
{
    return dxsExport('ready', ['scope' => $scope, 'files' => array_fill(0, $files, ['bytes' => 10, 'pictures' => 1])]);
}

it('hands out the file the address names, and knows no other', function (): void {
    $user = dxsMember(1, ['settings.manage', 'media.view']);
    $export = dxsLibrary(3);
    $asked = [];
    Storage::disk('exports')->buildTemporaryUrlsUsing(function (string $path, DateTimeInterface $until, array $options) use (&$asked): string {
        $asked[] = [$path, Str::after($options['ResponseContentDisposition'], 'filename=')];

        return 'https://store.example.test/signed';
    });
    foreach (['', '?tep=1', '?tep=2', '?tep=3'] as $query) {
        dxsDownload($user, $export, $query)->assertRedirect('https://store.example.test/signed');
    }
    expect($asked)->toBe([
        [$export->storage_key, 'a-2027-01-01-1.zip'], [$export->storage_key, 'a-2027-01-01-1.zip'],
        [$export->storage_key.'-2', 'a-2027-01-01-2.zip'], [$export->storage_key.'-3', 'a-2027-01-01-3.zip'],
    ]);
    $rows = DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'settings.content_export.downloaded')->orderBy('id')->pluck('meta')
        ->map(fn (string $meta): array => json_decode($meta, true))->all();
    expect(array_column($rows, 'file'))->toBe([1, 1, 2, 3])->and($rows[0])->toMatchArray(['scope' => 'media', 'format' => 'archive']);

    foreach (['?tep=0', '?tep=4', '?tep=99', '?tep=abc', '?tep=-1', '?tep=01', '?tep=1.5', '?tep=', '?tep[]=1', '?tep=99999999999999999999'] as $query) {
        $this->travel(1)->minutes();   // past the limit of downloads a minute
        dxsDownload($user, $export, $query)->assertNotFound();
    }
    expect($asked)->toHaveCount(4)->and(dxsAudits())->toHaveCount(4);
});

it('offers an export made before files were counted as its one file', function (): void {
    $user = dxsMember();
    $export = dxsExport('ready');
    Storage::disk('exports')->buildTemporaryUrlsUsing(fn (string $path, DateTimeInterface $until, array $options): string => 'https://store.example.test/'.$path.'?'.$options['ResponseContentDisposition']);

    expect((string) dxsDownload($user, $export, '?tep=1')->headers->get('Location'))->toContain($export->storage_key.'?')->toContain('filename=a-2027-01-01.zip');
    dxsDownload($user, $export, '?tep=2')->assertNotFound();
});

it('gives the library to no member who does not see it, nor the content beside it', function (): void {
    dxsDownload(dxsMember(), $export = dxsLibrary(1))->assertForbidden();
    app(Tenancy::class)->enter(1, fn () => $export->update(['scope' => 'site']));
    dxsDownload(dxsMember(), $export)->assertForbidden();
    dxsDownload(dxsMember(1, ['settings.manage', 'media.view']), $export)->assertForbidden();
    expect(dxsAudits())->toBe([]);

    Storage::disk('exports')->buildTemporaryUrlsUsing(fn (): string => 'https://store.example.test/signed');
    dxsDownload(dxsMember(1, [...DXS_RIGHTS, 'media.view']), $export)->assertRedirect('https://store.example.test/signed');
});

/** The download rows this request has written, seen from its own transaction. */
function dxsAuditsInRequest(): int
{
    return DB::table('audit_logs')->where('action', 'settings.content_export.downloaded')->count();
}

it('gives nothing once a right is lost, though the screen showed the button', function (string $lost): void {
    $user = dxsMember();
    $export = dxsExport('ready');
    expect(dxsRow($user)['act'])->toBe('download');

    app(Tenancy::class)->enter(1, function () use ($user, $lost): void {
        $user->fresh()?->roles()->detach();
        grantRole($user->fresh() ?? $user, 'dxs-less-'.$lost, array_values(array_diff(DXS_RIGHTS, [$lost])));
    });
    dxsDownload($user->fresh() ?? $user, $export)->assertForbidden();
    expect(dxsAudits())->toBe([]);
})->with(DXS_RIGHTS);

it('knows no export of another website, by its ulid or on its screen', function (): void {
    $theirs = dxsExport('ready', [], 2);
    $user = dxsMember();

    dxsDownload($user, $theirs)->assertNotFound();
    expect(dxsRow($user)['state'])->toBe('none')
        ->and(dxsAudits())->toBe([]);
    $this->actingAs($user)->get('http://a.test/admin/settings/backup/download/1')->assertNotFound();
});

it('leads a press on a file that is not offered back to the screen, which says so', function (string $status, array $with): void {
    $export = dxsExport($status, $with);

    $user = dxsMember();
    dxsDownload($user, $export)->assertRedirect(route('admin.settings.backup'))->assertSessionHas('site_export.notice');
    expect(dxsAudits())->toBe([]);
    $this->actingAs($user)->withSession(['locale' => 'vi', 'site_export.notice' => __('site_export.screen.gone')])
        ->get('http://a.test/admin/settings/backup')->assertSee(__('site_export.screen.gone'));
})->with([
    'running' => ['running', []],
    'failed' => ['failed', []],
    'swept' => ['expired', []],
    'its time over' => ['ready', ['expires_at' => '2027-01-01 02:59:59+00:00']],
]);

it('answers no HEAD request, which would write a download that never was', function (): void {
    $user = dxsMember();
    $export = dxsExport('ready');
    $this->actingAs($user)->call('HEAD', 'http://a.test/admin/settings/backup/download/'.$export->ulid)->assertStatus(405);
    expect(dxsAudits())->toBe([]);
});

it('shows a support session how it stands, and lets it neither create nor download', function (): void {
    $user = dxsMember();
    $export = dxsExport('ready');
    $staff = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('support'));
    app(PlatformAccess::class)->forgetMemo();
    $support = ['locale' => 'vi', 'support_session' => [
        'staff_id' => $staff->getKey(), 'staff_label' => 'Hỗ trợ', 'member_id' => $user->getKey(), 'reason' => 'Kiểm tra',
        'site_id' => 1, 'expires_at' => now()->addHour()->getTimestamp(), 'session_ulid' => null,
    ]];

    $html = (string) $this->actingAs($user)->withSession($support)->get('http://a.test/admin/settings/backup')->assertOk()
        ->assertSeeHtml('data-export-state="ready"')->assertSeeHtml('data-act="none"')
        ->assertSee(__('admin.support.locked'))->assertDontSee($export->ulid)->getContent();
    $this->withSession($support)->get('http://a.test/admin/settings/backup/download/'.$export->ulid)->assertForbidden();

    // the press sent by hand, with nothing kept any more: only the session stands in its way
    DB::connection('pgsql_admin')->table('site_exports')->delete();
    expect(preg_match('/wire:snapshot="([^"]*data-export[^"]*)"/', $html, $found))->toBe(1);
    $refused = $this->withSession($support)->withHeader('X-Livewire', '1')->postJson('http://a.test/livewire/update', ['components' => [[
        'snapshot' => html_entity_decode($found[1]), 'updates' => [], 'calls' => [['method' => 'createExport', 'params' => [], 'metadata' => []]],
    ]]])->assertForbidden();
    expect($refused->exception?->getMessage())->toBe(__('admin.support.locked'))
        ->and(dxsAudits())->toBe([])
        ->and(DB::connection('pgsql_admin')->table('site_exports')->count())->toBe(0);
});

it('names its browser tab', function (): void {
    $this->actingAs(dxsMember())->withSession(['locale' => 'vi'])->get('http://a.test/admin/settings/backup')->assertOk()
        ->assertSee('<title>Dữ liệu &amp; Phục hồi — ', false);
});

it('promises a mail only to a member it reaches', function (): void {
    $user = dxsMember();
    DB::connection('pgsql_admin')->table('users')->where('id', $user->id)->update(['email' => User::unreachableEmail()]);

    expect(dxsRow($user->fresh() ?? $user)['says'])->toBe(__('site_export.screen.none_no_mail'));
});

it('is named as its mail names it, in every language', function (string $locale): void {
    $name = (string) Lang::get('site_export.screen.title', [], $locale);
    expect((string) Lang::get('site_export.mail.where', [], $locale))->toContain($name)
        ->and((string) Lang::get('site_export.mail.open', [], $locale))->toContain($name);
})->with(['vi', 'en', 'zh', 'ja']);

/** @return array<string, mixed> what the group shows beside the action row */
function dxsScreen(User $user): array
{
    app(TeamContext::class)->forget();
    $html = (string) test()->actingAs($user)->withSession(['locale' => 'vi'])->get('http://a.test/admin/settings/backup')->assertOk()->getContent();
    $dom = HTMLDocument::createFromString($html, LIBXML_NOERROR);
    $words = fn (?Element $at): string => trim((string) preg_replace('/\s+/', ' ', (string) $at?->textContent));
    $all = fn (string $css): array => array_map($words, iterator_to_array($dom->querySelectorAll($css)));
    $attr = fn (string $css, string $name): array => array_map(fn (Element $at): ?string => $at->getAttribute($name), iterator_to_array($dom->querySelectorAll($css)));

    return [
        'html' => $html,
        'scopes' => $attr('#dx-scope option', 'value'),
        'scope' => $attr('#dx-scope option[selected]', 'value')[0] ?? null,
        'formats' => $all('#dx-format option'),
        'locked' => $dom->querySelector('#dx-format')?->hasAttribute('disabled') === true,
        'hint' => $words($dom->querySelector('#dx-format-hint')),
        'sub' => $words($dom->querySelector('#dx-sub')),
        'bar' => $attr('[role="progressbar"]', 'aria-valuenow')[0] ?? null,
        'barLabel' => $attr('[role="progressbar"]', 'aria-label')[0] ?? null,
        'names' => $all('[data-file-name]'),
        'what' => $all('[data-file-what]'),
        'links' => $attr('[data-files] a[href]', 'href'),
        'labels' => $attr('[data-files] a[href]', 'aria-label'),
        'marks' => count($dom->querySelectorAll('[data-file-got][x-cloak][x-show]')),
        'leftOut' => $words($dom->querySelector('[data-left-out]')),
        'note' => $words($dom->querySelector('[data-export-note]')),
        'goKept' => array_map(fn (string $name): ?string => $dom->querySelector('#dx-go')?->getAttribute($name), ['x-data', 'x-on:focus', 'x-bind:data-kept']),
        'goClass' => (string) $dom->querySelector('#dx-go')?->getAttribute('class'),
    ];
}

const DXS_ALL = [...DXS_RIGHTS, 'media.view'];

it('offers the scopes the member may take out, the first of them chosen', function (array $rights, array $scopes): void {
    $screen = dxsScreen(dxsMember(1, $rights));

    expect($screen['scopes'])->toBe($scopes)->and($screen['scope'])->toBe($scopes[0]);
})->with([
    'everything' => [DXS_ALL, ['site', 'content', 'media']],
    'no library' => [DXS_RIGHTS, ['content']],
    'the library only' => [['settings.manage', 'media.view'], ['media']],
]);

it('offers a member limited to some categories the library only', function (): void {
    $user = dxsMember(1, DXS_ALL);
    app(Tenancy::class)->enter(1, function () use ($user): void {
        $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
        MemberCategoryScope::query()->create(['user_id' => $user->id, 'taxonomy_id' => $category->id]);
    });

    expect(dxsScreen($user)['scopes'])->toBe(['media']);
    $this->actingAs($user);
    expect(app(Tenancy::class)->enter(1, fn (): array => array_column(SettingsMenu::sections(), 'key')))->toContain('backup');
});

it('offers exactly what each scope allows when asked by itself', function (array $rights): void {
    $user = dxsMember(1, $rights);
    $access = app(SiteExportAccess::class);

    app(Tenancy::class)->enter(1, fn () => expect($access->scopes($user))
        ->toBe(array_values(array_filter(['site', 'content', 'media'], fn (string $scope): bool => $access->allows($user, $scope)))));
})->with(['all' => [DXS_ALL], 'the content' => [DXS_RIGHTS], 'the library' => [['settings.manage', 'media.view']], 'none' => [['settings.manage']]]);

it('starts nothing for a member who lost a right after the page opened', function (string $scope, string $right): void {
    $user = dxsMember(1, DXS_ALL);
    app(Tenancy::class)->enter(1, function () use ($user, $scope, $right): void {
        $page = Livewire::actingAs($user)->test(DataExport::class)->set('scope', $scope);
        $user->roles()->firstOrFail()->revokePermissionTo($right);
        $page->call('createExport')->assertStatus(422);
    });

    expect(DB::connection('pgsql_admin')->table('site_exports')->count())->toBe(0);
})->with([['site', 'media.view'], ['media', 'media.view'], ['content', 'entries.view']]);

it('locks the format where only an archive is made, says why, and words the note by what goes out', function (): void {
    $user = dxsMember(1, DXS_ALL);

    $screen = dxsScreen($user);
    expect($screen)->toMatchArray([
        'formats' => [__('site_export.screen.format_site')], 'locked' => true,
        'hint' => __('site_export.screen.format_site_hint'), 'note' => __('site_export.screen.note_pictures'),
    ]);

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($user)->test(DataExport::class)
        ->assertSet('scope', 'site')
        ->set('scope', 'content')->assertSet('format', 'archive')
        ->assertSee(__('site_export.screen.format_csv'))->assertSee(__('site_export.screen.note'))->assertDontSee(__('site_export.screen.format_site_hint'))
        ->set('format', 'csv')->set('scope', 'media')->assertSet('format', 'archive')
        ->assertSee(__('site_export.screen.format_media'))->assertSee(__('site_export.screen.format_media_hint'))->assertDontSee(__('site_export.screen.format_csv'))
        ->set('scope', 'content')->assertSet('format', 'archive'));
});

it('advises another scope only to who has one', function (): void {
    expect(dxsScreen(dxsMember(1, ['settings.manage', 'media.view']))['html'])
        ->toContain(__('site_export.screen.format_media_only'))->not->toContain('Chọn phạm vi khác');
});

it('says of a first file without pictures that it holds the content', function (): void {
    dxsExport('ready', ['scope' => 'site', 'files' => [['bytes' => 2048, 'pictures' => 0], ['bytes' => 2048, 'pictures' => 4]]]);

    expect(dxsScreen(dxsMember(1, DXS_ALL))['what'])->toBe(['Nội dung · '.Bytes::size(2048, 'vi'), 'Ảnh và tài liệu · '.Bytes::size(2048, 'vi')]);
});

it('says of a file without one picture or document that it holds the table only', function (): void {
    dxsExport('ready', ['scope' => 'media', 'files' => [['bytes' => 2048, 'pictures' => 0], ['bytes' => 2048, 'pictures' => 4], ['bytes' => 2048, 'pictures' => 0]]]);

    $none = __('site_export.screen.holds_none').' · '.Bytes::size(2048, 'vi');
    expect(dxsScreen(dxsMember(1, DXS_ALL))['what'])->toBe([$none, 'Ảnh và tài liệu · '.Bytes::size(2048, 'vi'), $none]);
});

it('starts the export with the chosen scope', function (string $scope): void {
    $user = dxsMember(1, DXS_ALL);
    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($user)->test(DataExport::class)->set('scope', $scope)->call('createExport')
        ->assertSet('toast', __('site_export.screen.started'))->assertSet('scope', $scope));

    expect(DB::connection('pgsql_admin')->table('site_exports')->value('scope'))->toBe($scope);
})->with(['site', 'media', 'content']);

/** @param  array<string, int>  $pictures  pictures done and in all */
function dxsUnderWay(string $status, int $files, ?array $pictures): SiteExport
{
    return dxsExport($status, [
        'scope' => 'media',
        'files' => $files === 0 ? null : array_fill(0, $files, ['bytes' => 10, 'pictures' => 1]),
        'counts' => $pictures === null ? null : ['pictures' => $pictures[0], 'pictures_total' => $pictures[1], 'pictures_unread' => 0],
    ]);
}

it('says how far a library export has come, also while it waits between two files', function (string $status): void {
    $user = dxsMember(1, DXS_ALL);
    dxsUnderWay($status, 2, [1240, 3860]);

    expect(dxsRow($user))->toMatchArray(['state' => 'running', 'says' => __('site_export.screen.running'), 'button' => 'Đang tạo…', 'polls' => true, 'off' => true]);
    $screen = dxsScreen($user);
    expect($screen['sub'])->toBe('Đã xong 2 tệp, đã cho vào 1.240 trên 3.860 ảnh. Mỗi tệp tối đa khoảng 500 MB, nên tổng số tệp chỉ biết khi xong.')
        ->and($screen['bar'])->toBe('32')
        ->and($screen['barLabel'])->toBe('Đã cho vào 1.240 trên 3.860 ảnh')
        ->and($screen['scope'])->toBe('media')
        ->and($screen['names'])->toBe([]);
    // the live region says the state only, not every count
    expect($screen['html'])->not->toMatch('/aria-live="polite">[^<]*1\.240/');
})->with(['running', 'queued']);

it('draws no progress before a file is finished, without pictures, or for the content', function (): void {
    $user = dxsMember(1, DXS_ALL);
    $export = dxsUnderWay('queued', 0, null);
    expect(dxsRow($user)['state'])->toBe('queued')->and(dxsScreen($user))->toMatchArray(['sub' => '', 'bar' => null]);

    app(Tenancy::class)->enter(1, fn () => $export->update(['status' => 'running', 'files' => [['bytes' => 10, 'pictures' => 0]], 'counts' => ['pictures' => 0, 'pictures_total' => 0]]));
    expect(dxsScreen($user))->toMatchArray(['sub' => '', 'bar' => null]);

    app(Tenancy::class)->enter(1, fn () => $export->update(['scope' => 'content', 'files' => null, 'counts' => ['pages' => 3]]));
    expect(dxsScreen($user))->toMatchArray(['sub' => '', 'bar' => null]);
});

it('lists the files of an export of several, each with its size, what it holds and its own address', function (string $scope, string $first): void {
    $user = dxsMember(1, DXS_ALL);
    $export = dxsExport('ready', ['scope' => $scope, 'files' => [['bytes' => 521142272, 'pictures' => 9], ['bytes' => 2097152, 'pictures' => 4], ['bytes' => 1024, 'pictures' => 1]]]);
    $address = 'http://a.test/admin/settings/backup/download/'.$export->ulid.'?tep=';

    $row = dxsRow($user);
    expect($row)->toMatchArray(['state' => 'ready', 'act' => 'none', 'polls' => false])
        ->and($row['says'])->toStartWith('Bản xuất gồm 3 tệp, tạo lúc 10:00, 01/01/2027.');
    $screen = dxsScreen($user);
    expect($screen['sub'])->toBe(__('site_export.screen.many_sub'))
        ->and($screen['names'])->toBe(['Tệp 1/3', 'Tệp 2/3', 'Tệp 3/3'])
        ->and($screen['what'])->toBe([$first.' · '.Bytes::size(521142272, 'vi'), 'Ảnh và tài liệu · '.Bytes::size(2097152, 'vi'), 'Ảnh và tài liệu · '.Bytes::size(1024, 'vi')])
        ->and($screen['links'])->toBe([$address.'1', $address.'2', $address.'3'])
        ->and($screen['labels'][1])->toBe('Tải về tệp 2 trên 3, '.Bytes::size(2097152, 'vi'))
        ->and($screen['marks'])->toBe(3)
        // the row's button is not drawn here: it stays only while the keyboard's focus is on it, and then keeps its
        // place, so the press that takes the focus away never moves the list under the finger
        ->and($screen['goClass'])->toContain('not-data-kept:hidden', 'not-focus:invisible')->not->toContain('not-focus:hidden')
        ->and($screen['goKept'])->toBe(['{ busy: false, kept: false }', "kept = \$el.matches(':focus-visible')", "kept ? 'true' : null"]);

    // nothing of a press is kept: the page after a download is the page before it
    Storage::disk('exports')->buildTemporaryUrlsUsing(fn (): string => 'https://store.example.test/signed');
    dxsDownload($user, $export, '?tep=2')->assertRedirect('https://store.example.test/signed');
    $list = fn (string $html): string => Str::between($html, 'data-files', '</ul>');
    expect($list(dxsScreen($user)['html']))->toBe($list($screen['html']));
})->with([['media', 'Ảnh và tài liệu'], ['site', 'Nội dung và ảnh']]);

it('asks the database no more for many files than for two', function (): void {
    $user = dxsMember(1, DXS_ALL);
    $export = dxsLibrary(2);
    $count = function () use ($user): int {
        app(TeamContext::class)->forget();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($user)->get('http://a.test/admin/settings/backup')->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $count();
    $two = $count();
    app(Tenancy::class)->enter(1, fn () => $export->update(['files' => array_fill(0, 40, ['bytes' => 10, 'pictures' => 1])]));

    expect($count())->toBe($two);
});

it('warns as the mail does of the items the export could not take, with one file and with several', function (int $files): void {
    $user = dxsMember(1, DXS_ALL);
    dxsExport('ready', ['scope' => 'media', 'files' => array_fill(0, $files, ['bytes' => 10, 'pictures' => 1]), 'counts' => ['pictures' => 5, 'pictures_total' => 8, 'pictures_unread' => 3]]);

    expect(dxsScreen($user)['leftOut'])->toBe(__('site_export.screen.left_out', ['count' => 3]))->toBe(__('site_export.mail.left_out', ['count' => 3]));
})->with([1, 2]);

it('shows no warning when every picture is in, and keeps the one button for one file', function (): void {
    $user = dxsMember(1, DXS_ALL);
    dxsLibrary(1);

    expect(dxsRow($user))->toMatchArray(['state' => 'ready', 'act' => 'download', 'button' => 'Tải về'])
        ->and(dxsScreen($user))->toMatchArray(['leftOut' => '', 'names' => [], 'sub' => ''])
        ->and(dxsScreen($user)['goClass'])->not->toContain('not-data-kept:hidden')->not->toContain('invisible');
});

it('gives neither an address nor a file of an export the member may not take out', function (int $files): void {
    $export = dxsLibrary($files);
    $user = dxsMember();

    expect(dxsRow($user))->toMatchArray(['state' => 'ready', 'act' => 'none', 'button' => 'Tải về', 'off' => true])
        ->and(dxsScreen($user))->toMatchArray(['links' => [], 'scope' => 'media', 'names' => [], 'sub' => ''])
        ->and(dxsScreen($user)['html'])->not->toContain($export->ulid)->toContain('data-not-yours')
        // whoever may take it out is given it
        ->and(dxsScreen(dxsMember(1, DXS_ALL))['html'])->toContain($export->ulid);
})->with([1, 3]);

it('tells a member who may not take out the export nothing of how much it holds', function (string $status, string $tells): void {
    dxsExport($status, [
        'scope' => 'media', 'files' => array_fill(0, 2, ['bytes' => 10, 'pictures' => 1]),
        'counts' => ['pictures' => 1240, 'pictures_total' => 3860, 'pictures_unread' => 7],
    ]);
    $nothing = ['sub' => '', 'bar' => null, 'what' => [], 'leftOut' => ''];

    expect(dxsScreen(dxsMember()))->toMatchArray($nothing)
        ->and(dxsScreen(dxsMember(1, DXS_ALL))[$tells])->not->toBe($nothing[$tells]);
})->with([['running', 'bar'], ['queued', 'sub'], ['ready', 'what'], ['ready', 'leftOut']]);

it('lets a member make their own export once one they may not take out has failed or is gone', function (string $status, string $day): void {
    dxsExport($status, ['scope' => 'media', 'day' => $day]);
    $user = dxsMember();

    expect(dxsRow($user))->toMatchArray(['state' => $status, 'act' => 'create', 'button' => 'Tạo bản xuất', 'off' => false])
        ->and(dxsScreen($user)['html'])->not->toContain('data-not-yours');
})->with([['failed', '2027-01-01'], ['expired', '2026-12-31']]);

it('advises another scope only to a member who is offered it', function (): void {
    dxsExport('running', ['scope' => 'site']);

    expect(dxsScreen(dxsMember(1, ['settings.manage', 'media.view']))['hint'])->toBe(__('site_export.screen.format_site_only'))
        ->and(dxsScreen(dxsMember(1, DXS_ALL))['hint'])->toBe(__('site_export.screen.format_site_hint'));
});

it('says why «Tải về» of an export of one file does nothing for a member who may not take it out, and only to them', function (): void {
    dxsLibrary(1);

    expect(dxsScreen(dxsMember())['html'])->toContain('data-not-yours')
        ->and(dxsScreen(dxsMember(1, DXS_ALL))['html'])->not->toContain('data-not-yours');
});

it('promises no «Tải về» to a member who may not take out the export, from the wait to the files', function (string $status, int $files, string $says, string $told): void {
    dxsExport($status, ['scope' => 'site', 'files' => $files === 0 ? null : array_fill(0, $files, ['bytes' => 10, 'pictures' => 1]), 'counts' => ['pictures' => 1, 'pictures_total' => 4]]);

    $when = ['count' => $files, 'made' => '10:00, 01/01/2027', 'until' => '10:00, 02/01/2027'];
    $other = dxsMember();
    expect(dxsRow($other)['says'])->toBe(__('site_export.screen.'.$told, $when).' '.__('site_export.screen.not_yours'))
        ->and(dxsScreen($other)['sub'])->not->toContain(__('site_export.screen.many_sub'))
        // whoever may take it out reads how
        ->and(dxsRow(dxsMember(1, DXS_ALL))['says'])->toBe(__('site_export.screen.'.$says, $when));
})->with([
    ['queued', 0, 'queued', 'queued_other'], ['running', 0, 'running', 'running_other'], ['queued', 2, 'running', 'running_other'],
    ['ready', 1, 'ready', 'ready_other'],
    // not even how many files there are
    ['ready', 3, 'ready_many', 'ready_other'],
]);

it('lists the files to a support session as the member has them, without one address', function (array $rights, bool $listed): void {
    $user = dxsMember(1, $rights);
    $export = dxsLibrary(3);
    $staff = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('support'));
    app(PlatformAccess::class)->forgetMemo();
    app(TeamContext::class)->forget();

    $this->actingAs($user)->withSession(['locale' => 'vi', 'support_session' => [
        'staff_id' => $staff->getKey(), 'staff_label' => 'Hỗ trợ', 'member_id' => $user->getKey(), 'reason' => 'Kiểm tra',
        'site_id' => 1, 'expires_at' => now()->addHour()->getTimestamp(), 'session_ulid' => null,
    ]])->get('http://a.test/admin/settings/backup')->assertOk()
        ->{$listed ? 'assertSee' : 'assertDontSee'}('Tệp 3/3')->assertDontSee($export->ulid)->assertDontSee('?tep=', false);
})->with(['whoever may take it out' => [DXS_ALL, true], 'whoever may not' => [DXS_RIGHTS, false]]);

it('says why a library export failed without naming a format it does not have', function (string $scope): void {
    dxsExport('failed', ['scope' => $scope, 'error_code' => 'time']);

    expect(dxsRow(dxsMember(1, DXS_ALL))['says'])->toContain(__('site_export.error.time_library'))->not->toContain(__('site_export.error.time'));
    DB::connection('pgsql_admin')->table('site_exports')->update(['error_code' => 'size']);
    expect(dxsRow(dxsMember(1, DXS_ALL))['says'])->toContain(SiteExportOutcome::sentence('size', $scope))->not->toContain('CSV');
})->with(['media', 'site']);

it('counts the presses on «Tải về» by themselves, thirty a minute', function (): void {
    $user = dxsMember(1, DXS_ALL);
    $export = dxsLibrary(2);
    Storage::disk('exports')->buildTemporaryUrlsUsing(fn (): string => 'https://store.example.test/signed');
    // the count every limit without a name of its own shares: used up, it takes nothing from the downloads
    Route::middleware(['web', 'auth', 'throttle:30,1'])->get('/admin/_shared', fn (): string => 'ok');
    foreach (range(1, 30) as $ignored) {
        $this->actingAs($user)->get('http://a.test/admin/_shared')->assertOk();
    }
    $this->actingAs($user)->get('http://a.test/admin/_shared')->assertStatus(429);

    foreach (range(1, 30) as $ignored) {
        dxsDownload($user, $export, '?tep=1')->assertRedirect('https://store.example.test/signed');
    }
    dxsDownload($user, $export, '?tep=1')->assertStatus(429);

    $this->travel(61)->seconds();
    dxsDownload($user, $export, '?tep=1')->assertRedirect('https://store.example.test/signed');
});

it('lets a member press «Tải về» for each file of a long list', function (): void {
    $user = dxsMember(1, DXS_ALL);
    $export = dxsLibrary(12);
    Storage::disk('exports')->buildTemporaryUrlsUsing(fn (): string => 'https://store.example.test/signed');

    foreach (range(1, 12) as $file) {
        dxsDownload($user, $export, '?tep='.$file)->assertRedirect('https://store.example.test/signed');
    }
});
