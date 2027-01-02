<?php

use App\Modules\Admin\Jobs\MakeSiteExport;
use App\Modules\Admin\Jobs\WritePostStep;
use App\Modules\Admin\Models\SiteExport;
use App\Modules\Admin\Notifications\SiteExportNotification;
use App\Modules\Admin\Support\SiteExport\SiteExportAccess;
use App\Modules\Admin\Support\SiteExport\SiteExportLimits;
use App\Modules\Admin\Support\SiteExport\SiteExportOutcome;
use App\Modules\Admin\Support\SiteExport\SiteExportStorage;
use App\Modules\Admin\Support\SiteExport\StartSiteExport;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\MemberCategoryScope;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/*
 * A website's export from the press to the end of its file: who may ask and how often, one at a time on the
 * whole platform, every way it can fail leaving a usable screen and nothing on the server's disk, the
 * private store, the mail and the hourly sweep.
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
    $this->folder = storage_path('framework/testing/site-export-run-'.Str::random(8));
    File::ensureDirectoryExists($this->folder);
    serLimits($this->folder);
    $this->travelTo('2027-01-01 03:00:00+00:00');
});

afterEach(function (): void {
    File::deleteDirectory($this->folder);
});

function serLimits(string $folder, int $seconds = 200, int $maxBytes = 536_870_912, int $free = 0): void
{
    app()->instance(SiteExportLimits::class, new SiteExportLimits($seconds, $maxBytes, $free, $folder));
}

/** @param  list<string>  $rights */
function serMember(int $site = 1, array $rights = SiteExportAccess::PERMISSIONS): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter($site, fn () => grantRole($user, 'ser-'.md5(implode(',', $rights)), $rights));
    app(TeamContext::class)->forget();

    return $user->fresh();
}

function serPress(User $user, int $site = 1, string $format = SiteExport::ARCHIVE): bool
{
    return app(Tenancy::class)->enter($site, fn (): bool => app(StartSiteExport::class)->start($user, $format, 'https://a.test/admin/settings'));
}

function serLast(int $site = 1): SiteExport
{
    return app(Tenancy::class)->enter($site, fn (): SiteExport => SiteExport::query()->orderByDesc('id')->firstOrFail());
}

function serRun(SiteExport $export, ?int $since = null): void
{
    app()->call([new MakeSiteExport($export->site_id, $export->id, $since ?? now()->getTimestamp(), 'https://a.test/admin/settings'), 'handle']);
}

function serLimit(User $user, string $vocabulary): void
{
    $category = Taxonomy::query()->create(['vocabulary' => $vocabulary, 'position' => 0]);
    MemberCategoryScope::query()->create(['user_id' => $user->id, 'taxonomy_id' => $category->id]);
}

/** Its key must be named by the row before the store is asked, whatever the store then does. */
function serStore(bool|Throwable $answer): void
{
    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldReceive('put')->andReturnUsing(function (string $key) use ($answer): bool {
        expect(serLast()->storage_key)->toBe($key)->and(DB::transactionLevel())->toBe(0);

        return $answer instanceof Throwable ? throw $answer : $answer;
    });
    $disk->shouldReceive('delete')->andReturn(false);
    Storage::set('exports', $disk);
}

/** @return list<string> */
function serAudits(): array
{
    return DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'like', 'settings.content_export.%')->orderBy('id')->pluck('action')->all();
}

function serSite(int $site): string
{
    return (string) DB::connection('pgsql_admin')->table('sites')->where('id', $site)->value('ulid');
}

/** @return list<SiteExportNotification> the mails queued to $user */
function serMails(User $user): array
{
    return Queue::pushed(SendQueuedNotifications::class, fn (SendQueuedNotifications $job): bool => $job->notification instanceof SiteExportNotification && $job->notifiables->contains($user))
        ->map(fn (SendQueuedNotifications $job): SiteExportNotification => $job->notification)->values()->all();
}

