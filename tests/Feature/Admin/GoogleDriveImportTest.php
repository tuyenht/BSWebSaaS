<?php

use App\Modules\Admin\Support\Media\ImportSlots;
use App\Modules\Admin\Support\Media\PickState;
use App\Modules\Admin\Support\Media\PickTicket;
use App\Modules\Admin\Support\Media\PickTickets;
use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Admin\Support\SecretCipher;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Exceptions\DriveFileRefusedException;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Models\MediaFolder;
use App\Modules\Media\Services\GoogleDriveFiles;
use App\Modules\Media\Support\MediaStorage;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Http\SafeHttp;
use App\Modules\Shared\Support\WaitingPlaces;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteFeature;
use Illuminate\Cache\Events\WritingKey;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as Asked;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use League\Flysystem\Config;
use League\Flysystem\Filesystem;
use League\Flysystem\UnableToWriteFile;

/*
 * The files chosen in Google Drive enter the library: how the pick stands, what the files are, one of them
 * at a time brought in as any upload is, and the end. The browser names a pick and a place in its list; the
 * access token stays on the server and goes to Google's one address only.
 */

const GDI_TOKEN = 'ya29.the-access-token-of-the-import';

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate platform_settings, audit_logs restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    app(PlatformSettings::class)->put('picture_sources', 'google', ['client_id' => 'pictures', 'client_secret' => SecretCipher::encrypt('secret'), 'drive' => true]);
    Storage::fake('r2');
    Queue::fake();
    config(['media.storage_enforce' => false]);
    Http::preventStrayRequests();
    // any name has a public address here, so that only the code decides where a request goes
    app()->instance(SafeHttp::class, new SafeHttp(static fn (string $host): array => ['93.184.216.34']));
    // one browser: every request of a test carries the same session
    $this->withCookie(config('session.cookie'), gdiSession())->withCredentials();
});

afterEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate platform_settings restart identity cascade');
});

function gdiSession(): string
{
    return str_repeat('s', 40);
}

/** @param  list<int>  $sites */
function gdiMember(array $permissions = ['media.view', 'media.upload'], array $sites = [1], array $with = []): User
{
    $user = User::factory()->create($with);
    foreach ($sites as $site) {
        app(Tenancy::class)->enter($site, fn () => grantRole($user, 'gdi-'.$user->id, $permissions));
    }
    app(TeamContext::class)->forget();

    return $user->fresh();
}

function gdiId(int $place): string
{
    return sprintf('1Drive-File_of-the-pick-%03d', $place);
}

/** Runs $work with the tickets and a request of this member on website 1. */
function gdiIn(User $member, callable $work): mixed
{
    $request = Request::create('http://a.test/admin/media');
    $request->setUserResolver(fn (): User => $member);
    $request->setLaravelSession(new Store('gdi', new ArraySessionHandler(10), gdiSession()));

    return app(Tenancy::class)->enter(1, fn (): mixed => $work(app(PickTickets::class), $request));
}

/** A pick of $files files that came back from Google; its code. */
function gdiPick(User $member, int $files, ?int $folder = null): string
{
    $code = Str::random(40);
    gdiIn($member, function (PickTickets $tickets, Request $request) use ($code, $files, $folder): void {
        $tickets->open($request, $code, 'drive', $folder);
        $tickets->ready($tickets->ofCode($request, $code), GDI_TOKEN, 3599, array_map(gdiId(...), range(0, $files - 1)));
    });

    return $code;
}

function gdiTicket(User $member, string $code): ?PickTicket
{
    return gdiIn($member, fn (PickTickets $tickets, Request $request): ?PickTicket => $tickets->ofCode($request, $code));
}

function gdiPost(object $test, User $member, string $what, array $body, string $host = 'a.test'): TestResponse
{
    return $test->actingAs($member)->postJson("http://{$host}/admin/media/sources/{$what}", $body);
}

/** A real 1×1 PNG; $tail after its end makes another file that still reads as PNG. */
function gdiPng(string $tail = ''): string
{
    return (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true).$tail;
}

function gdiPdf(): string
{
    return "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF";
}

/**
 * Google Drive as it answers: each file by its place, ['name', 'mimeType', 'bytes', 'size', 'sides', 'canDownload'] or an
 * answer of its own under 'said' (its description) and 'given' (its bytes). Any other address answers too, so
 * that a request that should not have been made is recorded and does not merely fail.
 *
 * @param  array<int, array<string, mixed>>  $files
 * @return ArrayObject<int, array{url: string, token: string, seconds: float, range: string}> every request, in order
 */
function gdiGoogle(array $files): ArrayObject
{
    $asked = new ArrayObject;
    Http::fake(function (Asked $request, array $options) use ($files, $asked) {
        $asked[] = ['url' => $request->url(), 'token' => implode('', $request->header('Authorization')), 'seconds' => (float) ($options['timeout'] ?? 0), 'range' => $range = implode('', $request->header('Range'))];
        foreach ($files as $place => $file) {
            if (! str_starts_with($request->url(), 'https://www.googleapis.com/drive/v3/files/'.gdiId($place).'?')) {
                continue;
            }
            $answer = $file[str_contains($request->url(), 'alt=media') ? 'given' : 'said'] ?? null;
            if ($answer !== null) {
                return $answer instanceof Closure ? $answer() : $answer;
            }
            $bytes = $file['bytes'] ?? gdiPng((string) $place);
            if (preg_match('/^bytes=(\d+)-(\d+)$/', $range, $of) === 1) {
                $part = substr($bytes, (int) $of[1], (int) $of[2] - (int) $of[1] + 1);

                return $part === '' ? Http::response('', 416) : gdiPart($part, (int) $of[1], strlen($bytes));
            }

            return str_contains($request->url(), 'alt=media')
                ? Http::response($bytes, 200, ['Content-Type' => $file['mimeType'] ?? 'image/png'])
                : Http::response(array_filter([
                    'name' => $file['name'] ?? "Ảnh {$place}.png", 'mimeType' => $file['mimeType'] ?? 'image/png',
                    'size' => array_key_exists('size', $file) ? $file['size'] : (string) strlen($bytes),
                    'imageMediaMetadata' => isset($file['sides']) ? ['width' => $file['sides'][0], 'height' => $file['sides'][1]] : null,
                    'capabilities' => ['canDownload' => $file['canDownload'] ?? true],
                ], fn (mixed $value): bool => $value !== null));
        }

        return Http::response(gdiPng('from elsewhere'), 200, ['Content-Type' => 'image/png']);
    });

    return $asked;
}

/** A part of a file, as Google gives it. */
function gdiPart(string $bytes, int $from, int $whole): mixed
{
    return Http::response($bytes, 206, ['Content-Type' => 'image/png', 'Content-Range' => 'bytes '.$from.'-'.($from + strlen($bytes) - 1).'/'.$whole]);
}

/** Google's refusal, in its own form. */
function gdiRefusal(int $status, string $reason = 'whatever'): mixed
{
    return Http::response(['error' => ['code' => $status, 'message' => 'Google says '.GDI_TOKEN.' '.gdiId(0), 'errors' => [['reason' => $reason]]]], $status);
}

function gdiRows(int $site = 1): int
{
    return DB::connection('pgsql_admin')->table('media')->where('site_id', $site)->count();
}

/** Nothing came in: no row, and nothing left in storage, the staging included. */
function gdiAssertNothingKept(): void
{
    expect(gdiRows())->toBe(0)->and(Storage::disk('r2')->allFiles())->toBe([]);
}

/** @param list<string> $lines */
function gdiCollectLog(array &$lines): void
{
    Event::listen(MessageLogged::class, function (MessageLogged $line) use (&$lines): void {
        $fault = $line->context['exception'] ?? null;
        $lines[] = $line->message.' '.($fault instanceof Throwable ? (string) $fault : '').' '.json_encode(array_diff_key($line->context, ['exception' => 1]), JSON_PARTIAL_OUTPUT_ON_ERROR);
    });
}

// ── the way in ──────────────────────────────────────────────────────────────────────────

