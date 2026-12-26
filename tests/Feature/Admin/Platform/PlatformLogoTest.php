<?php

use App\Modules\Admin\Livewire\Platform\Settings\Branding;
use App\Modules\Admin\Support\PlatformBrandSettings;
use App\Modules\Admin\Support\PlatformLogo;
use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Support\MediaKey;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\PlatformBrand;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Http\Middleware\SetCurrentSite;
use Dom\HTMLDocument;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

/*
 * The platform's logo on the console's «Thương hiệu trắng»: a PNG within the limits, drawn again by the
 * server before it is stored, in force once saved, and drawn by every page that shows the platform's logo.
 * Without one, or when its address cannot be built, those pages draw the server's logo.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    plgClear();
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity cascade');
    config(['media.disk' => 'media-test', 'media.driver' => 'cloudflare', 'media.cloudflare.base' => 'https://files.test']);
    Storage::fake('media-test');
});

afterEach(function (): void {
    plgClear();
    Livewire::flushState();
});

function plgClear(): void
{
    DB::connection('pgsql_admin')->table('platform_settings')->where('group_name', PlatformBrand::GROUP)->delete();
}

function plgStaff(string $role = 'super_admin'): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh();
}

function plgOwner(): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'owner', PermissionRegistry::TENANT_PERMISSIONS));

    return $user->fresh();
}

function plgUrl(string $path): string
{
    return 'http://'.config('tenancy.platform_host').$path;
}

/** A PNG: see-through, half see-through and solid parts. */
function plgPng(int $width = 320, int $height = 100, int $red = 200): string
{
    $image = imagecreatetruecolor($width, $height);
    imagealphablending($image, false);
    imagesavealpha($image, true);
    imagefill($image, 0, 0, (int) imagecolorallocatealpha($image, 0, 0, 0, 127));
    imagefilledrectangle($image, intdiv($width, 4), 0, intdiv($width, 2), $height, (int) imagecolorallocatealpha($image, $red, 30, 40, 64));
    imagefilledrectangle($image, intdiv($width, 2) + 1, 0, $width, $height, (int) imagecolorallocatealpha($image, $red, 30, 40, 0));
    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
}

function plgChunk(string $type, string $data): string
{
    return pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
}

/** The chunk types of a PNG, in order; what stands after its end as `+n`. */
function plgChunks(string $png): array
{
    $types = [];
    for ($at = 8; $at < strlen($png);) {
        $length = unpack('N', $png, $at)[1];
        $types[] = $type = substr($png, $at + 4, 4);
        $at += 12 + $length;
        if ($type === 'IEND') {
            return $at === strlen($png) ? $types : [...$types, '+'.(strlen($png) - $at)];
        }
    }

    return $types;
}

function plgFile(string $bytes, string $name = 'logo.png'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, $bytes);
}

function plgPage(?User $user = null): Testable
{
    return Livewire::actingAs($user ?? plgStaff())->test(Branding::class);
}

function plgRow(): ?array
{
    $json = DB::connection('pgsql_admin')->table('platform_settings')->where('group_name', PlatformBrand::GROUP)->value('value');

    return is_string($json) ? json_decode($json, true) : null;
}

/** Puts a logo in force the way the page does, and gives its key. */
function plgInForce(?string $png = null): string
{
    $key = (string) PlatformLogo::store((string) PlatformLogo::redraw($png ?? plgPng()));
    app(PlatformBrandSettings::class)->save(['logo' => $key]);
    app()->forgetInstance(PlatformBrand::class);

    return $key;
}

function plgTemporary(): array
{
    return FileUploadConfiguration::storage()->allFiles((string) FileUploadConfiguration::path());
}

/** @return list<string> the addresses of a page's pictures of the given class */
function plgImages(string $html, string $css): array
{
    return array_map(fn ($img): string => (string) $img->getAttribute('src'), iterator_to_array(HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelectorAll($css)));
}

