<?php

use App\Modules\Admin\Livewire\Users\Index;
use App\Modules\Admin\Support\FirstHints;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * The members screen's "your role" note (design board 22-thanh-vien): its «Đã hiểu» is a quiet text
 * link in the accent colour (no border, no fill), underlined when the list is narrower than 37.5rem (600px),
 * and it ends the note's row (on its own line, at the right, when the sentence wraps). The shared
 * «Đã hiểu» keeps its outlined look everywhere else unless a page asks for the link.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    enableMembers();
    DB::connection('pgsql_admin')->statement('truncate users restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
});

/** Classes of the first element matching $xpath in $html, as a list. */
function youHintClasses(string $html, string $xpath): array
{
    $dom = new DOMDocument;
    @$dom->loadHTML('<?xml encoding="utf-8"?>'.$html, LIBXML_NOERROR);
    $node = (new DOMXPath($dom))->query($xpath)?->item(0);
    expect($node)->toBeInstanceOf(DOMElement::class, 'nothing matches '.$xpath);

    /** @var DOMElement $node */
    return preg_split('/\s+/', trim($node->getAttribute('class'))) ?: [];
}

it('draws «Đã hiểu» in the members note as a text link at the end of the row', function (): void {
    $tpl = PermissionRegistry::tenantRoleTemplates('corporate')['owner'];
    $owner = User::factory()->create();
    app(Tenancy::class)->enter(1, function () use ($tpl, $owner): void {
        $role = Role::findOrCreate('owner', PermissionRegistry::GUARD);
        $role->forceFill(['level' => $tpl['level'], 'is_system' => true])->save();
        $role->syncPermissions($tpl['permissions'] === '*' ? PermissionRegistry::TENANT_PERMISSIONS : $tpl['permissions']);
        $owner->assignRole($role);
    });

    $html = app(Tenancy::class)->enter(1, fn (): string => Livewire::actingAs($owner->fresh())->test(Index::class)->html());

    $key = FirstHints::MEMBERS_YOU;
    // The note holds the sentence, then the wrapper with the one button.
    $button = youHintClasses($html, "//div[@role='note']/span/button[@data-hint-ok='{$key}']");
    $wrapper = youHintClasses($html, "//div[@role='note']/span[button[@data-hint-ok='{$key}']]");

    expect($wrapper)->toContain('ms-auto')
        ->and($button)->toContain('text-primary-text', 'bg-transparent', 'hover:bg-primary-soft', '@max-[37.5rem]:underline', 'text-small', 'min-h-control-row', 'hit-area')
        ->and($button)->not->toContain('border', 'border-secondary-text', 'text-secondary-text', 'hover:bg-secondary');
});

it('keeps the outlined «Đã hiểu» for pages that do not ask for the link', function (): void {
    $html = Blade::render('<x-bs-admin::hint-ok key="lang-src" />');

    $button = youHintClasses($html, "//span/button[@data-hint-ok='lang-src']");

    expect($button)->toContain('border', 'border-secondary-text', 'bg-surface', 'text-secondary-text', 'hover:bg-secondary')
        ->and($button)->not->toContain('@max-[37.5rem]:underline');
});
