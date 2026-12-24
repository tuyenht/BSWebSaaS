<?php

use App\Modules\Tenancy\Domains\DomainName;

return [

    /*
    |--------------------------------------------------------------------------
    | Tenant isolation assertion (Gate #1, design.md §5 layer #2)
    |--------------------------------------------------------------------------
    |
    | strict — assert on every Tenancy::enter (dev/CI). sample — 1/sample_rate
    | (prod). off — disabled. The per-query in-memory guard follows the same flag.
    */

    'assert' => env('TENANCY_ASSERT', 'strict'),

    'sample_rate' => (int) env('TENANCY_ASSERT_SAMPLE_RATE', 100),

    /*
    |--------------------------------------------------------------------------
    | Privileged database work (the migrate container)
    |--------------------------------------------------------------------------
    |
    | Set only on the one-off container that runs migrations as the superuser.
    | Anywhere else in production, a loaded superuser password is logged as
    | critical on boot (TenancyServiceProvider).
    */

    'privileged_ops' => (bool) env('PRIVILEGED_DB_OPS', false),

    /*
    |--------------------------------------------------------------------------
    | Base domains (subdomain provisioning)
    |--------------------------------------------------------------------------
    |
    | base_domains — danh sách base hợp lệ; thêm 'bsweb.com' về sau chỉ sửa env,
    | không sửa code. primary_base — base ghép cho site tạo mới
    | (slug => {slug}.{primary_base}). trim + array_values: chống khoảng trắng
    | trong "baoson.net, bsweb.com" và re-index sạch.
    |
    | CẢNH BÁO: mọi base (và mọi tên con của nó) đều bị hỏi Turnstile
    | (Shared\Support\TurnstileHosts). Thêm một base mới thì owner phải thêm nó
    | vào danh sách hostname của widget Turnstile trên Cloudflare TRƯỚC khi đổi env,
    | nếu không mọi đăng nhập ở base đó bị từ chối và mọi liên hệ thành thư rác
    | (docs/runbooks/prod-deploy.md, mục `.env` changes).
    */

    'base_domains' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('BASE_DOMAINS', 'baoson.net'))
    ))),

    'primary_base' => env('PRIMARY_BASE', 'baoson.net'),

    /*
    |--------------------------------------------------------------------------
    | Reserved labels (never a new site's {slug} under a platform base)
    |--------------------------------------------------------------------------
    |
    | Names kept for the platform's own services, whether or not the service runs yet
    | (admin., api., mail., sgtm. per ADR-22…): a site provisioned on one would hand a
    | customer a name the platform needs. The defaults (DomainName::RESERVED_LABELS) ALWAYS apply,
| even with a stale config cache; TENANCY_RESERVED_LABELS
    | (comma-separated) only adds to them, so a typo in an env file can never drop `admin`.
    | The first label of each platform base (the brand) is kept as well.
    | Hyphens are ignored in the comparison (`sign-in` is `signin`). Whole-label match: `admins` or
    | `my-admin` stay free. Generic shop words (shop, store, blog) and environment words (demo,
    | staging) are left to customers on purpose.
    */

    'reserved_labels' => array_values(array_unique(array_filter(
        array_map(fn (string $label): string => strtolower(trim($label)), [
            ...DomainName::RESERVED_LABELS,
            ...explode(',', (string) env('TENANCY_RESERVED_LABELS', '')),
        ]),
        fn (string $label): bool => $label !== '' && ! str_contains($label, '.'),
    ))),

    /*
    |--------------------------------------------------------------------------
    | Platform console host (Bảo Sơn operator plane)
    |--------------------------------------------------------------------------
    |
    | The dedicated host for the operator control-plane (no tenant context).
    | Tenant admin + storefront live on the tenant's own domains.
    */

    'platform_host' => env('PLATFORM_HOST', 'platform.bswebsaas.test'),

    /*
    |--------------------------------------------------------------------------
    | Customer sign-up host
    |--------------------------------------------------------------------------
    |
    | The public host where new customers sign up (config/signup.php holds the on/off switch).
    | Like the console host it has no tenant context: no site is resolved there and no tenant
    | table is read, but for the page that reports a free-trial website, which looks that website
    | up and stays open while sign-up is closed (as long as the bot check has its keys). Its session
    | and XSRF cookies carry the __Host- prefix, so no other host of
    | the brand domain can set or read them. Blank = no sign-up host: its routes are not even
    | registered. It must never be a customer website's address. Behind Cloudflare on another domain
    | than the ones the web server's @platform_zone names (docker/caddy/Caddyfile), add that domain
    | there first: otherwise visitors share the sign-up limits of the few Cloudflare addresses they
    | come through.
    */

    'signup_host' => env('SIGNUP_HOST') ?: null,

    /*
    |--------------------------------------------------------------------------
    | Customers' own domains (design.md §28)
    |--------------------------------------------------------------------------
    |
    | target — the ONE host every customer points their domain at (CNAME for www / a subdomain,
    | ALIAS or CNAME flattening for the root). It must stay DNS-only and resolve to the web
    | server: moving servers then means changing this host's single A record. Defaults to the
    | platform host. txt_label — the DNS label of the TXT record that settles a contested domain
    | ({label}.{domain}); neutral by default so nothing names the platform (white-label).
    */

    /*
    |--------------------------------------------------------------------------
    | Keep platform subdomains out of search engines
    |--------------------------------------------------------------------------
    | On: a site still served on its platform subdomain ({slug}.{base}) tells
    | search engines not to index it (X-Robots-Tag: noindex) — it is a working
    | address, not the customer's brand. A customer's own domain, and any
    | subdomain of it, is always indexed normally. Off by default so a live site
    | that has no domain of its own yet does not drop out of search by surprise.
    */
    'noindex_platform_subdomains' => (bool) env('NOINDEX_PLATFORM_SUBDOMAINS', false),

    // Whether a website's plan decides what it may write (PlanWrites): on, a website whose plan has no
    // products (`module.catalog`) adds and changes none, one at its number of pages (`site.pages_max`)
    // makes no new page, and one without a content section (`sections.*`) adds, changes and publishes no post
    // in it; what it holds is kept. It decides what the website shows too: without products no product or
    // product category, without a section none of its posts or categories, on any public address (pages always
    // show; all of it comes back with the plan). Off, every website writes and shows as before. A code setting,
    // not the environment. Turning it on is no write a purge hears: that release empties every website's page
    // cache (edge) once it is live. It is turned on only after a release has run `billing:keep-existing-features
    // --key=module.catalog --key=site.pages_max --key=sections.news --key=sections.services
    // --key=sections.projects --key=sections.jobs --key=sections.documents`, so nobody loses what they used
    // before the keys existed, and `site:link-contact-page` has run for every website whose linked contact page was deleted for good:
    // the one made again (published, at /lien-he) counts as a page of its own until then. A content pack's
    // dry run does not ask the plan: over it, the load itself is refused and rolled back.
    'writes_by_plan' => false,

    'custom_domains' => [
        'target' => env('CUSTOM_DOMAIN_TARGET') ?: env('PLATFORM_HOST', 'platform.bswebsaas.test'),
        'txt_label' => env('CUSTOM_DOMAIN_TXT_LABEL', '_site-verification'),
        // Where the first HTTPS request for a domain is sent (host:port of the web server), with
        // the customer's host kept as SNI. Blank = the domain's public address.
        'tls_endpoint' => env('CUSTOM_DOMAIN_TLS_ENDPOINT', ''),
        'tls_timeout' => (int) env('CUSTOM_DOMAIN_TLS_TIMEOUT', 45),
        // The server's IPv4 address, for the registrars that cannot point "@" at a name (the screen
        // offers it as a fallback). Platform config, never looked up while a page is drawn; blank =
        // the option says it is not available.
        'ip' => env('CUSTOM_DOMAIN_IP', ''),
        // How long one 15-minute re-check of the waiting names may keep taking new names.
        'recheck_budget_seconds' => (int) env('CUSTOM_DOMAIN_RECHECK_BUDGET', 600),
        // How a domain's DNS is read when checking it: `authoritative` asks the domain's own name
        // servers (no cache, so a change counts at once and a domain that moved away stops counting
        // at once); `system` asks the server's resolver, which may answer from its cache for hours.
        'dns_mode' => env('CUSTOM_DOMAIN_DNS_MODE', 'authoritative'),
    ],

];