it('takes a PNG, shows it, and puts it in force once saved', function (): void {
    $staff = plgStaff();
    $page = plgPage($staff)->assertSee(__('admin.whitelabel.logo.pick'))->assertSee(__('admin.whitelabel.hint.logo'));
    $page->set('logoFile', plgFile(plgPng(), 'Bí mật.png'))->assertSet('logoError', '')
        ->assertSee(__('admin.whitelabel.logo.chosen'))->assertSee(__('admin.whitelabel.logo.will_show'))->assertSee('320 × 100 px')
        ->assertSeeHtml('<img src="data:image/png;base64,')->assertDontSee('Bí mật')->assertDispatched('branding-logo-focus');
    expect(plgRow())->toBeNull()->and(Storage::disk('media-test')->allFiles())->toBe([]);

    $page->call('save')->assertHasNoErrors()->assertSet('toast', __('admin.whitelabel.saved'))->assertSet('logoFile', null)
        ->assertSee(__('admin.whitelabel.logo.in_force'))->assertDontSee(__('admin.whitelabel.logo.will_show'));
    $key = plgRow()['logo'];
    $line = AuditLog::query()->where('action', 'platform.brand.look_changed')->sole();

    expect($key)->toMatch(PlatformBrand::LOGO_PATTERN)->toStartWith(MediaKey::SYSTEM_SEGMENT.'/')
        ->and(plgRow())->toBe(['logo' => $key])
        ->and(Storage::disk('media-test')->allFiles())->toBe([$key])
        ->and($line->actor_id)->toBe($staff->id)
        ->and($line->meta['changed'])->toEqual(['logo' => ['from' => '', 'to' => $key]])
        ->and(DB::connection('pgsql_admin')->table((new Media)->getTable())->where('storage_key', $key)->exists())->toBeFalse()
        ->and(plgTemporary())->toBe([]);
});

it('stores its own drawing only: nothing else of the file is in it, and see-through parts are kept', function (): void {
    $png = plgPng();
    $extra = substr($png, 0, 33).plgChunk('tEXt', "Comment\0a private note").plgChunk('pHYs', pack('NNC', 1234, 1234, 1)).substr($png, 33).'<?php trailing words';
    plgPage()->set('logoFile', plgFile($extra))->call('save')->assertSet('logoError', '');
    $key = plgRow()['logo'];
    $stored = Storage::disk('media-test')->get($key);
    $read = imagecreatefromstring($stored);
    $alpha = fn (int $x): array => array_slice(imagecolorsforindex($read, imagecolorat($read, $x, 50)), 0, 4);

    expect(array_values(array_unique(plgChunks($stored))))->toBe(['IHDR', 'pHYs', 'IDAT', 'IEND'])
        ->and($stored)->not->toContain('private note')->not->toContain('trailing')->not->toContain(pack('NNC', 1234, 1234, 1))
        ->and($stored)->toBe(PlatformLogo::redraw($png))
        ->and($key)->toBe('sys/logo-'.substr(hash('sha256', $stored), 0, 12).'.png')
        ->and([imagesx($read), imagesy($read)])->toBe([320, 100])
        ->and($alpha(10)['alpha'])->toBe(127)
        ->and($alpha(120))->toBe(['red' => 200, 'green' => 30, 'blue' => 40, 'alpha' => 64])
        ->and($alpha(300))->toBe(['red' => 200, 'green' => 30, 'blue' => 40, 'alpha' => 0]);
});

it('keeps the see-through colour of a palette picture and of one without an alpha channel', function (): void {
    $palette = imagecreate(100, 100);
    imagecolortransparent($palette, (int) imagecolorallocate($palette, 1, 2, 3));
    imagefilledrectangle($palette, 50, 0, 99, 99, (int) imagecolorallocate($palette, 250, 0, 0));
    ob_start();
    imagepng($palette);
    $indexed = (string) ob_get_clean();
    // 8-bit RGB, the colour 1 2 3 declared see-through
    $row = "\0".str_repeat("\1\2\3", 50).str_repeat("\xFA\0\0", 50);
    $rgb = "\x89PNG\r\n\x1A\n".plgChunk('IHDR', pack('NNCCCCC', 100, 100, 8, 2, 0, 0, 0)).plgChunk('tRNS', pack('nnn', 1, 2, 3))
        .plgChunk('IDAT', (string) gzcompress(str_repeat($row, 100))).plgChunk('IEND', '');

    foreach ([$indexed, $rgb] as $png) {
        $read = imagecreatefromstring((string) PlatformLogo::redraw($png));
        expect(imagecolorsforindex($read, imagecolorat($read, 10, 10))['alpha'])->toBe(127)
            ->and(imagecolorsforindex($read, imagecolorat($read, 90, 10)))->toBe(['red' => 250, 'green' => 0, 'blue' => 0, 'alpha' => 0]);
    }
});