it('brings the chosen files into the library in their order, as an ordinary upload does', function (): void {
    $member = gdiMember(sites: [1, 2]);
    $folder = app(Tenancy::class)->enter(1, fn (): int => MediaFolder::query()->create(['name' => 'Thực đơn', 'slug' => 'gdi-thuc-don'])->id);
    $jpeg = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00\xFF\xD9";
    $asked = gdiGoogle([
        ['name' => 'Bảng Giá.png', 'bytes' => gdiPng('a')],
        ['name' => 'Thực đơn.pdf', 'mimeType' => 'application/pdf', 'bytes' => gdiPdf()],
        ['name' => 'Mặt tiền.jpg', 'mimeType' => 'image/jpeg', 'bytes' => $jpeg],
    ]);
    $code = gdiPick($member, 3, $folder);

    gdiPost($this, $member, 'status', ['pick' => $code])->assertOk()->assertExactJson(['state' => 'ready', 'count' => 3]);
    expect(count($asked))->toBe(0);
    gdiPost($this, $member, 'files', ['pick' => $code])->assertOk()->assertExactJson(['files' => $files = [
        ['index' => 0, 'name' => 'Bảng Giá.png', 'size' => strlen(gdiPng('a')), 'mime' => 'image/png'],
        ['index' => 1, 'name' => 'Thực đơn.pdf', 'size' => strlen(gdiPdf()), 'mime' => 'application/pdf'],
        ['index' => 2, 'name' => 'Mặt tiền.jpg', 'size' => strlen($jpeg), 'mime' => 'image/jpeg'],
    ]]);
    // asked once: the ticket keeps the answer
    gdiPost($this, $member, 'files', ['pick' => $code])->assertExactJson(['files' => $files]);
    expect(count($asked))->toBe(3);

    $rows = [];
    foreach ([2, 0, 1] as $place) {
        $ulid = gdiPost($this, $member, 'import', ['pick' => $code, 'index' => $place])->assertOk()->assertJsonStructure(['ulid'])->json('ulid');
        $rows[$place] = DB::connection('pgsql_admin')->table('media')->where('ulid', $ulid)->sole();
    }
    expect(count($asked))->toBe(6)->and(gdiRows())->toBe(3);
    foreach ([['Bảng Giá.png', 'image/png', gdiPng('a')], ['Thực đơn.pdf', 'application/pdf', gdiPdf()], ['Mặt tiền.jpg', 'image/jpeg', $jpeg]] as $place => [$name, $mime, $bytes]) {
        $row = $rows[$place];
        expect([$row->site_id, $row->folder_id, $row->created_by, $row->original_filename, $row->mime, $row->size, $row->hash])
            ->toBe([1, $folder, $member->id, $name, $mime, strlen($bytes), hash('sha256', $bytes)]);
        Storage::disk('r2')->assertExists($row->storage_key);
        // the same file from the computer, on another website: the same key after the website's code
        $path = tempnam(sys_get_temp_dir(), 'gdi');
        file_put_contents($path, $bytes);
        $this->actingAs($member)->post('http://b.test/admin/media/upload', ['file' => new UploadedFile($path, $name, $mime, null, true)])->assertOk();
        $own = DB::connection('pgsql_admin')->table('media')->where('site_id', 2)->where('hash', $row->hash)->sole();
        expect(Str::after($row->storage_key, '/'))->toBe(Str::after($own->storage_key, '/'))
            ->and([$row->slug, $row->width, $row->height])->toBe([$own->slug, $own->width, $own->height]);
    }
    expect(Storage::disk('r2')->allFiles('_incoming'))->toBe([]);
});

it('asks Google at its one address, for the chosen files, with the access token in the header alone', function (): void {
    $asked = gdiGoogle([[], []]);
    $member = gdiMember();
    $code = gdiPick($member, 2);
    $stray = ['url' => 'https://evil.example/x.png', 'id' => 'another-drive-file-id', 'ids' => ['another-drive-file-id'], 'host' => 'evil.example', 'name' => 'mine.png'];
    gdiPost($this, $member, 'files', ['pick' => $code, ...$stray])->assertOk();
    gdiPost($this, $member, 'import', ['pick' => $code, 'index' => 1, ...$stray])->assertOk();

    expect(array_column($asked->getArrayCopy(), 'url'))->toBe([
        ...array_map(fn (int $place): string => 'https://www.googleapis.com/drive/v3/files/'.gdiId($place).'?fields=name%2CmimeType%2Csize%2CimageMediaMetadata%28width%2Cheight%29%2Ccapabilities%2FcanDownload&supportsAllDrives=true', [0, 1]),
        'https://www.googleapis.com/drive/v3/files/'.gdiId(1).'?alt=media&supportsAllDrives=true',
    ])->and(array_unique(array_column($asked->getArrayCopy(), 'token')))->toBe(['Bearer '.GDI_TOKEN]);
    expect(DB::connection('pgsql_admin')->table('media')->value('original_filename'))->toBe('Ảnh 1.png');
});

it('brings a file in without its list having been asked for', function (): void {
    $asked = gdiGoogle([['name' => 'Một.png']]);
    $member = gdiMember();
    $code = gdiPick($member, 1);
    gdiPost($this, $member, 'import', ['pick' => $code, 'index' => 0])->assertOk();

    expect(count($asked))->toBe(2)->and(DB::connection('pgsql_admin')->table('media')->value('original_filename'))->toBe('Một.png');
    gdiPost($this, $member, 'files', ['pick' => $code])->assertJsonPath('files.0.name', 'Một.png');
    expect(count($asked))->toBe(2);
});

it('makes one library file of a file brought in twice', function (): void {
    $asked = gdiGoogle([[]]);
    $member = gdiMember();
    $code = gdiPick($member, 1);
    $first = gdiPost($this, $member, 'import', ['pick' => $code, 'index' => 0])->json('ulid');
    $calls = count($asked);

    gdiPost($this, $member, 'import', ['pick' => $code, 'index' => 0])->assertOk()->assertExactJson(['ulid' => $first]);
    expect(count($asked))->toBe($calls)->and(gdiRows())->toBe(1);
    // deleted meanwhile: it is no answer any more, and the ordinary rule of the Trash speaks
    app(Tenancy::class)->enter(1, fn () => Media::query()->where('ulid', $first)->sole()->delete());
    gdiPost($this, $member, 'import', ['pick' => $code, 'index' => 0])->assertUnprocessable()->assertJsonPath('reason', 'in_trash');
});

it('leaves a file in no folder when its folder went, or is going, meanwhile', function (bool $going): void {
    gdiGoogle([[]]);
    $member = gdiMember();
    $folder = app(Tenancy::class)->enter(1, fn (): int => MediaFolder::query()->create(['name' => 'Đi', 'slug' => 'gdi-di'])->id);
    $code = gdiPick($member, 1, $folder);
    $going ? Cache::put('media:folder-deleting:1:'.$folder, 1, 60) : DB::connection('pgsql_admin')->table('media_folders')->where('id', $folder)->delete();

    gdiPost($this, $member, 'import', ['pick' => $code, 'index' => 0])->assertOk();
    expect(DB::connection('pgsql_admin')->table('media')->sole()->folder_id)->toBeNull();
})->with(['gone' => false, 'being deleted' => true]);

it('keeps a name on one line, within the column, and never empty', function (?string $said, string $kept): void {
    gdiGoogle([['said' => Http::response(['name' => $said, 'mimeType' => 'image/png', 'size' => '90'])]]);
    $member = gdiMember();
    gdiPost($this, $member, 'import', ['pick' => $code = gdiPick($member, 1), 'index' => 0])->assertOk();

    expect(DB::connection('pgsql_admin')->table('media')->value('original_filename'))->toBe($kept);
    gdiPost($this, $member, 'files', ['pick' => $code])->assertJsonPath('files.0.name', $kept);
})->with([
    'control characters' => ["a\r\nb\0c\t.png", 'a b c .png'],
    'a turned direction' => ["anh\u{202E}gnp.exe", 'anh gnp.exe'],
    'too long' => [str_repeat('ả', 300), str_repeat('ả', 255)],
    'only control characters' => ["\n\t", 'google-drive'],
    'none' => [null, 'google-drive'],
]);

// ── who may ─────────────────────────────────────────────────────────────────────────────

dataset('gdi endpoints', ['status', 'files', 'import', 'picture', 'forget']);

