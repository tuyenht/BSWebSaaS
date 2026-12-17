<?php

use App\Modules\Admin\Livewire\FloatingContactSettings;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Chrome\FloatingContact;
use Livewire\Livewire;

/*
 * The "Nút liên hệ nổi" screen's «Chi tiết kỹ thuật · cho người chạy quảng cáo» block and its switch
 * «Gửi sự kiện tới công cụ đo lường»: the switch saves `track` through the screen's one save, and the
 * storefront widget carries that flag (the page prints no tap data when it is off).
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
});

function fctAdmin(): User
{
    $admin = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($admin, 'site-admin', ['settings.manage']));

    return $admin->fresh();
}

/** @return array<string, mixed>|null */
function fctStored(): ?array
{
    return app(Tenancy::class)->enter(1, fn () => SiteSetting::query()
        ->where('group_name', 'storefront')->where('key', 'floating_contact')->first()?->value);
}

function fctSeed(bool $track): void
{
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->create(['group_name' => 'storefront', 'key' => 'floating_contact', 'value' => [
        'enabled' => true, 'theme' => 'horizontal', 'layout' => 'combo', 'track' => $track,
        'channels' => [['key' => 'phone', 'on' => true, 'value' => '0912345678']],
    ]]));
}

it('shows the technical details block with the event, the fields sent and the switch', function (): void {
    $admin = fctAdmin();
    fctSeed(true);

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(FloatingContactSettings::class)
            ->assertSee('Chi tiết kỹ thuật')->assertSee('cho người chạy quảng cáo')
            ->assertSee('contact_click')->assertSee('page_path')
            ->assertSee('Gửi sự kiện tới công cụ đo lường')
            ->assertSeeHtml('wire:click="toggleTrack"')
            ->assertSeeHtml('aria-checked="true"');
    });
});

it('saves the switch: off then on again', function (): void {
    $admin = fctAdmin();
    fctSeed(true);

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($admin)->test(FloatingContactSettings::class)
        ->call('toggleTrack')->assertSet('track', false)->call('save')->assertHasNoErrors());
    expect(fctStored()['track'])->toBeFalse();

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($admin)->test(FloatingContactSettings::class)
        ->assertSet('track', false)->call('toggleTrack')->assertSet('track', true)->call('save')->assertHasNoErrors());
    expect(fctStored()['track'])->toBeTrue();
});

it('refuses the screen to a member without the settings permission', function (): void {
    $member = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($member, 'plain-member', ['entries.view']));
    fctSeed(true);

    app(Tenancy::class)->enter(1, function () use ($member): void {
        Livewire::actingAs($member->fresh())->test(FloatingContactSettings::class)->assertForbidden();
    });
    expect(fctStored()['track'])->toBeTrue();
});

it('hands the saved flag to the storefront widget, which prints no tap data when it is off', function (): void {
    $channels = [['key' => 'phone', 'on' => true, 'value' => '0912345678']];
    $on = FloatingContact::widget(['enabled' => true, 'layout' => 'combo', 'track' => true, 'channels' => $channels], 'vi');
    $off = FloatingContact::widget(['enabled' => true, 'layout' => 'combo', 'track' => false, 'channels' => $channels], 'vi');

    expect($on['track'] ?? null)->toBeTrue()->and($off['track'] ?? null)->toBeFalse();
});