it('gives the decoder the parts of the picture alone', function (): void {
    $png = plgPng();
    $extra = substr($png, 0, 33).plgChunk('iCCP', "profile\0\0".gzcompress('a colour profile'))
        .plgChunk('zTXt', "Comment\0\0".gzcompress(str_repeat('words ', 1000))).substr($png, 33, -12).plgChunk('iTXt', 'more words').substr($png, -12).'after the end';

    expect(array_values(array_unique(plgChunks((string) PlatformLogo::picture($extra)))))->toBe(['IHDR', 'IDAT', 'IEND'])
        ->and(PlatformLogo::redraw($extra))->toBe(PlatformLogo::redraw($png))
        // a list of parts that does not run on to its end mark
        ->and(PlatformLogo::picture(substr($png, 0, -12)))->toBeNull()
        ->and(PlatformLogo::picture(substr_replace($png, pack('N', 0xFFFFFFF0), 33, 4)))->toBeNull()
        ->and(PlatformLogo::redraw(substr($png, 0, -12)))->toBeNull();
});

it('stores a large picture no larger than pages need, in proportion, and a smaller one as it is', function (int $width, int $height, array $stored): void {
    $png = plgPng($width, $height);
    $drawn = (string) PlatformLogo::redraw($png);
    $read = imagecreatefromstring($drawn);

    expect(PlatformLogo::size($drawn))->toBe($stored)
        ->and(imagecolorsforindex($read, imagecolorat($read, 2, 2))['alpha'])->toBe(127)
        ->and(imagecolorsforindex($read, imagecolorat($read, $stored[0] - 2, 2)))->toBe(['red' => 200, 'green' => 30, 'blue' => 40, 'alpha' => 0]);
    // the person reads the size of the file they chose
    plgPage()->set('logoFile', plgFile($png))->assertSee($width.' × '.$height.' px');
})->with(['both sides' => [2000, 1000, [800, 400]], 'wide' => [2000, 80, [1280, 51]], 'tall' => [80, 1000, [32, 400]], 'at the box' => [1280, 400, [1280, 400]]]);

it('refuses a file that is not a PNG within the limits, in plain words, and stores nothing', function (Closure $bytes, string $message): void {
    $words = __('admin.whitelabel.logo.'.$message, ['min' => 80, 'max' => 1000, 'width' => 2000]);
    $page = plgPage()->set('logoFile', plgFile($bytes()))->assertSet('logoError', $words)->assertSee($words)
        ->assertSet('logoFile', null)->assertSet('logo', '')->assertSet('logoSample', '');
    $field = HTMLDocument::createFromString($page->html(), LIBXML_NOERROR)->getElementById('wl-logo');
    expect($field?->getAttribute('aria-invalid'))->toBe('true')->and($field?->getAttribute('aria-describedby'))->toBe('wl-logo-err wl-logo-d');
    // the other fields may still be saved, and the keyboard is back at the button
    expect(plgImages($page->assertDispatched('branding-logo-focus')->html(), '[data-sb-state][data-invalid="0"]'))->toHaveCount(1);

    $page->call('save');
    expect(plgRow())->toBeNull()->and(Storage::disk('media-test')->allFiles())->toBe([])->and(plgTemporary())->toBe([]);
})->with([
    'an SVG' => [fn (): string => '<svg xmlns="http://www.w3.org/2000/svg" width="200" height="100"></svg>', 'err_kind'],
    'a page' => [fn (): string => '<!doctype html><title>x</title>', 'err_kind'],
    'a GIF' => [fn (): string => "GIF89a\x01\x00\x01\x00\x80\x00\x00\x00\x00\x00\xFF\xFF\xFF,\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02D\x01\x00;", 'err_kind'],
    'a JPEG' => [function (): string {
        ob_start();
        imagejpeg(imagecreatetruecolor(200, 100));

        return (string) ob_get_clean();
    }, 'err_kind'],
    'an empty file' => [fn (): string => '', 'err_kind'],
    'a header alone' => [fn (): string => substr(plgPng(), 0, 33), 'err_kind'],
    'a damaged picture' => [fn (): string => substr(plgPng(), 0, 60).'xxxxxxxxxxxxxxxxxxxxxxxx', 'err_kind'],
    'one row too low' => [fn (): string => plgPng(200, 79), 'err_low'],
    'one row too high' => [fn (): string => plgPng(100, 1001), 'err_big'],
    'one column too wide' => [fn (): string => plgPng(2001, 100), 'err_big'],
    'a header that says far more than the file holds' => [fn (): string => substr_replace(plgPng(), pack('NN', 60000, 60000), 16, 8), 'err_big'],
    'one byte too heavy' => [fn (): string => str_pad(plgPng(), PlatformLogo::MAX_BYTES + 1, 'x'), 'err_weight'],
]);