it('answers a pick that is not one\'s own as one that is over', function (string $what, Closure $as): void {
    $asked = gdiGoogle([[]]);
    $owner = gdiMember(sites: [1, 2]);
    $code = gdiPick($owner, 1);
    $answer = $as($this, $owner, $code, fn (User $member, string $pick, string $host = 'a.test') => gdiPost($this, $member, $what, ['pick' => $pick, 'index' => 0], $host));

    $answer->assertStatus($what === 'status' ? 200 : 410)->assertExactJson(['state' => 'expired']);
    expect(count($asked))->toBe(0)->and(gdiRows())->toBe(0)->and(gdiRows(2))->toBe(0)
        ->and(gdiTicket($owner, $code)?->state)->toBe(PickState::Ready);
})->with('gdi endpoints')->with([
    // the same password, so that the session itself is not what ends it
    'another member' => [fn ($test, User $owner, string $code, Closure $post) => $post(gdiMember(with: ['password' => $owner->getRawOriginal('password')]), $code)],
    'another website' => [fn ($test, User $owner, string $code, Closure $post) => $post($owner, $code, 'b.test')],
    'another session' => [function ($test, User $owner, string $code, Closure $post) {
        $test->flushSession();
        $test->withCookie(config('session.cookie'), str_repeat('t', 40));

        return $post($owner, $code);
    }],
    'an unknown code' => [fn ($test, User $owner, string $code, Closure $post) => $post($owner, Str::random(40))],
    'no code' => [fn ($test, User $owner, string $code, Closure $post) => $post($owner, '')],
]);

it('refuses who may not add pictures here', function (string $what, Closure $as, int $status): void {
    $asked = gdiGoogle([[]]);
    $member = gdiMember();
    $code = gdiPick($member, 1);
    $as($this, $member, $code)->postJson('http://a.test/admin/media/sources/'.$what, ['pick' => $code, 'index' => 0])->assertStatus($status);

    expect(count($asked))->toBe(0)->and(gdiRows())->toBe(0)->and(gdiTicket($member, $code)?->state)->toBe(PickState::Ready);
})->with('gdi endpoints')->with([
    'without the right' => [function ($test, User $member) {
        app(Tenancy::class)->enter(1, function () use ($member): void {
            $member->roles()->detach();
            grantRole($member, 'gdi-reader', ['media.view']);
        });
        app(TeamContext::class)->forget();

        return $test->actingAs($member->fresh());
    }, 403],
    'a support session' => [function ($test, User $member) {
        $staff = User::factory()->create();
        app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('support'));
        app(PlatformAccess::class)->forgetMemo();

        return $test->actingAs($member)->withSession(['support_session' => [
            'staff_id' => $staff->getKey(), 'staff_label' => 'Hỗ trợ', 'member_id' => $member->getKey(), 'reason' => 'Kiểm tra',
            'site_id' => 1, 'expires_at' => now()->getTimestamp() + 1200, 'session_ulid' => null,
        ]]);
    }, 403],
    // sent to the sign-in page, as from the upload endpoints
    'a guest' => [fn ($test) => $test, 302],
    'a paused website' => [function ($test, User $member) {
        DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => 'paused']);

        return $test->actingAs($member);
    }, 403],
]);

it('takes the pick code from the body alone', function (string $what): void {
    gdiGoogle([[]]);
    $member = gdiMember();
    $code = gdiPick($member, 1);
    $this->actingAs($member)->postJson("http://a.test/admin/media/sources/{$what}?pick={$code}&index=0", [])->assertExactJson(['state' => 'expired']);
    expect(gdiTicket($member, $code))->not->toBeNull();
})->with('gdi endpoints');

it('takes only a place in the list of the ticket', function (mixed $index): void {
    $asked = gdiGoogle([[], []]);
    $member = gdiMember();
    gdiPost($this, $member, 'import', ['pick' => gdiPick($member, 2), 'index' => $index])->assertUnprocessable()->assertExactJson(['message' => __('media.err_file_invalid'), 'reason' => 'file_invalid']);

    expect(count($asked))->toBe(0);
    gdiAssertNothingKept();
})->with(['past the end' => 2, 'before the start' => -1, 'a word' => 'x', 'a Drive id' => '1Drive-File_of-the-pick-000', 'a number as text' => '1', 'a fraction' => 0.5, 'true' => true, 'a list' => [[0]], 'none' => null]);

it('fetches nothing for a pick that is not ready, and says how it stands', function (Closure $end, array $says): void {
    $asked = gdiGoogle([[]]);
    $member = gdiMember();
    $code = Str::random(40);
    gdiIn($member, function (PickTickets $tickets, Request $request) use ($code, $end): void {
        $tickets->open($request, $code, 'drive', null);
        $end($tickets, $tickets->ofCode($request, $code));
    });

    gdiPost($this, $member, 'status', ['pick' => $code])->assertOk()->assertExactJson($says);
    foreach (['files', 'import'] as $what) {
        gdiPost($this, $member, $what, ['pick' => $code, 'index' => 0])->assertConflict()->assertExactJson($says);
    }
    expect(count($asked))->toBe(0);
})->with([
    'waiting' => [fn () => null, ['state' => 'waiting']],
    'cancelled' => [fn (PickTickets $tickets, PickTicket $ticket) => $tickets->cancel($ticket), ['state' => 'cancelled']],
    'refused by an organisation' => [fn (PickTickets $tickets, PickTicket $ticket) => $tickets->fail($ticket, PickTicket::ORGANISATION), ['state' => 'failed', 'reason' => 'organisation']],
    'too many files' => [fn (PickTickets $tickets, PickTicket $ticket) => $tickets->fail($ticket, PickTicket::TOO_MANY, 26), ['state' => 'failed', 'reason' => 'too_many', 'count' => 26]],
]);

it('stops once the source is switched off', function (): void {
    $asked = gdiGoogle([[]]);
    $member = gdiMember();
    $code = gdiPick($member, 1);
    app(PlatformSettings::class)->put('picture_sources', 'google', ['client_id' => 'pictures', 'client_secret' => SecretCipher::encrypt('secret'), 'drive' => false]);

    foreach (['files', 'import'] as $what) {
        gdiPost($this, $member, $what, ['pick' => $code, 'index' => 0])->assertStatus(410)->assertExactJson(['state' => 'expired']);
    }
    expect(count($asked))->toBe(0);
});

// ── where the token goes, and what comes back ───────────────────────────────────────────

it('never takes the access token to another host', function (string $location): void {
    $elsewhere = fn () => Http::response('', 302, ['Location' => $location]);
    $asked = gdiGoogle([['given' => $elsewhere], ['said' => $elsewhere]]);
    $member = gdiMember();
    $code = gdiPick($member, 2);
    foreach ([0, 1] as $place) {
        gdiPost($this, $member, 'import', ['pick' => $code, 'index' => $place])->assertUnprocessable()->assertJsonPath('reason', 'fetch_failed');
    }

    // the description of each and the bytes of the first; not one request to where they were sent
    expect(count($asked))->toBe(3)->and(array_unique(array_map(fn (array $one): string => (string) parse_url($one['url'], PHP_URL_HOST).parse_url($one['url'], PHP_URL_SCHEME), $asked->getArrayCopy())))->toBe(['www.googleapis.comhttps']);
    gdiAssertNothingKept();
})->with(['another host' => 'https://evil.example/x.png', 'a host of Google\'s' => 'https://doc-0s.googleusercontent.com/x.png', 'no encryption' => 'http://www.googleapis.com/x.png', 'a name in the address' => 'https://www.googleapis.com@evil.example/x.png']);

it('follows Google to another address of the same host', function (): void {
    gdiGoogle([['given' => fn () => Http::response('', 302, ['Location' => 'https://www.googleapis.com/download/drive/v3/files/x?alt=media'])]]);
    $member = gdiMember();
    gdiPost($this, $member, 'import', ['pick' => gdiPick($member, 1), 'index' => 0])->assertOk();

    expect(DB::connection('pgsql_admin')->table('media')->value('hash'))->toBe(hash('sha256', gdiPng('from elsewhere')));
});