it('makes the file, offers it for a day and tells whoever asked, never where the file is', function (): void {
    $user = serMember();
    app(Tenancy::class)->enter(1, fn () => Entry::query()->create(['type' => 'post', 'status' => 'draft'])
        ->translations()->create(['locale' => 'vi', 'title' => 'Bài', 'slug' => 'bai', 'status' => 'draft', 'body' => ['blocks' => []]]));

    expect(serPress($user))->toBeTrue();
    $export = serLast();
    expect($export->status)->toBe(SiteExport::QUEUED)->and($export->day)->toBe('2027-01-01')->and($export->requested_by)->toBe($user->id);
    Queue::assertPushedOn('ai', MakeSiteExport::class, fn (MakeSiteExport $job): bool => $job->exportId === $export->id && $job->siteId === 1 && $job->connection === 'redis-ai');

    serRun($export);
    $made = serLast();
    $key = 'exports/'.serSite(1).'/'.$export->ulid;
    expect($made->status)->toBe(SiteExport::READY)
        ->and($made->storage_key)->toBe($key)
        ->and($made->bytes)->toBe(Storage::disk('exports')->size($key))
        ->and($made->counts)->toMatchArray(['pages' => 0, 'posts' => 1, 'products' => 0])
        ->and($made->expires_at?->toIso8601String())->toBe('2027-01-02T03:00:00+00:00')
        ->and(substr((string) Storage::disk('exports')->get($key), 0, 2))->toBe('PK')
        ->and(File::allFiles($this->folder))->toBe([])
        ->and(Cache::lock(MakeSiteExport::LOCK, 5)->get())->toBeTrue()
        ->and(serAudits())->toBe(['settings.content_export.created', 'settings.content_export.finished']);

    expect(serMails($user))->toHaveCount(1);
    $mail = serMails($user)[0];
    [$message, $sent] = app(Tenancy::class)->enter(1, fn (): array => [$mail->toMail($user), $mail->shouldSend($user, 'mail')]);
    expect($mail->error)->toBeNull()
        ->and($mail->tenantSiteId)->toBe(1)
        ->and($sent)->toBeTrue()
        ->and($message->actionUrl)->toBe('https://a.test/admin/settings')
        ->and(implode(' ', $message->introLines))->toContain('10:00')
        ->and(json_encode($message->data()))->not->toContain($export->ulid);
});

it('asks for every right the file needs, and refuses staff signed in for a member', function (): void {
    foreach (SiteExportOutcome::CODES as $code) {
        expect(__('site_export.error.'.$code, [], 'vi'))->not->toStartWith('site_export.');
    }
    // seeing the list of entries is not reading a colleague's draft: that takes the right to edit any of them
    expect(SiteExportAccess::PERMISSIONS)->toBe(['settings.manage', 'entries.view', 'entries.edit.any', 'catalog.view']);
    foreach (SiteExportAccess::PERMISSIONS as $missing) {
        expect(fn () => serPress(serMember(1, array_values(array_diff(SiteExportAccess::PERMISSIONS, [$missing])))))->toThrow(AuthorizationException::class);
    }
    expect(fn () => serPress(serMember(2)))->toThrow(AuthorizationException::class);

    $user = serMember();
    $this->startSession();
    request()->setLaravelSession(session()->driver());
    $this->actingAs($user);
    app(SupportSession::class)->start(User::factory()->create(), $user, 1, 'hỗ trợ', now()->addHour());
    expect(fn () => serPress($user))->toThrow(AuthorizationException::class, __('admin.support.locked'))
        ->and(DB::connection('pgsql_admin')->table('site_exports')->count())->toBe(0)
        ->and(serAudits())->toBe([]);
    Queue::assertNothingPushed();
});

it('takes one a day in the website\'s own time zone, a failed one not counted', function (): void {
    $user = serMember();
    $this->travelTo('2027-01-01 16:59:00+00:00');   // 23:59 there
    expect(serPress($user))->toBeTrue()->and(serPress($user))->toBeFalse()
        ->and(serAudits())->toBe(['settings.content_export.created']);
    Queue::assertPushed(MakeSiteExport::class, 1);

    app(SiteExportOutcome::class)->failed(1, serLast()->id, SiteExportOutcome::FAULT, null);
    expect(serPress($user))->toBeTrue()->and(serPress($user))->toBeFalse();

    $this->travelTo('2027-01-01 17:00:00+00:00');   // midnight there
    expect(serPress($user))->toBeTrue()->and(serLast()->day)->toBe('2027-01-02')
        ->and(serPress(serMember(2), 2))->toBeTrue();
});

it('waits for tomorrow after three failed ones in the website\'s own day', function (): void {
    $user = serMember();
    $fail = fn (int $site = 1) => app(SiteExportOutcome::class)->failed($site, serLast($site)->id, SiteExportOutcome::FAULT, null);
    $this->travelTo('2027-01-01 16:00:00+00:00');   // 23:00 there
    foreach (range(1, 3) as $try) {
        expect(serPress($user))->toBeTrue()->and(serPress($user))->toBeFalse();
        $fail();
    }
    expect(serPress($user))->toBeFalse()->and(serPress(serMember()))->toBeFalse()
        ->and(DB::connection('pgsql_admin')->table('site_exports')->where('site_id', 1)->count())->toBe(3)
        ->and(serPress(serMember(2), 2))->toBeTrue();
    Queue::assertPushed(MakeSiteExport::class, 4);

    $this->travelTo('2027-01-01 17:00:00+00:00');   // midnight there
    expect(serPress($user))->toBeTrue();
});