it('takes a picture exactly at each limit', function (int $width, int $height, int $bytes): void {
    plgPage()->set('logoFile', plgFile(str_pad(plgPng($width, $height), $bytes, 'x')))->assertSet('logoError', '')->call('save');

    expect(plgRow())->toHaveKey('logo');
})->with(['lowest' => [100, 80, 0], 'highest' => [80, 1000, 0], 'widest' => [2000, 80, 0], 'heaviest' => [100, 100, PlatformLogo::MAX_BYTES]]);

it('keeps the refusal on the page until the next choice, and the earlier good choice with it', function (): void {
    $page = plgPage()->set('logoFile', plgFile(plgPng()));
    $first = $page->get('logo');
    $page->set('logoFile', plgFile('not a picture'));
    expect($page->get('logoError'))->not->toBe('')->and($page->get('logo'))->toBe($first)->and($page->get('logoFile'))->not->toBeNull();

    $page->set('form.color', 'plum');
    expect($page->get('logoError'))->not->toBe('');
    $page->set('logoFile', plgFile(plgPng(red: 10)))->assertSet('logoError', '');
    expect($page->get('logo'))->not->toBe($first)->and(plgTemporary())->toHaveCount(2); // the file and its note
    $page->call('save');
    expect(plgRow())->toHaveKeys(['logo', 'color']);
});

it('leads «Lưu» to the wrong name that holds the save back, not to a refused picture beside it', function (): void {
    $page = plgPage()->set('form.built_by_name', str_repeat('x', 500))->call('save')->set('logoFile', plgFile('not a picture'));
    $html = HTMLDocument::createFromString($page->html(), LIBXML_NOERROR);
    $handler = (string) $html->querySelector('[data-set-form]')?->getAttribute('x-on:branding-first-error.window');

    expect(preg_match("/const bad = \\\$el\.querySelector\('([^']+)'\) \?\? /", $handler, $first))->toBe(1)
        ->and($html->querySelectorAll('[aria-invalid=true]')->length)->toBe(2)
        ->and($html->querySelector($first[1])?->getAttribute('type'))->not->toBe('file')
        ->and(plgImages($page->html(), '[data-sb-state][data-invalid="1"]'))->toHaveCount(1);
});

it('says so when the upload did not arrive', function (): void {
    $page = plgPage();
    $page->call('_uploadErrored', 'logoFile', json_encode(['errors' => ['files.0' => ['too big']]]), false)
        ->assertSet('logoError', __('admin.whitelabel.logo.err_weight'));
    $page->call('_uploadErrored', 'logoFile', null, false)->assertSet('logoError', __('admin.whitelabel.logo.err_upload'))->assertDispatched('branding-logo-focus');
});

it('drops the choice with «Bỏ thay đổi», and goes back to the server\'s logo with «Gỡ ảnh» once saved', function (): void {
    $key = plgInForce();
    $page = plgPage()->assertSet('logo', $key)->set('logoFile', plgFile(plgPng(red: 9)))->call('resetChanges')
        ->assertSet('logo', $key)->assertSet('logoFile', null)->assertSet('logoSample', '')
        ->assertSeeHtml('<img src="https://files.test/'.$key.'?w=640"');
    expect(plgTemporary())->toBe([]);

    $page->call('removeLogo')->assertSet('logo', '')->assertSee(__('admin.whitelabel.logo.will_go'))->assertSee(__('admin.whitelabel.logo.pick'));
    expect(plgRow())->toBe(['logo' => $key]);
    $page->call('resetChanges')->assertSet('logo', $key)->call('removeLogo')->call('save')->assertSet('logo', '');

    expect(plgRow())->toBe([])
        ->and(AuditLog::query()->where('action', 'platform.brand.look_changed')->latest('id')->firstOrFail()->meta['changed'])->toEqual(['logo' => ['from' => $key, 'to' => '']])
        // pages already open still show the earlier one
        ->and(Storage::disk('media-test')->allFiles())->toBe([$key]);
});