it('says at once which files cannot come, and never asks for their bytes', function (array $file, string $error): void {
    $asked = gdiGoogle([$file]);
    $member = gdiMember();
    $code = gdiPick($member, 1);

    gdiPost($this, $member, 'files', ['pick' => $code])->assertOk()->assertJsonPath('files.0.error', $error);
    gdiPost($this, $member, 'import', ['pick' => $code, 'index' => 0])->assertUnprocessable()->assertJsonPath('reason', $error);
    expect(count($asked))->toBe(1);
    gdiAssertNothingKept();
})->with([
    'a GIF over 10 MB' => [['mimeType' => 'image/gif', 'size' => (string) (10 * 1024 * 1024 + 1)], 'too_large'],
    'a PDF over 10 MB' => [['mimeType' => 'application/pdf', 'size' => (string) (10 * 1024 * 1024 + 1)], 'too_large'],
    'a picture over 50 MB' => [['size' => (string) (50 * 1024 * 1024 + 1)], 'too_large'],
    'a Google document' => [['mimeType' => 'application/vnd.google-apps.document', 'size' => null], 'unsupported_type'],
    'an SVG' => [['mimeType' => 'image/svg+xml'], 'unsupported_type'],
    'an office file' => [['mimeType' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'], 'unsupported_type'],
    'a film' => [['mimeType' => 'video/mp4'], 'unsupported_type'],
    'no download allowed' => [['canDownload' => false], 'no_download'],
    'not found' => [['said' => gdiRefusalLater(404)], 'not_found'],
    'not for this person' => [['said' => gdiRefusalLater(403, 'insufficientFilePermissions')], 'no_download'],
]);

it('brings no PDF into a picture field, whatever the list or Google said', function (mixed $pictures, bool $taken, string $type, int $requests): void {
    $member = gdiMember();
    $asked = gdiGoogle([['name' => 'menu.pdf', 'mimeType' => $type, 'bytes' => gdiPdf()]]);
    $code = gdiPick($member, 1);

    $answer = gdiPost($this, $member, 'import', ['pick' => $code, 'index' => 0, 'pictures' => $pictures]);

    if ($taken) {
        $answer->assertOk()->assertJsonStructure(['ulid']);

        return;
    }
    $answer->assertUnprocessable()->assertJsonPath('reason', 'unsupported_type');
    expect(count($asked))->toBe($requests);
    gdiAssertNothingKept();
})->with([
    'a picture field' => [true, false, 'application/pdf', 1],
    'a picture field, the file named a picture' => [true, false, 'image/jpeg', 2],
    'the library page' => [false, true, 'application/pdf', 2],
]);

/** gdiRefusal() once the application is there: a dataset is built before it. */
function gdiRefusalLater(int $status, string $reason = 'whatever'): Closure
{
    return fn (): mixed => gdiRefusal($status, $reason);
}

it('goes by the bytes, whatever the name, the type or the size say', function (string $bytes, string $error): void {
    gdiGoogle([['name' => 'anh.jpg', 'mimeType' => 'image/jpeg', 'size' => '100', 'bytes' => $bytes]]);
    $member = gdiMember();
    gdiPost($this, $member, 'import', ['pick' => gdiPick($member, 1), 'index' => 0])->assertUnprocessable()->assertJsonPath('reason', $error)->assertJsonPath('message', __($error === 'too_large' ? 'media.err_max' : 'media.err_mimes'));

    gdiAssertNothingKept();
})->with([
    'an SVG' => ['<svg xmlns="http://www.w3.org/2000/svg"><script>1</script></svg>', 'unsupported_type'],
    'HTML' => ['<!doctype html><title>x</title>', 'unsupported_type'],
    'PHP' => ['<?php echo 1;', 'unsupported_type'],
    'nothing' => ['', 'unsupported_type'],
    'a picture over 10 MB' => [fn (): string => gdiPng(str_repeat('x', 10 * 1024 * 1024)), 'too_large'],
]);

it('fetches a file once whose bytes show that it cannot come', function (string $bytes, string $error): void {
    $asked = gdiGoogle([['name' => 'anh.jpg', 'mimeType' => 'image/jpeg', 'size' => '100', 'bytes' => $bytes]]);
    $member = gdiMember();
    $code = gdiPick($member, 1);
    foreach (range(1, 3) as $try) {
        gdiPost($this, $member, 'import', ['pick' => $code, 'index' => 0])->assertUnprocessable()->assertJsonPath('reason', $error);
    }

    expect(count($asked))->toBe(2) // what Google says of it, and its bytes
        ->and(gdiTicket($member, $code)->files[0])->toMatchArray(['name' => 'anh.jpg', 'error' => $error]);
})->with([
    'no picture' => ['<!doctype html><title>x</title>', 'unsupported_type'],
    'over 10 MB' => [fn (): string => gdiPng(str_repeat('x', 10 * 1024 * 1024)), 'too_large'],
]);

it('fetches a file again that was refused for something that can change', function (): void {
    $asked = gdiGoogle([['bytes' => gdiPng()]]);
    $member = gdiMember();
    gdiPost($this, $member, 'import', ['pick' => gdiPick($member, 1), 'index' => 0])->assertOk();
    DB::connection('pgsql_admin')->table('media')->update(['deleted_at' => now()]);
    $code = gdiPick($member, 1);
    gdiPost($this, $member, 'import', ['pick' => $code, 'index' => 0])->assertUnprocessable()->assertJsonPath('reason', 'in_trash');
    DB::connection('pgsql_admin')->table('media')->update(['deleted_at' => null]);
    gdiPost($this, $member, 'import', ['pick' => $code, 'index' => 0])->assertOk();

    expect(count($asked))->toBe(5)->and(gdiRows())->toBe(1);
});

it('keeps the type of the bytes when Google names another one', function (): void {
    gdiGoogle([['name' => 'anh.jpg', 'mimeType' => 'image/jpeg', 'bytes' => gdiPng()]]);
    $member = gdiMember();
    gdiPost($this, $member, 'import', ['pick' => gdiPick($member, 1), 'index' => 0])->assertOk();

    $row = DB::connection('pgsql_admin')->table('media')->sole();
    expect($row->mime)->toBe('image/png')->and($row->storage_key)->toEndWith('.png');
});

it('says why Google did not give the bytes', function (Closure $given, string $reason): void {
    gdiGoogle([['given' => $given]]);
    $member = gdiMember();
    $code = gdiPick($member, 1);
    $answer = gdiPost($this, $member, 'import', ['pick' => $code, 'index' => 0])->assertUnprocessable()->assertJsonPath('reason', $reason);

    expect(array_keys($answer->json()))->toBe(['message', 'reason'])->and($answer->json('message'))->not->toBe('')->not->toStartWith('media.')->not->toContain('Google says');
    // a dead token ends the pick
    expect(gdiTicket($member, $code) === null)->toBe($reason === 'pick_expired');
    gdiAssertNothingKept();
})->with([
    '401' => [fn () => gdiRefusal(401, 'authError'), 'pick_expired'],
    '403' => [fn () => gdiRefusal(403, 'cannotDownloadFile'), 'no_download'],
    '403 for the app\'s rights' => [fn () => gdiRefusal(403, 'insufficientPermissions'), 'fetch_failed'],
    '403 without a reason' => [fn () => Http::response('<html>Forbidden</html>', 403), 'fetch_failed'],
    '403 for the pace' => [fn () => gdiRefusal(403, 'userRateLimitExceeded'), 'fetch_failed'],
    '404' => [fn () => gdiRefusal(404, 'notFound'), 'not_found'],
    '429' => [fn () => gdiRefusal(429), 'fetch_failed'],
    '500' => [fn () => gdiRefusal(500), 'fetch_failed'],
    'no answer in time' => [fn () => throw new ConnectionException('Operation timed out '.GDI_TOKEN), 'fetch_failed'],
]);

it('ends the pick when Google no longer takes the token for its files', function (): void {
    gdiGoogle([[], ['said' => gdiRefusalLater(401)]]);
    $member = gdiMember();
    gdiPost($this, $member, 'files', ['pick' => $code = gdiPick($member, 2)])->assertStatus(410)->assertExactJson(['state' => 'expired']);
    gdiPost($this, $member, 'status', ['pick' => $code])->assertExactJson(['state' => 'expired']);
});

it('asks again only about a file Google could not be asked about', function (): void {
    $down = true;
    $asked = gdiGoogle([[], ['said' => function () use (&$down): mixed {
        return $down ? gdiRefusal(503) : Http::response(['name' => 'Hai.png', 'mimeType' => 'image/png', 'size' => '90']);
    }]]);
    $member = gdiMember();
    $code = gdiPick($member, 2);
    gdiPost($this, $member, 'files', ['pick' => $code])->assertJsonPath('files.1', ['index' => 1, 'name' => '', 'size' => null, 'mime' => '', 'error' => 'fetch_failed'])->assertJsonMissingPath('files.0.error');
    $down = false;
    gdiPost($this, $member, 'files', ['pick' => $code])->assertJsonPath('files.1', ['index' => 1, 'name' => 'Hai.png', 'size' => 90, 'mime' => 'image/png']);
    expect(count($asked))->toBe(3);
});

// ── the rules of an ordinary upload ─────────────────────────────────────────────────────

it('refuses, and takes, what an upload from the computer would', function (Closure $before, array $permissions, ?string $reason): void {
    gdiGoogle([['name' => 'Mới.png', 'bytes' => gdiPng('same')]]);
    $member = gdiMember($permissions);
    $before($this, $member);
    $rows = gdiRows();
    $file = UploadedFile::fake()->createWithContent('Mới.png', gdiPng('same'));
    $imported = gdiPost($this, $member, 'import', ['pick' => gdiPick($member, 1), 'index' => 0]);
    $uploaded = $this->actingAs($member)->post('http://a.test/admin/media/upload', ['file' => $file]);

    expect($imported->getStatusCode())->toBe($uploaded->getStatusCode())->and($imported->json())->toBe($uploaded->json())->and($imported->json('reason'))->toBe($reason)
        ->and(gdiRows())->toBe($rows)->and(Storage::disk('r2')->allFiles('_incoming'))->toBe([]);
})->with([
    'a file already here' => [fn ($test, User $member) => $test->actingAs($member)->post('http://a.test/admin/media/upload', ['file' => UploadedFile::fake()->createWithContent('Cũ.png', gdiPng('same'))])->assertOk(), ['media.view', 'media.upload'], null],
    'a file in the Trash' => [gdiTrashed(...), ['media.view', 'media.upload'], 'in_trash'],
    'a file in the Trash, for who may restore it' => [gdiTrashed(...), ['media.view', 'media.upload', 'media.delete.any'], null],
    'no room left' => [function (): void {
        config(['media.storage_enforce' => true]);
        app(Tenancy::class)->enter(1, fn () => SiteFeature::query()->create(['feature_key' => MediaStorage::FEATURE, 'value' => 0]));
    }, ['media.view', 'media.upload'], 'storage_full'],
]);

function gdiTrashed(object $test, User $member): void
{
    $ulid = $test->actingAs($member)->post('http://a.test/admin/media/upload', ['file' => UploadedFile::fake()->createWithContent('Cũ.png', gdiPng('same'))])->assertOk()->json('ulid');
    app(Tenancy::class)->enter(1, fn () => Media::query()->where('ulid', $ulid)->sole()->delete());
}

it('leaves nothing in the staging when the file cannot be stored', function (bool $lostAnswer): void {
    gdiGoogle([[]]);
    $member = gdiMember();
    $fake = Storage::fake('r2');
    $driver = Mockery::mock(Filesystem::class, [$fake->getAdapter()])->makePartial();
    // the staging takes it, the library's own place does not; or the staging took it and could not say so
    $driver->shouldReceive('write')->andReturnUsing(function (string $path, string $bytes) use ($fake, $lostAnswer): void {
        if (str_starts_with($path, '_incoming/')) {
            $fake->getAdapter()->write($path, $bytes, new Config);
        }
        if ($lostAnswer || ! str_starts_with($path, '_incoming/')) {
            throw UnableToWriteFile::atLocation($path);
        }
    });
    Storage::set('r2', new FilesystemAdapter($driver, $fake->getAdapter(), ['throw' => false]));

    gdiPost($this, $member, 'import', ['pick' => gdiPick($member, 1), 'index' => 0])->assertUnprocessable()->assertJsonPath('reason', 'storage_failed');
    gdiAssertNothingKept();
})->with(['in the library' => false, 'in the staging, or so it seems' => true]);

// ── load ────────────────────────────────────────────────────────────────────────────────

it('is busy at the second file of a member and the third of the platform', function (array $working, string $what): void {
    $asked = gdiGoogle([[]]);
    $member = gdiMember();
    $code = gdiPick($member, 1);
    $slots = app(ImportSlots::class);
    $import = fn (): TestResponse => gdiPost($this, $member, $what, ['pick' => $code, 'index' => 0]);
    $busy = array_reduce($working, fn (Closure $work, int $of): Closure => fn () => $slots->run(1, $of === 0 ? $member->id : 1_000_000 + $of, $work), $import)();

    $busy->assertTooManyRequests()->assertJsonPath('reason', 'busy')->assertHeader('Retry-After', '2');
    expect(array_keys($busy->json()))->toBe(['message', 'reason'])->and(count($asked))->toBe(0);
    // every place was given back, the member's one of a refused try too
    $import()->assertOk();
})->with(['one of the member' => [[0]], 'two of others' => [[1, 2]]])->with(['import', 'files']);

it('lets a file through while another member brings one in', function (): void {
    gdiGoogle([[]]);
    $member = gdiMember();
    $code = gdiPick($member, 1);
    $slots = app(ImportSlots::class);
    $slots->run(1, 1_000_001, fn (): TestResponse => gdiPost($this, $member, 'import', ['pick' => $code, 'index' => 0]))->assertOk();
});

it('gives the places back after a failure, and by themselves after a cut request', function (): void {
    gdiGoogle([['given' => gdiRefusalLater(500)], ['bytes' => '<?php']]);
    $member = gdiMember();
    $code = gdiPick($member, 2);
    foreach ([0, 1, 0, 1, 0, 1, 0, 1] as $place) {
        gdiPost($this, $member, 'import', ['pick' => $code, 'index' => $place])->assertUnprocessable();
    }

    $slots = app(ImportSlots::class);
    $another = fn (): bool => $slots->run(1, $member->id, fn (): bool => true);
    expect(fn () => $slots->run(1, $member->id, $another))->toThrow(DriveFileRefusedException::class, 'busy')
        // one that never came to its end: a minute later its place is free
        ->and($slots->run(1, $member->id, function () use ($another): bool {
            $this->travel(61)->seconds();

            return $another();
        }))->toBeTrue();
});

it('lets one full pick through its counts, its polling included', function (): void {
    gdiGoogle(array_fill(0, 20, []));
    $member = gdiMember();
    $code = gdiPick($member, 20);
    foreach (range(1, 60) as $ignored) {
        gdiPost($this, $member, 'status', ['pick' => $code])->assertOk();
    }
    gdiPost($this, $member, 'files', ['pick' => $code])->assertOk()->assertJsonCount(20, 'files');
    foreach (range(0, 19) as $place) {
        gdiPost($this, $member, 'import', ['pick' => $code, 'index' => $place])->assertOk();
    }
    gdiPost($this, $member, 'forget', ['pick' => $code])->assertNoContent();

    expect(gdiRows())->toBe(20);
});

it('asks the database no more for a longer pick', function (): void {
    gdiGoogle(array_fill(0, 20, []));
    $member = gdiMember();
    [$short, $long] = [gdiPick($member, 1), gdiPick($member, 20)];
    $count = function (string $what, string $code) use ($member): int {
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });
        gdiPost($this, $member, $what, ['pick' => $code, 'index' => 0])->assertOk();

        return $queries;
    };
    $count('status', $short); // warm: the permissions are read once
    $seen = ['status' => $count('status', $short), 'status of 20' => $count('status', $long), 'files' => $count('files', $short), 'files of 20' => $count('files', $long), 'import' => $count('import', $long), 'again' => $count('import', $long)];

    expect($seen['status of 20'])->toBe($seen['status'])->and($seen['files of 20'])->toBe($seen['files'])
        ->and($seen['status'])->toBeLessThanOrEqual(4)->and($seen['files'])->toBeLessThanOrEqual(5)
        ->and($seen['import'])->toBeLessThanOrEqual(16)->and($seen['again'])->toBeLessThanOrEqual(6);
});

