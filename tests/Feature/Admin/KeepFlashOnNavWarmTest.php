<?php

use App\Modules\Admin\Http\Middleware\KeepFlashOnNavWarm;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Route;

/*
 * A side-menu warm-up (X-Bs-Nav-Warm: 1, resources/js/admin-nav-warm.js) is a GET whose answer may never
 * be used. A message flashed for the next page must survive it: the warm-up keeps the message for the
 * next request and marks its own answer «skip» (the browser drops it), so the page the user opens shows
 * the message once. Without a flashed message, and for every other request, nothing changes.
 */

beforeEach(function (): void {
    // what the page shows of the flashed message
    Route::middleware(['web', KeepFlashOnNavWarm::class])->get('/_test/flash-probe', fn () => (string) session('status', 'none'));
});

/** @return array<string, string> the header the warm-up sends */
function navWarmHeaders(): array
{
    return ['X-Bs-Nav-Warm' => '1'];
}

// the request that flashed has ended: Laravel keeps the message for exactly one more request
function flashForNextRequest(string $message): void
{
    session()->flash('status', $message);
    session()->ageFlashData();
}

it('keeps a flashed message through a warm-up and marks the warm answer skip', function (): void {
    flashForNextRequest('Đã lưu');

    $this->get('/_test/flash-probe', navWarmHeaders())->assertOk()->assertHeader('X-Bs-Nav-Warm', 'skip');
    $this->get('/_test/flash-probe')->assertOk()->assertSeeText('Đã lưu')->assertHeaderMissing('X-Bs-Nav-Warm');
    $this->get('/_test/flash-probe')->assertOk()->assertSeeText('none');
});

it('leaves a warm-up with nothing flashed unchanged', function (): void {
    $this->get('/_test/flash-probe', navWarmHeaders())->assertOk()->assertSeeText('none')->assertHeaderMissing('X-Bs-Nav-Warm');

    expect(session()->get('_flash.new'))->toBe([])
        ->and(session()->get('_flash.old'))->toBe([]);
});

it('lets a normal request use up a flashed message as before', function (): void {
    flashForNextRequest('Đã lưu');

    $this->get('/_test/flash-probe')->assertOk()->assertSeeText('Đã lưu')->assertHeaderMissing('X-Bs-Nav-Warm');
    $this->get('/_test/flash-probe')->assertOk()->assertSeeText('none');
});

it('ignores the header on a write', function (): void {
    Route::middleware(['web', KeepFlashOnNavWarm::class])->post('/_test/flash-probe', fn () => (string) session('status', 'none'));
    flashForNextRequest('Đã lưu');

    $this->withoutMiddleware(ValidateCsrfToken::class)
        ->post('/_test/flash-probe', [], navWarmHeaders())->assertOk()->assertHeaderMissing('X-Bs-Nav-Warm');
    $this->get('/_test/flash-probe')->assertOk()->assertSeeText('none');
});

it('runs on the website admin and on the console', function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();

    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'editor', ['entries.view']));
    flashForNextRequest('Đã lưu');
    $this->actingAs($user->fresh())->get('http://a.test/admin/content', navWarmHeaders())->assertOk()->assertHeader('X-Bs-Nav-Warm', 'skip');

    $operator = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $operator->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();
    flashForNextRequest('Đã lưu');
    $this->actingAs($operator->fresh())->get('http://'.config('tenancy.platform_host').'/sites', navWarmHeaders())->assertOk()->assertHeader('X-Bs-Nav-Warm', 'skip');
});