it('leaves no export waiting when the queue refuses its job', function (): void {
    $user = serMember();
    Queue::shouldReceive('connection')->andThrow(new RuntimeException('no queue'));

    expect(serPress($user))->toBeTrue()->and(serLast()->status)->toBe(SiteExport::FAILED)->and(serLast()->error_code)->toBe('fault');
});

it('stops when the asker lost a right, or the account, between the press and the job', function (Closure $lose): void {
    $user = serMember();
    serPress($user);
    app(Tenancy::class)->enter(1, fn () => $lose($user));
    app()->forgetScopedInstances();   // as the worker does before each job
    serRun(serLast());

    expect(serLast()->status)->toBe(SiteExport::FAILED)->and(serLast()->error_code)->toBe('right')
        ->and(Storage::disk('exports')->allFiles())->toBe([])
        ->and(app(Tenancy::class)->enter(1, fn (): bool => (new SiteExportNotification(1, 'right'))->shouldSend($user, 'mail')))->toBeFalse();
})->with([
    'the right' => [fn (User $user) => $user->syncRoles([])],
    'the right to read a colleague\'s draft' => [function (User $user): void {
        $user->syncRoles([]);
        grantRole($user, 'ser-old', ['settings.manage', 'entries.view', 'catalog.view']);
    }],
    'every category but one of posts' => [fn (User $user) => serLimit($user, 'post_cat')],
    'every category but one of products' => [fn (User $user) => serLimit($user, 'product_cat')],
    'the account' => [fn (User $user) => $user->delete()],
]);

it('waits its turn while another export of the platform runs, and says so after two hours', function (): void {
    serPress(serMember());
    $export = serLast();
    $other = Cache::lock(MakeSiteExport::LOCK, 360);
    $other->get();
    File::ensureDirectoryExists($this->folder.'/site-exports/OTHER');
    Queue::fake();

    $since = now()->getTimestamp();
    serRun($export, $since);
    expect(serLast()->status)->toBe(SiteExport::QUEUED)->and(is_dir($this->folder.'/site-exports/OTHER'))->toBeTrue();
    Queue::assertPushed(MakeSiteExport::class, fn (MakeSiteExport $job): bool => $job->since === $since && $job->delay >= 30 && $job->screenUrl !== null);

    Queue::fake();
    serRun($export, $since - MakeSiteExport::WAIT_SECONDS);
    expect(serLast()->status)->toBe(SiteExport::FAILED)->and(serLast()->error_code)->toBe('busy');
    Queue::assertNotPushed(MakeSiteExport::class);

    // a job that comes later does nothing, and takes no place
    $other->release();
    serRun($export);
    expect(serLast()->status)->toBe(SiteExport::FAILED);
});

it('asks for its turn more often the longer it waits', function (int $minutes, int $least, int $most): void {
    serPress(serMember());
    $export = serLast();
    Cache::lock(MakeSiteExport::LOCK, 360)->get();
    Queue::fake();

    foreach (range(1, 20) as $ignored) {
        serRun($export, now()->getTimestamp() - $minutes * 60);
    }
    $delays = Queue::pushed(MakeSiteExport::class)->map(fn (MakeSiteExport $job): mixed => $job->delay);
    expect($delays)->toHaveCount(20)->and($delays->min())->toBeGreaterThanOrEqual($least)->and($delays->max())->toBeLessThanOrEqual($most)
        ->and($delays->unique()->count())->toBeGreaterThan(1);   // those that wait together do not ask together
})->with([
    'just come' => [0, 30, 60],
    'from a server whose clock is ahead' => [-60, 30, 60],
    'for three quarters of an hour' => [45, 15, 30],
    'for nearly the two hours' => [119, 2, 4],
]);

it('fails with a reason, and leaves nothing on the server\'s disk', function (string $code, Closure $break): void {
    serPress(serMember());
    $break($this->folder);
    serRun(serLast());

    expect(serLast()->status)->toBe(SiteExport::FAILED)->and(serLast()->error_code)->toBe($code)
        ->and(File::allFiles($this->folder))->toBe([])
        ->and(Cache::lock(MakeSiteExport::LOCK, 5)->get())->toBeTrue()
        ->and(serAudits())->toBe(['settings.content_export.created', 'settings.content_export.failed']);
    expect(array_map(fn (SiteExportNotification $mail): ?string => $mail->error, serMails(User::query()->firstOrFail())))->toBe([$code]);
})->with([
    'time' => ['time', fn (string $folder) => serLimits($folder, seconds: -1)],
    'size' => ['size', fn (string $folder) => serLimits($folder, maxBytes: 10)],
    'disk' => ['disk', fn (string $folder) => serLimits($folder, free: PHP_INT_MAX)],
    'the store says no' => ['storage', fn () => serStore(false)],
    'the store breaks' => ['storage', fn () => serStore(new RuntimeException('no network'))],
]);