it('is busy while every place of the long waits is taken, and brings the file as soon as one is free', function (string $what): void {
    $asked = gdiGoogle([[]]);
    $member = gdiMember();
    $code = gdiPick($member, 1);
    $held = holdWaitingPlaces(WaitingPlaces::PLACES);
    $send = fn (): TestResponse => gdiPost($this, $member, $what, ['pick' => $code, 'index' => 0]);

    $busy = $send()->assertTooManyRequests()->assertJsonPath('reason', 'busy')->assertHeader('Retry-After', '2');
    expect(array_keys($busy->json()))->toBe(['message', 'reason'])->and(count($asked))->toBe(0);

    // the refusal kept neither the member's place nor one of the platform's
    WaitingPlaces::giveBack($held[0]);
    $send()->assertOk();
    expect(freeWaitingPlaces())->toBe(1);
})->with(['import', 'files']);

it('holds a place of the long waits while it works, and gives it back after a failure or by itself', function (): void {
    $slots = app(ImportSlots::class);
    expect($slots->run(1, 7, fn (): int => freeWaitingPlaces()))->toBe(WaitingPlaces::PLACES - 1)
        ->and(fn () => $slots->run(1, 7, fn () => throw new RuntimeException('the work broke off')))->toThrow(RuntimeException::class, 'the work broke off')
        ->and(freeWaitingPlaces())->toBe(WaitingPlaces::PLACES);

    $slots->run(1, 7, function (): void {
        $this->travel(59)->seconds();
        expect(freeWaitingPlaces())->toBe(WaitingPlaces::PLACES - 1);
        $this->travel(2)->seconds();
        expect(freeWaitingPlaces())->toBe(WaitingPlaces::PLACES);
    });
});