it('saves nothing at all when storage does not take the picture', function (Closure $disk): void {
    Exceptions::fake();
    $page = plgPage()->set('logoFile', plgFile(plgPng()))->set('form.color', 'plum');
    $broken = $disk();
    $real = Storage::getFacadeRoot();
    Storage::partialMock()->shouldReceive('disk')->andReturnUsing(fn (?string $name = null): Filesystem => $name === 'media-test' ? $broken : $real->disk($name));
    $page->call('save')->assertSet('logoError', __('admin.whitelabel.logo.err_store'))
        ->assertSet('toast', __('admin.whitelabel.logo.not_saved'))->assertSet('toastTone', 'error')->assertDispatched('branding-first-error');

    expect(plgRow())->toBeNull()->and(AuditLog::query()->count())->toBe(0)
        // the choice is still there for another try
        ->and($page->get('logoFile'))->not->toBeNull()->and($page->get('form.color'))->toBe('plum')
        // and «Lưu» sends it again
        ->and(plgImages($page->html(), '[data-sb-state][data-invalid="0"]'))->toHaveCount(1);
})->with([
    'it says no' => [fn () => Mockery::mock(Filesystem::class)->shouldReceive('put')->andReturn(false)->getMock()],
    'it fails' => [fn () => Mockery::mock(Filesystem::class)->shouldReceive('put')->andThrow(new RuntimeException('storage is away'))->getMock()],
]);

it('asks for the picture again when the chosen file is gone, or is not the one shown', function (Closure $change): void {
    $page = plgPage()->set('logoFile', plgFile(plgPng()));
    $change((string) FileUploadConfiguration::path($page->get('logoFile')->getFilename()));
    $page->call('save')->assertSet('logoError', __('admin.whitelabel.logo.err_gone'))->assertSet('logo', '')->assertSet('logoFile', null);

    expect(plgRow())->toBeNull()->and(Storage::disk('media-test')->allFiles())->toBe([]);
})->with([
    'gone' => [fn (string $path) => FileUploadConfiguration::storage()->delete($path)],
    'another picture' => [fn (string $path) => FileUploadConfiguration::storage()->put($path, plgPng(red: 3))],
]);

it('lets the browser name no stored file', function (string $field): void {
    expect(fn () => plgPage()->set($field, 'sys/logo-0123456789ab.png'))->toThrow(CannotUpdateLockedPropertyException::class);
})->with(['logo', 'logoInForce', 'logoSample', 'logoMeta', 'logoError']);

it('never keeps a value that is not the key of an uploaded logo, and draws the server\'s logo for one found there', function (string $value): void {
    plgPage()->set('form.logo', $value)->call('save');
    app(PlatformBrandSettings::class)->save(['logo' => $value]);
    expect(plgRow())->toBeNull();

    app(PlatformSettings::class)->put(PlatformBrand::GROUP, PlatformBrand::KEY, ['logo' => $value]);
    app()->forgetInstance(PlatformBrand::class);
    expect(PlatformLogo::url())->toBeNull();
    plgPage()->assertSet('logo', '');
})->with(['sys/logo-0123456789ab.svg', 'sys/../logo-0123456789ab.png', 'abc123/logo-0123456789ab.png', "sys/logo-0123456789ab.png\n", 'https://other.test/x.png', 'javascript:alert(1)']);

it('builds the pattern of the key from the platform\'s own folder', function (): void {
    expect(PlatformLogo::key('x'))->toMatch(PlatformBrand::LOGO_PATTERN)
        ->and(MediaKey::isReservedFirstSegment(explode('/', PlatformLogo::key('x'))[0]))->toBeTrue();
});

