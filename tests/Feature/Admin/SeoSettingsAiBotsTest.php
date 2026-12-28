<?php

use App\Modules\Admin\Livewire\SeoSettings;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Theming\AiCrawlerCheck;
use Livewire\Livewire;

/*
 * «Cho công cụ AI đọc website» in «Google & mạng xã hội» (seo / config `ai_bots`, true by default):
 * saved with the other fields; while «Cho Google tìm thấy website» is off the switch shows off,
 * locked with the board's sentence, and the value chosen is kept; the AI check card says the
 * website turns AI tools away by choice. settings.manage-gated like every action of the page.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
});

afterEach(function (): void {
    Livewire::flushState();
});

function aiSwitchAdmin(array $permissions = ['settings.manage']): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'role-'.md5(implode(',', $permissions)), $permissions));

    return $user->fresh() ?? $user;
}

/** @return array<string, mixed>|null */
function aiSwitchStored(): ?array
{
    return app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->where('group_name', 'seo')->where('key', 'config')->first()?->value);
}

it('is on by default, reads on for an older setting without the key, and saves off', function (): void {
    $admin = aiSwitchAdmin();
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->create(['group_name' => 'seo', 'key' => 'config', 'value' => ['indexable' => true]]));

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        $page = Livewire::actingAs($admin)->test(SeoSettings::class)
            ->assertSee('Cho công cụ AI đọc website')
            ->assertSet('form.ai_bots', true);
        app(AiCrawlerCheck::class)->clearRunning(1);   // opening the page started a check; the card says «Đang kiểm» until it ends
        $page->call('toggleAiBots')
            ->assertSet('form.ai_bots', false)
            ->assertSee('1 thay đổi chưa lưu')
            // the AI check card follows the draft at once
            ->assertSee('Đang chặn theo ý bạn')
            ->assertSee('ChatGPT, Claude, Perplexity và Gemini không đọc được website. Google vẫn tìm thấy website bình thường.')
            ->call('save')->assertHasNoErrors();

        Livewire::actingAs($admin)->test(SeoSettings::class)->assertSet('form.ai_bots', false);
    });

    expect(aiSwitchStored())->toMatchArray(['indexable' => true, 'ai_bots' => false]);
});

it('locks the switch off while Google may not find the website, and keeps the value chosen', function (): void {
    $admin = aiSwitchAdmin();
    $lock = 'Đang tắt theo “Cho Google tìm thấy website”. Bật công tắc đó trước rồi mới bật được mục này.';

    app(Tenancy::class)->enter(1, function () use ($admin, $lock): void {
        $page = Livewire::actingAs($admin)->test(SeoSettings::class)
            ->assertDontSee($lock)
            ->call('toggleIndexable')->call('hideFromGoogle')
            ->assertSet('form.indexable', false)
            ->assertSee($lock, false)
            ->assertSeeHtml('aria-describedby="seo-ai_bots-lock"');
        expect($page->html())->toMatch('/role="switch" aria-checked="false" aria-labelledby="seo-ai_bots-l"/');

        // a press only says why again
        $page->call('toggleAiBots')
            ->assertSet('form.ai_bots', true)
            ->assertSet('toastTone', 'info')
            ->call('save')->assertHasNoErrors();
    });

    // hidden from Google, the AI tools' own choice stays as it was
    expect(aiSwitchStored())->toMatchArray(['indexable' => false, 'ai_bots' => true]);

    app(Tenancy::class)->enter(1, function () use ($admin, $lock): void {
        Livewire::actingAs($admin)->test(SeoSettings::class)
            ->assertSee($lock, false)
            ->call('toggleIndexable')
            ->assertSet('form.indexable', true)
            ->assertDontSee($lock, false)
            ->call('toggleAiBots')
            ->assertSet('form.ai_bots', false);
    });
});

it('refuses the switch to a member who does not run the settings', function (): void {
    $member = aiSwitchAdmin(['entries.view']);

    app(Tenancy::class)->enter(1, function () use ($member): void {
        Livewire::actingAs($member)->test(SeoSettings::class)->assertForbidden();
    });

    $this->actingAs($member)->get('http://a.test/admin/settings/seo')->assertForbidden();
    expect(aiSwitchStored())->toBeNull();
});

it('rejects a tampered value and puts the switch back on with «Khôi phục mặc định»', function (): void {
    $admin = aiSwitchAdmin();

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(SeoSettings::class)
            ->set('form.ai_bots', 'no')
            ->call('save')
            ->assertHasErrors('form.ai_bots');
    });
    expect(aiSwitchStored())->toBeNull();

    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->create(['group_name' => 'seo', 'key' => 'config', 'value' => ['titles' => ['vi' => 'Trang A'], 'ai_bots' => false]]));
    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(SeoSettings::class)
            ->assertSet('form.ai_bots', false)
            ->call('restoreDefaults')
            ->assertSet('form.ai_bots', true);
    });
    expect(aiSwitchStored())->toBe(['titles' => ['vi' => 'Trang A']]);
});