it('is busy for a website whose other long waits hold its most places, and brings a file for another one', function (): void {
    $slots = app(ImportSlots::class);
    foreach (range(1, WaitingPlaces::PER_SITE) as $ignored) {
        expect(WaitingPlaces::take(1, 3600))->toHaveCount(2);
    }

    expect(fn () => $slots->run(1, 7, fn (): bool => true))->toThrow(DriveFileRefusedException::class, 'busy')
        ->and($slots->run(2, 8, fn (): bool => true))->toBeTrue();
});

it('counts a file for the website it is brought into', function (string $what): void {
    gdiGoogle([[]]);
    $member = gdiMember();
    $code = gdiPick($member, 1);
    $send = fn (): TestResponse => gdiPost($this, $member, $what, ['pick' => $code, 'index' => 0]);

    $own = array_map(fn (): ?array => WaitingPlaces::take(1, 3600), range(1, WaitingPlaces::PER_SITE));
    $send()->assertTooManyRequests()->assertJsonPath('reason', 'busy');
    array_walk($own, WaitingPlaces::giveBack(...));

    foreach (range(1, WaitingPlaces::PER_SITE) as $ignored) {
        expect(WaitingPlaces::take(2, 3600))->toHaveCount(2);
    }
    $send()->assertOk();
})->with(['import', 'files']);

it('asks for a place only once a file is within the limits of its member and the platform', function (): void {
    $slots = app(ImportSlots::class);
    $asked = [];
    $cache = Cache::getFacadeRoot();
    Cache::partialMock()->shouldReceive('lock')->andReturnUsing(function (string $name, int $seconds) use ($cache, &$asked): Lock {
        $asked[] = $name;

        return $cache->lock($name, $seconds);
    });
    $refused = function (int $member) use ($slots, &$asked): array {
        $asked = [];
        expect(fn () => $slots->run(1, $member, fn (): bool => true))->toThrow(DriveFileRefusedException::class, 'busy');

        return array_values(array_filter($asked, fn (string $name): bool => str_starts_with($name, WaitingPlaces::KEY)));
    };

    $slots->run(1, 7, function () use ($slots, $refused): void {
        expect($refused(7))->toBe([]);
        $slots->run(1, 8, fn () => expect($refused(9))->toBe([]));
    });
});

it('keeps what the work gave, and gives back the other places, when a place cannot be given back', function (): void {
    $slots = app(ImportSlots::class);
    $broken = Mockery::mock(Lock::class);
    $broken->shouldReceive('get')->andReturnTrue();
    $broken->shouldReceive('release')->andThrow(new RuntimeException('the cache went away'));
    $good = Mockery::mock(Lock::class);
    $good->shouldReceive('get')->andReturnTrue();
    $good->shouldReceive('release')->times(3)->andReturnTrue();
    // the member's, the platform's, and the two of the long waits' place
    Cache::shouldReceive('lock')->times(4)->andReturn($broken, $good, $good, $good);

    expect($slots->run(1, 7, fn (): string => 'done'))->toBe('done');
});

it('gives Google eight seconds for a list and twenty for a file, what it says of the file included', function (): void {
    $asked = gdiGoogle([[], []]);
    $member = gdiMember();
    $code = gdiPick($member, 2);
    gdiPost($this, $member, 'import', ['pick' => $code, 'index' => 0])->assertOk();
    gdiPost($this, $member, 'files', ['pick' => $code])->assertOk();
    [$told, $fetched, $listed] = array_column($asked->getArrayCopy(), 'seconds');

    expect($told)->toBe(5.0)->and($fetched)->toBeGreaterThan(10.0)->toBeLessThanOrEqual(20.0)->and($listed)->toBe(8.0);
});

it('does not fetch a file the website has no room for', function (): void {
    config(['media.storage_enforce' => true]);
    app(Tenancy::class)->enter(1, fn () => SiteFeature::query()->create(['feature_key' => MediaStorage::FEATURE, 'value' => 0]));
    $asked = gdiGoogle([[]]);
    $member = gdiMember();
    gdiPost($this, $member, 'import', ['pick' => gdiPick($member, 1), 'index' => 0])->assertUnprocessable()->assertJsonPath('reason', 'storage_full');

    expect(count($asked))->toBe(1); // what Google says of it, not its bytes
    gdiAssertNothingKept();
});

it('loses nothing of a ticket two requests read at the same time', function (): void {
    $member = gdiMember();
    $code = gdiPick($member, 2);
    $file = fn (string $name): array => ['name' => $name, 'size' => 1, 'mime' => 'image/png', 'error' => null];
    gdiIn($member, function (PickTickets $tickets, Request $request) use ($code, $file): void {
        [$one, $other] = [$tickets->ofCode($request, $code), $tickets->ofCode($request, $code)];
        $tickets->describe($one, [0 => $file('a')]);
        $tickets->describe($other, [1 => $file('b')]);
        $tickets->imported($one, 0, 'first');
        $tickets->imported($other, 1, 'second');
    });
    $held = gdiTicket($member, $code);

    expect($held->imported)->toEqualCanonicalizing(['first', 'second'])->and(array_column($held->files, 'name'))->toEqualCanonicalizing(['a', 'b']);
});

// ── the end, and secrets ────────────────────────────────────────────────────────────────

it('forgets the token and the ticket at the end', function (): void {
    $asked = gdiGoogle([[]]);
    $member = gdiMember();
    $code = gdiPick($member, 1);
    expect(Cache::has('media-pick:'.PickTickets::keyOf($code)))->toBeTrue();
    gdiPost($this, $member, 'forget', ['pick' => $code])->assertNoContent();

    expect(Cache::has('media-pick:'.PickTickets::keyOf($code)))->toBeFalse()->and(gdiTicket($member, $code))->toBeNull();
    gdiPost($this, $member, 'status', ['pick' => $code])->assertOk()->assertExactJson(['state' => 'expired']);
    foreach (['files', 'import', 'forget'] as $what) {
        gdiPost($this, $member, $what, ['pick' => $code, 'index' => 0])->assertStatus(410)->assertExactJson(['state' => 'expired']);
    }
    expect(count($asked))->toBe(0);
});

it('never brings back a pick that was forgotten while a file was coming', function (): void {
    $member = gdiMember();
    $code = gdiPick($member, 1);
    gdiGoogle([['given' => function () use ($code): mixed {
        Cache::forget('media-pick:'.PickTickets::keyOf($code));

        return Http::response(gdiPng());
    }]]);
    gdiPost($this, $member, 'import', ['pick' => $code, 'index' => 0])->assertOk();

    expect(gdiTicket($member, $code))->toBeNull()->and(gdiRows())->toBe(1);
});

