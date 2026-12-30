<?php

use App\Modules\Admin\Support\UpgradeInvitation;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
use Illuminate\Support\Facades\DB;

/*
 * «Biểu mẫu» and «Khách liên hệ» on a website whose plan has no contacts module (boards 15 and 16,
 * the locked card). The plan check is the screens' own; the card only changes its words: with the
 * platform's upgrade invitation on, «… chưa có trong gói của website» and «Xem gói nâng cấp»; off,
 * the neutral «Chưa bật cho website này» and «Liên hệ hỗ trợ».
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    DB::connection('pgsql_admin')->table('site_modules')->where('site_id', 1)->delete();
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['site_type_id' => null]);
    app()->forgetInstance(Entitlement::class);
    config(['support.mailbox' => 'hotro@example.test']);
    $this->manager = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($this->manager, 'admin', ['forms.view', 'forms.manage', 'billing.manage', 'settings.manage']));
    app(TeamContext::class)->forget();
});

afterEach(function (): void {
    app(UpgradeInvitation::class)->set(false);
});

/** The plan card of $html: the card, the block inside it, its heading, its line and its buttons' words and links. */
function formsPlanCard(string $html): array
{
    $dom = new DOMDocument;
    @$dom->loadHTML('<?xml encoding="utf-8"?>'.$html, LIBXML_NOERROR);
    $xp = new DOMXPath($dom);
    $card = $xp->query('//*[@data-state="plan"]')?->item(0);
    expect($card)->toBeInstanceOf(DOMElement::class, 'no plan card');
    /** @var DOMElement $card */
    $inner = $xp->query('./div/div', $card)?->item(0);
    expect($inner)->toBeInstanceOf(DOMElement::class);
    /** @var DOMElement $inner */
    $links = [];
    foreach ($xp->query('.//a', $inner) ?: [] as $a) {
        /** @var DOMElement $a */
        $links[] = ['text' => trim(preg_replace('/\s+/', ' ', $a->textContent) ?? ''), 'href' => $a->getAttribute('href'), 'class' => $a->getAttribute('class'), 'navigate' => $a->hasAttribute('wire:navigate')];
    }

    return [
        'upsell' => $card->getAttribute('data-upsell'),
        'inner' => preg_split('/\s+/', trim($inner->getAttribute('class'))) ?: [],
        'h2' => trim($xp->query('.//h2', $inner)?->item(0)?->textContent ?? ''),
        'p' => trim($xp->query('.//p', $inner)?->item(0)?->textContent ?? ''),
        'links' => $links,
    ];
}

it('says «… chưa có trong gói của website» with «Xem gói nâng cấp» when the platform invites upgrades', function (string $path, string $title, string $text): void {
    app(UpgradeInvitation::class)->set(true);

    $card = formsPlanCard($this->actingAs($this->manager->fresh())->withSession(['locale' => 'vi'])->get('http://a.test'.$path)->assertOk()->getContent());

    expect($card['upsell'])->toBe('1')
        ->and($card['h2'])->toBe($title)
        ->and($card['p'])->toBe($text)
        // one main button, to the plans
        ->and($card['links'])->toHaveCount(1)
        ->and($card['links'][0]['text'])->toBe('Xem gói nâng cấp')
        ->and($card['links'][0]['href'])->toBe('http://a.test/admin/settings/plan-usage#pu-plans')
        ->and($card['links'][0]['class'])->toContain('bg-admin-primary')
        ->and($card['links'][0]['navigate'])->toBeTrue()
        // the board's state block: left-aligned, not a centred card
        ->and($card['inner'])->toContain('items-start')->toContain('max-w-160')->not->toContain('text-center');
})->with([
    'Biểu mẫu' => ['/admin/form-builder', 'Biểu mẫu chưa có trong gói của website', 'Nâng gói để tạo biểu mẫu báo giá, đặt hẹn và nhận yêu cầu của khách ngay trong trang quản trị.'],
    'Khách liên hệ' => ['/admin/forms', 'Khách liên hệ chưa có trong gói của website', 'Nâng gói để nhận yêu cầu từ biểu mẫu trên website, gọi lại khách chỉ với một chạm và nhận thư báo khi có khách mới.'],
]);

it('sends who handles the payments but not the settings to the support mailbox from the locked card', function (string $path): void {
    app(UpgradeInvitation::class)->set(true);
    $payer = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($payer, 'payer', ['forms.view', 'forms.manage', 'billing.manage']));
    app(TeamContext::class)->forget();

    $card = formsPlanCard($this->actingAs($payer->fresh())->withSession(['locale' => 'vi'])->get('http://a.test'.$path)->assertOk()->getContent());

    expect($card['links'])->toHaveCount(1)
        ->and($card['links'][0]['text'])->toBe('Liên hệ hỗ trợ')
        ->and($card['links'][0]['href'])->toBe('mailto:hotro@example.test')
        ->and($card['links'][0]['navigate'])->toBeFalse();
})->with(['Biểu mẫu' => ['/admin/form-builder'], 'Khách liên hệ' => ['/admin/forms']]);

it('keeps the neutral «Chưa bật cho website này» with «Liên hệ hỗ trợ» while the invitation is off', function (string $path, string $text): void {
    app(UpgradeInvitation::class)->set(false);

    $card = formsPlanCard($this->actingAs($this->manager->fresh())->withSession(['locale' => 'vi'])->get('http://a.test'.$path)->assertOk()->getContent());

    expect($card['upsell'])->toBe('0')
        ->and($card['h2'])->toBe('Chưa bật cho website này')
        ->and($card['p'])->toBe($text)
        ->and($card['links'])->toHaveCount(1)
        ->and($card['links'][0]['text'])->toBe('Liên hệ hỗ trợ')
        ->and($card['links'][0]['href'])->toBe('mailto:hotro@example.test')
        // a mailto link is left to the browser: Livewire must not try to navigate to it
        ->and($card['links'][0]['navigate'])->toBeFalse()
        ->and($card['inner'])->toContain('items-start')->not->toContain('text-center');
})->with([
    'Biểu mẫu' => ['/admin/form-builder', 'Mục Biểu mẫu chưa được bật. Liên hệ bộ phận hỗ trợ nếu bạn cần dùng.'],
    'Khách liên hệ' => ['/admin/forms', 'Mục Khách liên hệ chưa được bật. Liên hệ bộ phận hỗ trợ nếu bạn cần dùng.'],
]);

it('lets the plan alone decide: with the contacts module on, no plan card whatever the invitation says', function (string $path): void {
    app(UpgradeInvitation::class)->set(true);
    DB::connection('pgsql_admin')->table('site_modules')->insert(['site_id' => 1, 'module_key' => 'contacts', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    app()->forgetInstance(Entitlement::class);

    $this->actingAs($this->manager->fresh())->get('http://a.test'.$path)->assertOk()
        ->assertDontSee('data-state="plan"', false)
        ->assertDontSee(__('leads.plan_up_title'))->assertDontSee(__('form_builder.plan_up_title'));
})->with(['/admin/form-builder', '/admin/forms']);