it('draws the uploaded logo on every page that shows the platform\'s', function (): void {
    $address = 'https://files.test/'.plgInForce().'?w=640';
    config(['signup.enabled' => true, 'signup.store' => null]);

    foreach ([route('platform.login'), 'http://a.test/admin/login', plgUrl('/')] as $signIn) {
        expect(plgImages((string) $this->get($signIn)->assertOk()->getContent(), '.auth-logo.auth-logo--own'))->toBe([$address]);
    }
    expect(plgImages((string) $this->get('https://signup.test/dang-ky')->assertOk()->getContent(), '.su-hd img'))->toBe([$address]);
    foreach (['http://a.test/admin' => plgOwner(), plgUrl('/tenants') => plgStaff()] as $url => $user) {
        $html = (string) $this->actingAs($user)->get($url)->assertOk()->getContent();
        expect(array_values(array_unique(plgImages($html, '.brand-logo, .nvb-logo'))))->toBe([$address])
            ->and(plgImages($html, '.admin-sidebar .brand-logo--light.brand-logo--tile'))->not->toBe([])
            ->and(plgImages($html, '.brand-logo--dark.brand-logo--tile, .brand-logo--topbar-dark.brand-logo--tile'))->toBe([]);
    }
});

it('asks the one address in every file that draws the server\'s logo', function (): void {
    $drawn = [];
    foreach (File::allFiles(app_path()) as $file) {
        $source = $file->getContents();
        if (preg_match('~assets/images/logo-|admin\.brand\.logo\b~', $source) === 1) {
            $drawn[$file->getFilename()] = str_contains($source, 'PlatformLogo::url()');
        }
    }
    ksort($drawn);

    expect($drawn)->toBe(['PricePage.php' => true, 'auth-logo.blade.php' => true, 'brand-logo.blade.php' => true, 'page.blade.php' => true]);
    foreach (['Mcp/resources/views/layout.blade.php', 'Admin/resources/views/layouts/auth.blade.php', 'Admin/resources/views/platform-intro.blade.php'] as $page) {
        expect(file_get_contents(app_path('Modules/'.$page)))->toContain("@include('admin::partials.auth-logo')");
    }
});

it('draws the server\'s logo without an uploaded one, or when its address cannot be built, and the initials without either', function (): void {
    expect(plgImages((string) $this->get(route('platform.login'))->getContent(), '.auth-logo'))->toBe([asset('assets/images/logo-light.png')]);

    plgInForce();
    config(['media.cloudflare.base' => '']);
    expect(PlatformLogo::url())->toBeNull()
        ->and(plgImages((string) $this->get(route('platform.login'))->getContent(), '.auth-logo'))->toBe([asset('assets/images/logo-light.png')])
        ->and(plgImages(Blade::render('<x-bs-admin::brand-logo />'), '.brand-logo--light'))->toBe([asset(config('admin.brand.logo.light'))]);

    config(['admin.brand.logo' => ['dark' => '', 'light' => '', 'sm' => '']]);
    expect(Blade::render('<x-bs-admin::brand-logo />'))->not->toContain('<img')->toContain('sidebar-label');
});

it('draws the last known logo on the maintenance and database-fault pages, asking the database nothing', function (string $fault): void {
    config(['app.debug' => false]);
    Exceptions::fake();
    $address = 'https://files.test/'.plgInForce().'?w=640';
    warmPlatformBrand();
    $this->travel(PlatformBrand::FRESH + 60)->seconds();
    Route::middleware(['web', SetCurrentSite::class])->get('admin/_fault/'.$fault, fn () => $fault === 'down' ? abort(503)
        : throw new QueryException('pgsql', 'select 1', [], new PDOException('SQLSTATE[08006] could not connect to server')));
    $reads = 0;
    DB::listen(function (QueryExecuted $q) use (&$reads): void {
        $reads += (int) (str_contains($q->sql, 'platform_settings') && in_array(PlatformBrand::GROUP, $q->bindings, true));
    });

    $html = (string) $this->get('http://a.test/admin/_fault/'.$fault)->assertStatus($fault === 'down' ? 503 : 500)->getContent();
    expect(plgImages($html, '.te-logo img'))->toBe([$address, $address])->and($reads)->toBe(0);
})->with(['down', 'database']);

it('asks storage nothing to draw a page', function (): void {
    plgInForce();
    $staff = plgStaff();
    $real = Storage::getFacadeRoot();
    Storage::partialMock()->shouldReceive('disk')->andReturnUsing(fn (?string $name = null): Filesystem => $name === 'media-test' ? throw new LogicException('storage was asked') : $real->disk($name));

    $this->get(route('platform.login'))->assertOk();
    $this->actingAs($staff)->get(plgUrl('/settings/branding'))->assertOk()->assertSee('https://files.test/sys/logo-', false);
});

