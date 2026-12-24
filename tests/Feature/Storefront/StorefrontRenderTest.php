<?php

use App\Modules\Cms\Actions\PublishEntry;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Identity\Models\User;
use App\Modules\Provisioning\Actions\ProvisionSite;
use App\Modules\Provisioning\Data\ProvisionSiteData;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\SiteSetting;
use Illuminate\Support\Facades\DB;

/*
 * P1.3 — full dynamic pipeline end-to-end: a site provisioned by the SAME action
 * that builds An Vinh is immediately reachable, rendering its DB-stored homepage as
 * SSR HTML, isolated per tenant.
 */

beforeEach(function (): void {
    DB::connection('pgsql_admin')->statement(
        'truncate tenant_probes, routes, entry_translations, entries,
         site_profile_translations, site_profiles, site_settings, site_locales,
         site_modules, content_sections, domains, sites, tenants, tenant_users, users
         restart identity cascade'
    );
    truncateRbac();
});

function provision(string $name, string $host, string $email): void
{
    app(ProvisionSite::class)->handle(new ProvisionSiteData(
        tenantName: $name,
        siteName: $name,
        hostname: $host,
        ownerEmail: $email,
        ownerName: 'Owner',
        ownerPassword: 'a-strong-password',
    ));

    // Pin the `posts` section to the category preset so provisioned posts route /{category}/{slug}.
    // The platform default is flat; these render tests model a category-preset site (like An Vinh).
    $site = Site::query()->where('name', $name)->firstOrFail();
    app(Tenancy::class)->enter($site->id, function (): void {
        SiteSetting::query()->updateOrCreate(
            ['group_name' => 'permalinks', 'key' => 'posts'],
            ['value' => ['pattern' => 'category']],
        );
    });
}

it('renders the provisioned An Vinh homepage as SSR HTML', function (): void {
    provision('An Vinh', 'anvinh.platform.test', 'owner@anvinh.test');

    $html = $this->get('http://anvinh.platform.test/')->assertOk()->getContent();

    expect($html)->toContain('<title>An Vinh</title>')
        ->toContain('<section class="hero">')
        ->toContain('An Vinh');
});

it('renders the auto-seeded contact page at /lien-he so the homepage CTA resolves (not 404)', function (): void {
    provision('An Vinh', 'anvinh.platform.test', 'owner@anvinh.test');

    // The CTA button_url=/lien-he must resolve through StorefrontController → BlockRenderer → layout.
    $html = $this->get('http://anvinh.platform.test/lien-he')->assertOk()->getContent();

    expect($html)->toContain('<section class="contact">')->toContain('Liên hệ An Vinh');
});

it('renders the seeded primary nav on the storefront home', function (): void {
    provision('An Vinh', 'anvinh.platform.test', 'owner@anvinh.test');

    $html = $this->get('http://anvinh.platform.test/')->assertOk()->getContent();

    expect($html)->toContain('aria-label="Điều hướng chính"')
        ->toContain('href="/tin-tuc"')          // the news category link
        ->toContain('Tin tức')
        ->toContain('Trang chủ')                // the home link label
        ->toContain('aria-current="page"');     // home is the current path → marked active
});

it('404s an unknown path on a real site', function (): void {
    provision('An Vinh', 'anvinh.platform.test', 'owner@anvinh.test');

    $this->get('http://anvinh.platform.test/khong-ton-tai')->assertNotFound();
});

it('renders a published post at its category path within budget', function (): void {
    provision('An Vinh', 'anvinh.platform.test', 'owner@anvinh.test');

    $site = Site::query()->firstWhere('name', 'An Vinh');

    app(Tenancy::class)->enter($site->id, function (): void {
        $category = Taxonomy::query()->where('vocabulary', 'post_cat')->first();
        $owner = User::query()->firstWhere('email', 'owner@anvinh.test');

        $post = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'author_id' => $owner->id]);
        $post->translations()->create([
            'locale' => 'vi',
            'title' => 'Bài viết đầu tiên',
            'slug' => 'bai-viet-dau-tien',
            'status' => 'draft',
            'body' => ['blocks' => [['type' => 'richtext', 'props' => ['heading' => 'Chào', 'paragraphs' => ['Nội dung bài viết']]]]],
        ]);
        $post->assignCategories([$category->id]);

        app(PublishEntry::class)->handle($post->fresh(), 'vi', $owner->fresh());
    });

    // The post seeded by ProvisionSite's category routes under /tin-tuc/{slug} (PathBuilder).
    $count = countQueries(function (): void {
        $html = $this->get('http://anvinh.platform.test/tin-tuc/bai-viet-dau-tien')->assertOk()->getContent();

        expect($html)->toContain('<title>Bài viết đầu tiên</title>')
            ->toContain('class="post-band__title">Bài viết đầu tiên')
            ->toContain('Chào')
            ->toContain('Nội dung bài viết')
            ->toContain('<nav class="sf-crumbs sf-crumbs--dark post-band__crumbs"')
            ->toContain('href="/tin-tuc"');
    });

    // Home budget (10) + category lookup (2) + the resolved nav menu (4) + the previous, next and
    // related posts of its category (one read) with their titles and addresses (two) + its tags (one)
    // + the look for the «Văn bản» section (one).
    expect($count)->toBeLessThanOrEqual(20);
});

it('renders a category list page of its published posts within budget', function (): void {
    provision('An Vinh', 'anvinh.platform.test', 'owner@anvinh.test');
    $site = Site::query()->firstWhere('name', 'An Vinh');

    app(Tenancy::class)->enter($site->id, function (): void {
        $category = Taxonomy::query()->where('vocabulary', 'post_cat')->first();
        $owner = User::query()->firstWhere('email', 'owner@anvinh.test');

        foreach (['Bài một' => 'bai-mot', 'Bài hai' => 'bai-hai'] as $title => $slug) {
            $post = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'author_id' => $owner->id]);
            $post->translations()->create([
                'locale' => 'vi', 'title' => $title, 'slug' => $slug, 'status' => 'draft', 'body' => ['blocks' => []],
            ]);
            $post->assignCategories([$category->id]);
            app(PublishEntry::class)->handle($post->fresh(), 'vi', $owner->fresh());
        }
    });

    $count = countQueries(function (): void {
        $html = $this->get('http://anvinh.platform.test/tin-tuc')->assertOk()->getContent();

        expect($html)->toContain('<title>Tin tức</title>')
            ->toContain('class="category__title">Tin tức')
            ->toContain('href="/tin-tuc/bai-mot">Bài một')
            ->toContain('href="/tin-tuc/bai-hai">Bài hai');
    });

    expect($count)->toBeLessThanOrEqual(19); // resolve + paginate (count+items) + eager translations + nav (4) + brand setting (1) + catalog-index probe (1) + card-route eager-load for preset-correct hrefs (1)
});

it('renders an empty category list when it has no posts', function (): void {
    provision('An Vinh', 'anvinh.platform.test', 'owner@anvinh.test');

    $html = $this->get('http://anvinh.platform.test/tin-tuc')->assertOk()->getContent();

    expect($html)->toContain('Tin tức')->toContain('Chuyên mục này chưa có bài viết');
});

it('isolates rendered content between provisioned sites', function (): void {
    provision('An Vinh', 'anvinh.platform.test', 'owner@anvinh.test');
    provision('Other Co', 'other.platform.test', 'owner@other.test');

    expect($this->get('http://anvinh.platform.test/')->getContent())->toContain('An Vinh')->not->toContain('Other Co');
    expect($this->get('http://other.platform.test/')->getContent())->toContain('Other Co')->not->toContain('An Vinh');
});