it('never brings back a pick that was forgotten in the middle of a change', function (string $change): void {
    $member = gdiMember();
    $code = $change === 'chosen' ? Str::random(40) : gdiPick($member, 1);
    $at = 'media-pick:'.PickTickets::keyOf($code);
    gdiIn($member, function (PickTickets $tickets, Request $request) use ($code, $at, $change): void {
        if ($change === 'chosen') {
            $tickets->open($request, $code, 'drive', null);
        }
        $ticket = $tickets->ofCode($request, $code);
        $forgotten = false;
        // the end comes at the last moment before the change is written
        Event::listen(function (WritingKey $write) use ($tickets, $ticket, $at, &$forgotten): void {
            if ($write->key === $at && ! $forgotten) {
                $forgotten = true;
                $tickets->forget($ticket);
            }
        });
        match ($change) {
            'chosen' => expect($tickets->ready($ticket, GDI_TOKEN, 3599, [gdiId(0)]))->toBeFalse(),
            'imported' => $tickets->imported($ticket, 0, 'ulid'),
            'described' => $tickets->describe($ticket, [0 => ['name' => 'a', 'size' => 1, 'mime' => 'image/png', 'error' => null]]),
        };
        expect($forgotten)->toBeTrue();
    });

    expect(Cache::has($at))->toBeFalse()->and(gdiTicket($member, $code))->toBeNull();
})->with(['chosen', 'imported', 'described']);

it('forgets the token even when the store has no room for the mark', function (): void {
    $member = gdiMember();
    $code = gdiPick($member, 1);
    $at = 'media-pick:'.PickTickets::keyOf($code);
    Event::listen(function (WritingKey $write) use ($at): void {
        if ($write->key === $at.':over') {
            throw new RuntimeException('no room');
        }
    });
    gdiIn($member, function (PickTickets $tickets, Request $request) use ($code): void {
        expect(fn () => $tickets->forget($tickets->ofCode($request, $code)))->toThrow(RuntimeException::class, 'no room');
    });

    expect(Cache::has($at))->toBeFalse();
});

it('ends a pick whose ticket is being changed all the while', function (): void {
    $member = gdiMember();
    $code = gdiPick($member, 1);
    Sleep::fake(syncWithCarbon: true);
    $change = Cache::lock('media-pick:'.PickTickets::keyOf($code).':change', 600);
    $change->get();
    gdiPost($this, $member, 'forget', ['pick' => $code])->assertNoContent();
    $change->release();

    expect(gdiTicket($member, $code))->toBeNull();
});

it('leaves the access token, the Drive ids and the pick code out of the log, the answers, the database and the cache', function (Closure $given): void {
    gdiGoogle([[], ['given' => $given, 'sides' => [4000, 3000]], ['said' => $given]]);
    $lines = [];
    gdiCollectLog($lines);
    $member = gdiMember();
    $code = gdiPick($member, 3);
    $answers = [gdiPost($this, $member, 'status', ['pick' => $code]), gdiPost($this, $member, 'files', ['pick' => $code])];
    foreach ([0, 1, 2] as $place) {
        $answers[] = gdiPost($this, $member, 'picture', ['pick' => $code, 'index' => $place, 'part' => 0]);
        $answers[] = gdiPost($this, $member, 'import', ['pick' => $code, 'index' => $place]);
    }
    expect($lines)->not->toBe([]);

    $places = [
        'log' => implode("\n", $lines),
        'answers' => implode("\n", array_map(fn (TestResponse $answer): string => $answer->getContent().$answer->headers, $answers)),
        'cache' => serialize((fn (): array => $this->storage)->call(Cache::store()->getStore())),
        'database' => json_encode(array_map(fn (string $table): array => DB::connection('pgsql_admin')->table($table)->get()->all(), ['media', 'audit_logs']), JSON_THROW_ON_ERROR),
    ];
    foreach ($places as $where => $text) {
        foreach ([GDI_TOKEN, gdiId(0), gdiId(1), gdiId(2), $code] as $hidden) {
            expect(str_contains(str_replace('\\/', '/', $text), $hidden))->toBeFalse($where.' holds '.$hidden);
        }
    }
})->with([
    'a refusal that repeats what it was sent' => [gdiRefusalLater(500)],
    'a fault that names the address' => [fn () => throw new ConnectionException('cURL error 28 for https://www.googleapis.com/drive/v3/files/'.gdiId(1).' '.GDI_TOKEN)],
    'a redirect that names them' => [fn () => Http::response('', 302, ['Location' => 'https://evil.example/'.gdiId(1).'?access_token='.GDI_TOKEN])],
]);

// ── large pictures ──────────────────────────────────────────────────────────────────────

const GDI_MB = 1024 * 1024;

it('says which pictures the browser may make smaller', function (array $file, bool $large): void {
    gdiGoogle([$file]);
    $member = gdiMember();
    $said = gdiPost($this, $member, 'files', ['pick' => gdiPick($member, 1)])->assertOk()->json('files.0');

    expect($said)->not->toHaveKey('error')->and($said['large'] ?? null)->toBe($large ? true : null);
})->with([
    'at the limit' => [['size' => (string) (10 * GDI_MB), 'sides' => [2560, 2560]], false],
    'over the limit' => [['size' => (string) (10 * GDI_MB + 1)], true],
    'as heavy as the browser takes' => [['mimeType' => 'image/webp', 'size' => (string) (50 * GDI_MB)], true],
    'wide' => [['mimeType' => 'image/jpeg', 'sides' => [2561, 100]], true],
    // Google gives the sides before the picture is turned
    'high' => [['mimeType' => 'image/jpeg', 'sides' => [100, 2561]], true],
    'of unknown size' => [['size' => null, 'sides' => [4000, 3000]], true],
    'sides that are no numbers' => [['sides' => ['4000', null]], false],
    'a wide GIF' => [['mimeType' => 'image/gif', 'sides' => [4000, 3000]], false],
    'a PDF' => [['mimeType' => 'application/pdf'], false],
]);

it('has the numbers and types of the browser that makes pictures smaller', function (): void {
    $script = (string) file_get_contents(resource_path('js/media-shrink.js'));
    preg_match('/MAX_WIDTH = (\d+);/', $script, $width);
    preg_match('/MAX_SOURCE = (\d+) \* 1048576;/', $script, $source);
    preg_match('/const EXT = \{(.*)\};/', $script, $types);
    preg_match_all("/'(image\/\w+)':/", $types[1], $types);

    expect(GoogleDriveFiles::WIDE)->toBe((int) $width[1])
        ->and(GoogleDriveFiles::PICTURE_MAX)->toBe((int) $source[1] * GDI_MB)
        ->and(GoogleDriveFiles::SHRINKABLE)->toBe($types[1]);
});

it('gives a large picture in parts that make it whole, and keeps nothing', function (): void {
    $bytes = gdiPng(random_bytes(5 * GDI_MB));
    $asked = gdiGoogle([[], ['bytes' => $bytes, 'sides' => [4000, 3000]]]);
    $member = gdiMember();
    $code = gdiPick($member, 2);
    $got = '';
    foreach ([0, 1, 2] as $part) {
        $answer = gdiPost($this, $member, 'picture', ['pick' => $code, 'index' => 1, 'part' => $part])->assertOk()
            ->assertHeader('Content-Type', 'application/octet-stream')->assertHeader('Content-Disposition', 'attachment')
            ->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Picture-Size', (string) strlen($bytes));
        $got .= $answer->getContent();
    }

    expect($got === $bytes)->toBeTrue()
        ->and(array_column($asked->getArrayCopy(), 'range'))->toBe(['', 'bytes=0-2097151', 'bytes=2097152-4194303', 'bytes=4194304-6291455'])
        ->and(array_unique(array_column($asked->getArrayCopy(), 'token')))->toBe(['Bearer '.GDI_TOKEN])
        ->and($asked[1]['url'])->toBe('https://www.googleapis.com/drive/v3/files/'.gdiId(1).'?alt=media&supportsAllDrives=true')
        ->and($asked[1]['seconds'])->toBeGreaterThan(10.0)->toBeLessThanOrEqual(20.0);
    gdiAssertNothingKept();
});

