<?php

use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Storefront\Tracking\SiteIntegration;
use App\Modules\Storefront\Tracking\SiteIntegrations;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/*
 * A website's tracking tools (site_integrations through SiteIntegrations): each website sees only its
 * own rows, a token is stored encrypted and never leaves the server in an array or JSON, writes need
 * settings.manage, and only what the page can send is accepted.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    enableTrackingIntegrations(1, 2); // both websites may use tracking tools, as a paid plan gives
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
});

function trkAdmin(int $siteId = 1): User
{
    $admin = User::factory()->create();
    app(Tenancy::class)->enter($siteId, fn () => grantRole($admin, 'site-admin', ['settings.manage']));

    return $admin->fresh();
}

/** Runs $run in $siteId's context, signed in as someone who may manage its settings. */
function trkAs(int $siteId, Closure $run): mixed
{
    $admin = trkAdmin($siteId);

    return app(Tenancy::class)->enter($siteId, function () use ($admin, $run): mixed {
        test()->actingAs($admin);

        return $run(app(SiteIntegrations::class));
    });
}

it('keeps each website’s tools to itself', function (): void {
    trkAs(1, fn (SiteIntegrations $tools) => $tools->save('ga4', true, 'G-AAAA1111'));
    trkAs(2, fn (SiteIntegrations $tools) => $tools->save('ga4', true, 'G-BBBB2222'));

    expect(trkAs(1, fn (SiteIntegrations $tools) => array_map(fn (SiteIntegration $row) => $row->public_id, $tools->all())))->toBe(['ga4' => 'G-AAAA1111'])
        ->and(trkAs(2, fn (SiteIntegrations $tools) => array_map(fn (SiteIntegration $row) => $row->public_id, $tools->all())))->toBe(['ga4' => 'G-BBBB2222']);

    // outside any website the table shows nothing (fail closed), even to a raw query as the app's role
    expect(SiteIntegration::query()->count())->toBe(0)
        ->and(DB::table('site_integrations')->count())->toBe(0);
});

it('stores a token encrypted, keeps it out of arrays and JSON, and reads it back only on the server', function (): void {
    $token = 'EAAG-secret-token-9876';
    $row = trkAs(1, fn (SiteIntegrations $tools) => $tools->save('meta', true, '123456789012345', $token));

    $stored = DB::connection('pgsql_admin')->table('site_integrations')->where('provider', 'meta')->first();
    expect($stored->secret_enc)->not->toBe($token)->not->toContain($token)
        ->and($stored->secret_last4)->toBe('9876')
        ->and($row->toArray())->not->toHaveKey('secret_enc')
        ->and(trkAs(1, fn (SiteIntegrations $tools) => $tools->all()['meta']->getAttributes()))->not->toHaveKey('secret_enc')
        ->and($row->toJson())->not->toContain($token)->not->toContain((string) $stored->secret_enc)
        ->and(trkAs(1, fn (SiteIntegrations $tools) => $tools->secret('meta')))->toBe($token)
        ->and(trkAs(2, fn (SiteIntegrations $tools) => $tools->secret('meta')))->toBeNull();

    // null keeps the stored token, '' removes it
    trkAs(1, fn (SiteIntegrations $tools) => $tools->save('meta', true, '123456789012345'));
    expect(trkAs(1, fn (SiteIntegrations $tools) => $tools->secret('meta')))->toBe($token);
    trkAs(1, fn (SiteIntegrations $tools) => $tools->save('meta', true, '123456789012345', ''));
    expect(trkAs(1, fn (SiteIntegrations $tools) => $tools->secret('meta')))->toBeNull()
        ->and(DB::connection('pgsql_admin')->table('site_integrations')->where('provider', 'meta')->value('secret_last4'))->toBeNull();
});

it('lets only someone who may manage the website’s settings write', function (): void {
    $member = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($member, 'editor', ['entries.view']));

    app(Tenancy::class)->enter(1, function () use ($member): void {
        test()->actingAs($member->fresh());
        expect(fn () => app(SiteIntegrations::class)->save('ga4', true, 'G-AAAA1111'))->toThrow(HttpException::class);
    });
    expect(DB::connection('pgsql_admin')->table('site_integrations')->count())->toBe(0);
});