it('takes one file, for the logo only, from a super_admin only, in every step', function (?string $role): void {
    $steps = ['_startUpload' => ['logoFile', [], false], '_finishUpload' => ['logoFile', ['x:y'], false], '_uploadErrored' => ['logoFile', null, false],
        '_removeUpload' => ['logoFile', 'x'], 'updatedLogoFile' => [], 'removeLogo' => []];
    $forbidden = fn (Closure $call) => expect($call)->toThrow(fn (HttpException $e) => expect($e->getStatusCode())->toBe(403));
    foreach ($steps as $method => $arguments) {
        $screen = plgPage()->instance();
        if ($arguments !== []) {
            $forbidden(fn () => $screen->{$method}(...['form', ...array_slice($arguments, 1)]));
        }
        if (count($arguments) === 3) {
            $forbidden(fn () => $screen->{$method}(...[...array_slice($arguments, 0, 2), true]));
        }
        $this->actingAs($role === null ? plgOwner() : plgStaff($role));
        app(PlatformAccess::class)->forgetMemo();
        $forbidden(fn () => $screen->{$method}(...$arguments));
    }
    expect(plgRow())->toBeNull();
})->with(['support' => ['support'], 'a website owner' => [null]]);

it('refuses a reference to an uploaded file it did not sign', function (): void {
    plgPage()->call('_finishUpload', 'logoFile', ['00000000:other.png'], false)->assertForbidden();
});

it('refuses an upload that names no file, or more than one', function (Closure $files): void {
    // the references are signed ones, so that only their shape is refused
    plgPage()->call('_finishUpload', 'logoFile', $files(TemporaryUploadedFile::signPath('a.png')), false)->assertForbidden();
})->with([
    'none' => [fn (string $signed): array => []], 'nothing' => [fn (string $signed): mixed => null],
    'two' => [fn (string $signed): array => [$signed, $signed]], 'not a list' => [fn (string $signed): string => $signed],
    'under another key' => [fn (string $signed): array => ['x' => $signed]], 'no text' => [fn (string $signed): array => [null]],
    'a list inside' => [fn (string $signed): array => [[$signed]]],
]);

it('gives the page the upload address without drawing the page again', function (): void {
    $page = plgPage()->call('_startUpload', 'logoFile', [['name' => 'a.png', 'size' => 10, 'type' => 'image/png']], false);

    $page->assertDispatched('upload:generatedSignedUrl', name: 'logoFile');
    expect($page->effects)->not->toHaveKey('html');
});

it('takes the file at the console\'s upload address, at most 1 MB, and gives no uploaded file an address', function (): void {
    FileUploadConfiguration::storage();
    $url = plgUrl(URL::temporarySignedRoute('livewire.upload-file', now()->addMinutes(5), [], false));
    $send = fn (int $bytes) => $this->actingAs(plgStaff())->withHeader('Accept', 'application/json')
        ->post($url, ['files' => [plgFile(str_pad(plgPng(), $bytes, 'x'))]]);

    $send(PlatformLogo::MAX_BYTES)->assertOk()->assertJsonCount(1, 'paths');
    $send(PlatformLogo::MAX_BYTES + 1)->assertStatus(422);
    $file = plgPage()->set('logoFile', plgFile(plgPng()))->get('logoFile');
    expect($file->isPreviewable())->toBeFalse();
});

it('speaks the four languages', function (string $locale): void {
    app()->setLocale($locale);
    foreach (['f.logo', 'hint.logo', ...array_map(fn (string $k): string => 'logo.'.$k, ['pick', 'in_force', 'chosen', 'reading', 'will_show', 'will_go', 'err_kind',
        'err_weight', 'err_low', 'err_big', 'err_upload', 'err_gone', 'err_store', 'not_saved'])] as $key) {
        expect(__('admin.whitelabel.'.$key))->not->toBe('admin.whitelabel.'.$key);
    }
    plgPage()->assertSee(__('admin.whitelabel.f.logo'))->assertSee(__('admin.whitelabel.logo.pick'))
        ->set('logoFile', plgFile(plgPng(100, 70)))->assertSee(__('admin.whitelabel.logo.err_low', ['min' => 80, 'max' => 1000]));
})->with(['vi', 'en', 'ja', 'zh']);