it('gives parts of large pictures alone', function (array $file): void {
    $asked = gdiGoogle([$file]);
    $member = gdiMember();
    gdiPost($this, $member, 'picture', ['pick' => gdiPick($member, 1), 'index' => 0, 'part' => 0])->assertUnprocessable();

    expect(implode('', array_column($asked->getArrayCopy(), 'range')))->toBe('')->and(count($asked))->toBe(1);
})->with([
    'a small picture' => [[]], 'a PDF' => [['mimeType' => 'application/pdf', 'bytes' => gdiPdf()]], 'a wide GIF' => [['mimeType' => 'image/gif', 'sides' => [4000, 3000]]],
    'a picture over 50 MB' => [['size' => (string) (50 * GDI_MB + 1)]], 'one that may not be downloaded' => [['sides' => [4000, 3000], 'canDownload' => false]],
]);

it('asks Google for no part that the picture cannot have', function (mixed $index, mixed $part): void {
    $asked = gdiGoogle([['sides' => [4000, 3000]]]);
    $member = gdiMember();
    gdiPost($this, $member, 'picture', ['pick' => gdiPick($member, 1), 'index' => $index, 'part' => $part])->assertUnprocessable()->assertJsonPath('reason', 'file_invalid');

    expect(implode('', array_column($asked->getArrayCopy(), 'range')))->toBe('');
})->with([
    'past the heaviest picture' => [0, 25], 'a huge number' => [0, PHP_INT_MAX], 'below zero' => [0, -1],
    'text' => [0, '0'], 'a list' => [0, [0]], 'none' => [0, null], 'a file that was not chosen' => [1, 0], 'a file named by text' => ['0', 0],
]);

it('gives the part after the end Google first told of a picture that grew since', function (): void {
    gdiGoogle([['sides' => [4000, 3000], 'size' => (string) (2 * GDI_MB), 'given' => fn () => gdiPart('x', 2 * GDI_MB, 2 * GDI_MB + 1)]]);
    $member = gdiMember();

    gdiPost($this, $member, 'picture', ['pick' => gdiPick($member, 1), 'index' => 0, 'part' => 1])->assertOk()->assertHeader('X-Picture-Size', (string) (2 * GDI_MB + 1));
});

it('answers with a part only when it is the one asked for', function (Closure $given, string $reason): void {
    gdiGoogle([['sides' => [4000, 3000], 'size' => (string) (3 * GDI_MB), 'given' => $given]]);
    $member = gdiMember();
    $code = gdiPick($member, 1);
    gdiPost($this, $member, 'picture', ['pick' => $code, 'index' => 0, 'part' => 1])->assertUnprocessable()->assertJsonPath('reason', $reason);

    expect(gdiTicket($member, $code) === null)->toBe($reason === 'pick_expired');
    // the places came back
    app(ImportSlots::class)->run(1, $member->id, fn (): bool => true);
    gdiAssertNothingKept();
})->with([
    'the whole file' => [fn () => Http::response(str_repeat('x', 3 * GDI_MB)), 'fetch_failed'],
    'a small whole file' => [fn () => Http::response('x'), 'fetch_failed'],
    'another part' => [fn () => gdiPart(str_repeat('x', GDI_MB), 0, 3 * GDI_MB), 'fetch_failed'],
    'less than the part' => [fn () => gdiPart('x', 2 * GDI_MB, 3 * GDI_MB), 'fetch_failed'],
    'more than the part' => [fn () => gdiPart(str_repeat('x', 2 * GDI_MB + 1), 2 * GDI_MB, 5 * GDI_MB), 'fetch_failed'],
    'nothing' => [fn () => gdiPart('', 2 * GDI_MB, 2 * GDI_MB), 'fetch_failed'],
    'no word of which part' => [fn () => Http::response(str_repeat('x', GDI_MB), 206), 'fetch_failed'],
    'a whole that grew too heavy' => [fn () => gdiPart(str_repeat('x', 2 * GDI_MB), 2 * GDI_MB, 51 * GDI_MB), 'too_large'],
    'past the end' => [gdiRefusalLater(416), 'fetch_failed'],
    'a dead token' => [gdiRefusalLater(401), 'pick_expired'],
    'no right to download' => [gdiRefusalLater(403, 'cannotDownloadFile'), 'no_download'],
    'another 403' => [gdiRefusalLater(403), 'fetch_failed'],
    'a file that is gone' => [gdiRefusalLater(404), 'not_found'],
    'another host' => [fn () => Http::response('', 302, ['Location' => 'https://evil.example/x']), 'fetch_failed'],
    'no connection' => [fn () => throw new ConnectionException('timed out'), 'fetch_failed'],
]);

it('takes the whole file for its one part when Google sends it so', function (): void {
    gdiGoogle([['sides' => [4000, 3000], 'given' => fn () => Http::response(gdiPng('whole'))]]);
    $member = gdiMember();
    $answer = gdiPost($this, $member, 'picture', ['pick' => gdiPick($member, 1), 'index' => 0, 'part' => 0])->assertOk()->assertHeader('X-Picture-Size', (string) strlen(gdiPng('whole')));

    expect($answer->getContent())->toBe(gdiPng('whole'));
});

it('brings a large picture in as it is only when it is within the limit', function (string $size, bool $comes): void {
    $asked = gdiGoogle([['sides' => [4000, 3000], 'size' => $size]]);
    $member = gdiMember();
    $answer = gdiPost($this, $member, 'import', ['pick' => gdiPick($member, 1), 'index' => 0]);

    $comes ? $answer->assertOk() : $answer->assertUnprocessable()->assertJsonPath('reason', 'too_large');
    expect(count($asked))->toBe($comes ? 2 : 1)->and(gdiRows())->toBe($comes ? 1 : 0);
})->with(['within it' => [(string) (10 * GDI_MB), true], 'over it' => [(string) (10 * GDI_MB + 1), false]]);

it('still reads a ticket that says nothing of the sides of its files', function (): void {
    $asked = gdiGoogle([[], []]);
    $member = gdiMember();
    $code = gdiPick($member, 2);
    $old = fn (int $size, ?string $error): array => ['name' => 'cũ.png', 'size' => $size, 'mime' => 'image/png', 'error' => $error];
    gdiIn($member, fn (PickTickets $tickets, Request $request) => $tickets->describe($tickets->ofCode($request, $code), [$old(70, null), $old(20 * GDI_MB, 'too_large')]));

    gdiPost($this, $member, 'files', ['pick' => $code])->assertOk()->assertExactJson(['files' => [
        ['index' => 0, 'name' => 'cũ.png', 'size' => 70, 'mime' => 'image/png'], ['index' => 1, 'name' => 'cũ.png', 'size' => 20 * GDI_MB, 'mime' => 'image/png', 'error' => 'too_large'],
    ]]);
    gdiPost($this, $member, 'picture', ['pick' => $code, 'index' => 1, 'part' => 0])->assertUnprocessable()->assertJsonPath('reason', 'too_large');
    gdiPost($this, $member, 'import', ['pick' => $code, 'index' => 0])->assertOk();
    expect(count($asked))->toBe(1);
});

it('waits for a place with a part as with a file, and holds it only while it works', function (): void {
    $slots = app(ImportSlots::class);
    $held = null;
    $member = gdiMember();
    $asked = gdiGoogle([['sides' => [4000, 3000], 'given' => function () use ($slots, $member, &$held) {
        try {
            $slots->run(1, $member->id, fn (): bool => true);
        } catch (DriveFileRefusedException $e) {
            $held = $e->reason;
        }

        return gdiPart('x', 0, 1);
    }]]);
    $code = gdiPick($member, 1);
    $part = fn (): TestResponse => gdiPost($this, $member, 'picture', ['pick' => $code, 'index' => 0, 'part' => 0]);

    $slots->run(1, $member->id, $part)->assertTooManyRequests()->assertJsonPath('reason', 'busy')->assertHeader('Retry-After', '2');
    expect(count($asked))->toBe(0);
    $part()->assertOk();
    expect($held)->toBe('busy');
    $part()->assertOk();
});

it('lets a full pick of the heaviest pictures through its count', function (): void {
    gdiGoogle([['sides' => [4000, 3000]]]);
    $member = gdiMember();
    $code = gdiPick($member, 1);
    gdiPost($this, $member, 'files', ['pick' => $code])->assertOk();
    foreach (range(1, 20 * 7) as $ignored) {
        gdiPost($this, $member, 'picture', ['pick' => $code, 'index' => 0, 'part' => 1])->assertUnprocessable();
    }
});
