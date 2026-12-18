<?php

use App\Modules\Admin\Livewire\Forms\FormEditor;
use App\Modules\Admin\Support\MailNotifyTo;
use App\Modules\Forms\Actions\SaveForm;
use App\Modules\Forms\Exceptions\NotifyEmailRefused;
use App\Modules\Forms\Models\Form;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * On the free trial a form's lead notices go only to verified emails of the website's members (an
 * account holding a role on it), so the platform's shared mailbox never mails strangers for a website
 * anyone can open for free. SaveForm refuses any other address in the transaction that writes it, the
 * «Biểu mẫu» editor says so on the email field, and nothing is written. A paid website takes any
 * well-formed address, as before.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    deleteAllPlans();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    DB::connection('pgsql_admin')->table('site_modules')->insert([
        ['site_id' => 1, 'module_key' => 'contacts', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
        ['site_id' => 2, 'module_key' => 'contacts', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
    ]);
});

afterEach(function (): void {
    deleteAllPlans();
});

/** Website $site alone on a plan of its own: the free one (the trial) or a paid one. */
function nftPlan(int $site, bool $free): void
{
    $admin = DB::connection('pgsql_admin');
    $plan = (int) $admin->table('plans')->insertGetId([
        'key' => 'nft-'.strtolower((string) Str::ulid()), 'name' => $free ? 'Dùng thử' : 'Doanh nghiệp',
        'is_active' => true, 'is_free' => $free, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $admin->table('sites')->where('id', $site)->update(['plan_id' => $plan]);
}

/** An account with a role on website $site, its email verified or not. */
function nftMember(int $site, bool $verified = true): User
{
    $user = $verified ? User::factory()->create() : User::factory()->unverified()->create();
    app(Tenancy::class)->enter($site, fn () => grantRole($user, 'admin', ['forms.view', 'forms.manage']));

    return $user->fresh();
}

/** SaveForm on website $site: a new form sending its leads to $emails. */
function nftSave(int $site, array $emails): Form
{
    return app(Tenancy::class)->enter($site, fn (): Form => app(SaveForm::class)->handle(null, [
        'name' => 'Báo giá', 'success' => '', 'active' => true, 'emails' => $emails,
        'fields' => [['key' => 'name', 'type' => 'text', 'label' => 'Họ tên', 'required' => true, 'choices' => '', 'accept' => '', 'max_files' => 1]],
    ], 'vi'));
}

function nftForms(int $site): int
{
    return app(Tenancy::class)->enter($site, fn (): int => Form::query()->count());
}

it('takes only verified emails of the website\'s members on the free trial', function (): void {
    nftPlan(1, true);
    $member = nftMember(1);
    $unverified = nftMember(1, verified: false);
    $otherSite = nftMember(2);

    foreach (['khach.la@example.test', $unverified->email, $otherSite->email] as $refused) {
        expect(fn () => nftSave(1, [$member->email, $refused]))->toThrow(fn (NotifyEmailRefused $e) => expect($e->email)->toBe($refused));
    }
    expect(nftForms(1))->toBe(0);

    // the member's address, whatever its case
    $form = nftSave(1, [strtoupper($member->email)]);
    expect($form->notify_emails)->toBe([strtoupper($member->email)]);

    // an existing form cannot take a stranger either
    expect(fn () => app(Tenancy::class)->enter(1, fn () => app(SaveForm::class)->handle($form, [
        'name' => 'Báo giá', 'success' => '', 'active' => true, 'emails' => ['khach.la@example.test'],
        'fields' => [['key' => 'name', 'type' => 'text', 'label' => 'Họ tên', 'required' => true, 'choices' => '', 'accept' => '', 'max_files' => 1]],
    ], 'vi')))->toThrow(NotifyEmailRefused::class);
    expect(app(Tenancy::class)->enter(1, fn () => Form::query()->whereKey($form->id)->value('notify_emails')))->toBe([strtoupper($member->email)]);
});

it('takes any well-formed address on a paid plan, and on a website with no plan', function (): void {
    nftPlan(1, false);

    expect(nftSave(1, ['khach.la@example.test'])->notify_emails)->toBe(['khach.la@example.test'])
        ->and(nftSave(2, ['nguoi.khac@example.test'])->notify_emails)->toBe(['nguoi.khac@example.test']);
});

it('says so on the email field of the «Biểu mẫu» editor on the free trial', function (): void {
    nftPlan(1, true);
    $member = nftMember(1);
    // the Email screen's «Gửi thông báo tới», which a new form starts with
    app(Tenancy::class)->enter(1, fn () => app(MailNotifyTo::class)->put(['ban.cu@example.test']));

    app(Tenancy::class)->enter(1, function () use ($member): void {
        $page = Livewire::actingAs($member)->test(FormEditor::class, ['purpose' => 'quote'])
            ->assertSet('emails', ['ban.cu@example.test']);

        // a stranger typed in is refused at once…
        $page->set('newEmail', 'khach.la@example.test')->call('addEmail')
            ->assertSet('emails', ['ban.cu@example.test'])
            ->assertSee('khach.la@example.test chưa phải email đã xác minh của thành viên website');

        // …and the one the form started with is refused on save, on the same field, with nothing written
        $page->set('name', 'Báo giá mới')->call('save')->assertSee('ban.cu@example.test chưa phải email đã xác minh của thành viên website');
        expect(Form::query()->count())->toBe(0);

        // the member's own verified email is taken, and the form saves once the stranger is gone
        $page->set('newEmail', $member->email)->call('addEmail')->assertSet('emails', ['ban.cu@example.test', $member->email])
            ->call('removeEmail', 0)->call('save');
        expect(Form::query()->where('key', '!=', Form::SYSTEM_KEY)->pluck('notify_emails')->all())->toBe([[$member->email]]);
    });
});