it('accepts only what the page can send', function (array $args): void {
    expect(fn () => trkAs(1, fn (SiteIntegrations $tools) => $tools->save(...$args)))->toThrow(InvalidArgumentException::class);
})->with([
    'an unknown tool' => [['nope', true, 'X-1']],
    'an id that does not fit' => [['ga4', true, 'UA-12345-1']],
    'on without an id' => [['ga4', true, null]],
    'a token for a tool that takes none' => [['clarity', true, 'abcdef123', 'tok']],
    'a strategy the tool does not offer' => [['ga4', true, 'G-AAAA1111', null, 'facade']],
    'a scope on a tool sent from the server' => [['meta', true, '123456789012345', null, null, 'campaign']],
    'a share on a tool that records nothing' => [['ga4', true, 'G-AAAA1111', null, null, null, 25]],
    'a share the page does not offer' => [['clarity', true, 'abcdef123', null, null, null, 33]],
    'a token too short to mask' => [['meta', true, '123456789012345', 'short-token-15c']],
    'a token longer than the table keeps' => [['meta', true, '123456789012345', str_repeat('ậ', 683)]],   // 683 characters, 2049 bytes
    'a token with a C1 control character' => [['meta', true, '123456789012345', "EAAG-token\u{0085}-0123456789"]],
    'a token that is not UTF-8' => [['meta', true, '123456789012345', "EAAG-token-\xff-0123456789"]],
    'a token on two lines' => [['meta', true, '123456789012345', "EAAG-first-line\nsecond-line"]],
    'an id with a line break' => [['tawk', true, "64f1a2b3c4d5e6f7a8b9c0d1/1h\nabc"]],
]);

it('refuses a site’s manager on another website, and the table refuses a row for another website', function (): void {
    $admin = trkAdmin(1);

    app(Tenancy::class)->enter(2, function () use ($admin): void {
        test()->actingAs($admin);
        expect(fn () => app(SiteIntegrations::class)->save('ga4', true, 'G-AAAA1111'))->toThrow(HttpException::class);
    });
    // the policy's WITH CHECK, as the app's role: inside website 1, a row stamped for website 2 is refused
    app(Tenancy::class)->enter(1, function (): void {
        expect(fn () => DB::table('site_integrations')->insert(['site_id' => 2, 'provider' => 'ga4', 'public_id' => 'G-AAAA1111']))->toThrow(QueryException::class);
    });
    expect(DB::connection('pgsql_admin')->table('site_integrations')->count())->toBe(0);
});

it('saves the same new tool twice in one request without tripping the one-row-per-tool key', function (): void {
    trkAs(1, function (SiteIntegrations $tools): void {
        $tools->save('ga4', true, 'G-AAAA1111');
        $tools->save('ga4', true, 'G-BBBB2222');
    });

    expect(DB::connection('pgsql_admin')->table('site_integrations')->where('site_id', 1)->pluck('public_id')->all())->toBe(['G-BBBB2222']);
});

it('starts a switched-on tool at its recommended settings and forgets the overrides when it is switched off', function (): void {
    $clarity = trkAs(1, fn (SiteIntegrations $tools) => $tools->save('clarity', true, 'abcdef123'));
    $chat = trkAs(1, fn (SiteIntegrations $tools) => $tools->save('zalo_oa', true, '1234567'));
    $linkedin = trkAs(1, fn (SiteIntegrations $tools) => $tools->save('linkedin', true, '12345'));
    expect([$clarity->load_strategy, $clarity->tag_scope, $clarity->sample_rate])->toBe(['idle', null, 25])
        ->and([$chat->load_strategy, $chat->tag_scope, $chat->sample_rate])->toBe(['facade', null, null])
        ->and([$linkedin->load_strategy, $linkedin->tag_scope])->toBe(['idle', 'campaign']);

    $changed = trkAs(1, fn (SiteIntegrations $tools) => $tools->save('clarity', true, 'abcdef123', null, 'now', null, 50));
    expect([$changed->load_strategy, $changed->sample_rate])->toBe(['now', 50]);
    $kept = trkAs(1, fn (SiteIntegrations $tools) => $tools->save('clarity', true, 'abcdef123'));
    expect([$kept->load_strategy, $kept->sample_rate])->toBe(['now', 50]);

    $off = trkAs(1, fn (SiteIntegrations $tools) => $tools->save('clarity', false, 'abcdef123'));
    expect([$off->enabled, $off->public_id, $off->load_strategy, $off->sample_rate])->toBe([false, 'abcdef123', null, null]);
    $again = trkAs(1, fn (SiteIntegrations $tools) => $tools->save('clarity', true, 'abcdef123'));
    expect([$again->load_strategy, $again->sample_rate])->toBe(['idle', 25]);
});
