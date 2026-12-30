<?php

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\DB;
use Tests\Tools\AdminPreview\Preview;

return function (Preview $preview): void {
    $dir = $preview->dir;
    $owner = $preview->owner;

    // The platform Audit log, as a support operator, with a member's row and a support sign-in row.
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful(); // the platform roles
    $operator = User::factory()->withAuthenticatorApp()->create(['name' => 'Lê Hoàng Phúc']);
    app(PlatformAccess::class)->onPlatform(fn () => $operator->assignRole('support'));
    app(PlatformAccess::class)->forgetMemo();
    $agent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/130.0 Safari/537.36';
    AuditLog::query()->create(['action' => 'rbac.role.assigned', 'actor_id' => $owner->id, 'actor_label' => $owner->email, 'site_id' => 1,
        'ip_address' => '113.161.72.18', 'user_agent' => $agent, 'meta' => ['role' => 'Biên tập viên']]);
    $support = AuditLog::query()->create(['action' => 'cms.menu.saved', 'actor_id' => $owner->id, 'actor_label' => $owner->email, 'site_id' => 1,
        'impersonator_id' => $operator->id, 'impersonator_label' => $operator->email, 'ip_address' => '14.232.10.5', 'user_agent' => $agent,
        'meta' => ['name' => 'Trình đơn chính']]);
    $this->flushSession(); // the owner's session would sign the operator out (session guard)
    $platform = 'http://'.config('tenancy.platform_host');
    foreach (['audit' => '/audit', 'audit-detail' => '/audit?open='.$support->ulid] as $name => $path) {
        $html = $this->actingAs($operator)->get($platform.$path)->assertOk()->getContent();
        // served by serve.mjs like the other screens, which rewrites only the preview host
        file_put_contents($dir.'/'.$name.'.html', str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, $html));
    }

    // The website's own log over the same rows: the list, a row's panel, and the card of a member without the right.
    $reader = User::factory()->create(['name' => 'Đỗ Minh Khôi']);
    app(Tenancy::class)->enter(1, fn () => $reader->assignRole(Role::findByName('viewer', PermissionRegistry::GUARD)));
    foreach (['activity' => [$owner, ''], 'activity-detail' => [$owner, '?open='.$support->ulid], 'activity-noperm' => [$reader, '']] as $name => [$who, $query]) {
        $this->flushSession();
        $html = $this->actingAs($who)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/activity'.$query)->assertOk()->getContent();
        expect($html)->toContain(__($name === 'activity-noperm' ? 'admin.activity.noperm_title' : 'admin.activity.title'));
        file_put_contents($dir.'/'.$name.'.html', $html);
    }
    // «Tổng quan» with the newest of those rows on its card «Hoạt động gần đây»
    $this->flushSession();
    $html = (string) $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin')->assertOk()->getContent();
    expect($html)->toContain('id="tq-h-act"', 'Lê Hoàng Phúc', '«Trình đơn chính»');
    file_put_contents($dir.'/dashboard-activity.html', $html);
    $this->flushSession();
    app(Tenancy::class)->enter(1, fn () => $reader->removeRole('viewer')); // leaves the plan's places to the people below

    // The same log as the platform super-admin, who also gets "Dọn nhật ký" in the tool row.
    $top = User::factory()->withAuthenticatorApp()->create(['name' => 'Trần Thu Hà']);
    app(PlatformAccess::class)->onPlatform(fn () => $top->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();
    $this->flushSession();
    $auditHtml = $this->actingAs($top)->get($platform.'/audit')->assertOk()->getContent();
    file_put_contents($dir.'/audit-cleanup.html', str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, $auditHtml));

    $preview->top = $top;
    $preview->platform = $platform;
    $preview->operator = $operator;
    $preview->auditHtml = $auditHtml;
};