it('keeps the key of an object that may be left, for the sweep to delete', function (): void {
    serPress(serMember());
    serStore(false);
    serRun(serLast());
    $key = serLast()->storage_key;
    expect($key)->not->toBeNull();

    $this->artisan('exports:sweep')->assertFailed();   // the store still refuses
    expect(serLast()->storage_key)->toBe($key);

    Storage::fake('exports')->put($key, 'rest');
    $this->artisan('exports:sweep')->assertSuccessful();
    Storage::disk('exports')->assertMissing($key);
    expect(serLast()->storage_key)->toBeNull()->and(serLast()->status)->toBe(SiteExport::FAILED);
});

it('marks a killed one failed once, and removes what it left on the server\'s disk', function (): void {
    serPress(serMember());
    $export = serLast();
    app(Tenancy::class)->enter(1, fn () => $export->update(['status' => SiteExport::RUNNING, 'started_at' => now()]));
    File::ensureDirectoryExists($this->folder.'/site-exports/'.$export->ulid);

    $job = new MakeSiteExport(1, $export->id, now()->getTimestamp());
    $job->failed(new MaxAttemptsExceededException);
    $job->failed(new MaxAttemptsExceededException);

    expect(serLast()->status)->toBe(SiteExport::FAILED)->and(serLast()->error_code)->toBe('fault')
        ->and(is_dir($this->folder.'/site-exports/'.$export->ulid))->toBeFalse()
        ->and(serAudits())->toBe(['settings.content_export.created', 'settings.content_export.failed'])
        ->and(serMails(User::query()->firstOrFail()))->toHaveCount(1)
        // one try, and handed out again only after it must have ended
        ->and($job->tries)->toBe(1)
        ->and($job->timeout)->toBeLessThan((int) config('queue.connections.'.WritePostStep::CONNECTION.'.retry_after'));
});

it('clears what a killed worker left before it writes', function (): void {
    serPress(serMember());
    File::ensureDirectoryExists($this->folder.'/site-exports/OLD');
    File::put($this->folder.'/site-exports/OLD/0', 'x');
    serRun(serLast());

    expect(serLast()->status)->toBe(SiteExport::READY)->and(File::allFiles($this->folder))->toBe([]);
});

it('sweeps the files past their time and the exports no job ends any more', function (): void {
    foreach ([1, 2] as $site) {
        serPress(serMember($site), $site);
        serRun(serLast($site));
    }
    $key = (string) serLast()->storage_key;

    $this->travel(23)->hours();
    $this->artisan('exports:sweep')->assertSuccessful();
    expect(serLast()->status)->toBe(SiteExport::READY)->and(serLast()->isDownloadable())->toBeTrue();
    Storage::disk('exports')->assertExists($key);

    $this->travel(1)->hours();
    expect(serLast()->isDownloadable())->toBeFalse();
    $this->artisan('exports:sweep')->expectsOutputToContain('Deleted 2 export file(s).')->assertSuccessful();
    $this->artisan('exports:sweep')->expectsOutputToContain('Deleted 0 export file(s).')->assertSuccessful();
    expect(Storage::disk('exports')->allFiles())->toBe([])
        ->and(serLast()->status)->toBe(SiteExport::EXPIRED)->and(serLast()->storage_key)->toBeNull()
        ->and(serLast(2)->status)->toBe(SiteExport::EXPIRED);
});

it('marks failed only what has waited or run longer than its job may', function (string $status, int $minutes, string $after): void {
    serPress(serMember());
    app(Tenancy::class)->enter(1, fn () => serLast()->update(['status' => $status, 'started_at' => $status === SiteExport::RUNNING ? now() : null]));
    $this->travel($minutes)->minutes();
    $this->artisan('exports:sweep')->assertSuccessful();

    expect(serLast()->status)->toBe($after);
})->with([
    'running, may still end' => [SiteExport::RUNNING, 10, SiteExport::RUNNING],
    'running, lost' => [SiteExport::RUNNING, 16, SiteExport::FAILED],
    'waiting, may still start' => [SiteExport::QUEUED, 121, SiteExport::QUEUED],
    'waiting, lost' => [SiteExport::QUEUED, 151, SiteExport::FAILED],
]);

it('names an object by two ulids only, on a disk of its own kept private', function (): void {
    $disk = config('filesystems.disks.exports');
    expect($disk['root'])->toStartWith('_')->and($disk['visibility'])->toBe('private')
        ->and(fn () => SiteExportStorage::key('../x', (string) Str::ulid()))->toThrow(LogicException::class);
});
