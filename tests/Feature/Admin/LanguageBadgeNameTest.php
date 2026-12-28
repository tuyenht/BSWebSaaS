<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Livewire\FloatingContactSettings;
use App\Modules\Cms\Models\Entry;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\SiteLocale as SiteLanguages;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteLocale;
use Livewire\Livewire;

/*
 * A hint that points at the badge beside a field names that badge in the very words it shows: the
 * language's short name in the admin's own language, never its code.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
});

function lnbMember(string $role, array $permissions): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, $role, $permissions));

    return $user->fresh() ?? $user;
}

function lnbSecondLanguage(): void
{
    SiteLocale::query()->updateOrCreate(['locale' => 'en'], ['is_default' => false, 'enabled' => true]);
    app(SiteLanguages::class)->forget();
}

/** The text of the first element carrying this title. */
function lnbBadge(string $html, string $title): ?string
{
    return preg_match('/title="'.preg_quote(e($title), '/').'"[^>]*>\s*([^<]*?)\s*</u', $html, $m) === 1 ? html_entity_decode($m[1], ENT_QUOTES) : null;
}

it('names the title badge in the source hint of the post editor', function (string $admin, string $name): void {
    app()->setLocale($admin);
    $member = lnbMember('editor', ['entries.view', 'entries.create', 'entries.edit.any']);

    app(Tenancy::class)->enter(1, function () use ($member, $name): void {
        lnbSecondLanguage();
        $post = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'meta' => []]);
        $post->translations()->create(['locale' => 'vi', 'title' => 'Bài', 'slug' => 'bai', 'status' => 'draft', 'body' => ['blocks' => []]]);

        $html = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $post->ulid])->html();

        expect(lnbBadge($html, __('admin.seo.locale_chip_title')))->toBe($name)
            ->and($html)->toContain(e(__('admin.lb.n_source', ['lang' => $name])));
    });
})->with([
    'a Vietnamese admin' => ['vi', 'Việt'],
    'an English admin' => ['en', 'Vietnamese'],
]);

it('names the label badge in the source hint of the floating contact screen', function (string $admin, string $name): void {
    app()->setLocale($admin);
    $member = lnbMember('site-admin', ['settings.manage']);

    app(Tenancy::class)->enter(1, function () use ($member, $name): void {
        lnbSecondLanguage();

        $html = Livewire::actingAs($member)->test(FloatingContactSettings::class)->html();

        expect(lnbBadge($html, __('admin.fc.lang_chip_title')))->toBe($name)
            ->and($html)->toContain(e(__('admin.fc.note_src', ['lang' => $name])));
    });
})->with([
    'a Vietnamese admin' => ['vi', 'Việt'],
    'an English admin' => ['en', 'Vietnamese'],
]);
