# Release file: prod 879bc461 → b433a916 (main on 13/12, the merge of #1555). Data checks only; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/879bc461-b433a916.sh
# Runs after dc84e332-879bc461.sh (step 0 stops unless prod is at 879bc461).
# TARGET is the merge of TT2's #1555, the consent cookie fix that ships with #1553 (the banner never goes out
# without it).
# Range (release 59):
#   feat(signup): trial claims table, consent columns on accounts, customer owners kept on real accounts (#1551)
#     — migrations 2131, 2132_000000, 2132_000100, 2133 (release notes in the PR body and
#     plans/reports/billing-pr5/impl-signup-schema.md). Nothing calls the new tables or columns yet.
#   feat(storefront): cookie consent banner and «Cài đặt cookie» dialog from the owner's board (#1553): printed
#     only on a website that switched on a tool asking for consent (analytics or marketing) and does not skip
#     asking (tracking setting consent_mode ≠ off); new Vite inputs resources/js/sf-consent.js and
#     resources/css/sf-consent.css. POST /_consent was there before; it now takes a choice that answers the notice
#     the page shows (a refusal also answers an earlier notice of that language).
#   feat(billing): the free trial's limits bite (#1548): on a website whose plan (or own override) stores a
#     falsy seo.indexable every page says noindex, robots.txt is «Disallow: /» and there is no sitemap; caps on
#     pages/posts (trial.entries_max), products (trial.products_max) and media storage; the SiteSeo cache key
#     moves to site-seo:v2 (the v1 entries expire on their own). No data step.
#   fix(storefront): a signed-in member who may preview gets a 302 to the admin preview of an address in a hidden
#     language or of an unpublished item; everyone else keeps the 404 (#1549). The editors stop linking a
#     language that is not public.
#   feat(signup): building blocks for customer sign-up, switched off (#1552): config/signup.php, four SIGNUP_*
#     keys; with SIGNUP_HOST blank no sign-up route is registered and GuardSignupHost (first in the web group)
#     passes every request on.
#   feat(admin): tenant search backend for the top-bar search (#1554): GET /admin/search/quick
#     (admin.search.quick, QuickSearchController) answers JSON quick results to a signed-in member, inside the
#     admin group (auth, tenant.member), 60 a minute per member and site (limiter admin-search). It reads the
#     existing entry_search_words / product_search_words (migrations 2062, 2054, both on prod) and the members
#     list; no schema, no env key. No screen calls it yet (the top-bar UI waits for the owner's board).
#   fix(storefront): the cookie choice survives a language switch, old apex cookies cleared on refusal (#1555):
#     the consent cookie becomes `__Host-bs_consent` = `v2.<a><d><f>.<locale>:<version>[~…]` (ConsentCookie;
#     plain `bs_consent` only over plain HTTP); sf-consent.js writes it and deletes this host's plain copy over
#     HTTPS; a lead's server-side sends count the cookie only when its answer for the form's language is the
#     notice shown now (two more reads on a form post, only for a cookie granting Analytics or Ads). The banner's
#     config may carry `c` (the website's own apex where a refusal deletes Google's cookies), only on a
#     `www.` + apex host whose apex is a verified domain of the same website: never on av1.baoson.net.
#     POST /_consent (RecordConsent) and the banner's markup (attributes, buttons) are unchanged.
#   tests, docs and the release 58 file.
# Migrations (all inside a transaction; each has raw SQL, so each has its MIG_OK line):
#   - 2131 creates trial_claims (platform-wide, no RLS; its site_id is a SET NULL key to sites) and trial_claim_keys,
#     and grants app_user SELECT, INSERT on both and UPDATE of three columns of trial_claims.
#     lock_timeout 5 s; its foreign key takes SHARE ROW EXCLUSIVE on sites until commit (reads go on, writes to
#     sites wait): one lock wait of up to 5 s.
#   - 2132_000000 adds users.terms_version, terms_accepted_at, marketing_opt_in_at (nullable, no default) and
#     users_terms_accepted_check NOT VALID. lock_timeout 5 s; ACCESS EXCLUSIVE on users for the short
#     transaction: one lock wait of up to 5 s.
#   - 2132_000100 validates users_terms_accepted_check (SHARE UPDATE EXCLUSIVE on users: reads and writes go on;
#     the file sets no lock_timeout). Existing rows hold NULL in both columns, which the check lets through.
#   - 2133 adds the triggers tenants_owner_user_exists and users_release_customer_ownership, clears owners that
#     point at no account, and fills an empty owner only with the one owner-role holder of the customer's first
#     website in use who is also a member of the customer. lock_timeout 5 s; LOCK users, then tenants, SHARE ROW
#     EXCLUSIVE until commit (reads go on, writes wait): two lock waits of up to 5 s each, 10 s at worst per try.
#   The 10 s leaves out row-lock waits inside the backfill. On a lock timeout the transaction rolls back whole
#   and the engine tries 3 times in all, 20 s apart; a deadlock is not retried and stops step 4, which resumes
#   with «4».
#   Seen by platform staff: the customer screens show an owner for the customers 2133 fills.
# PgBouncer: restarts after 2131 (two new tables) and after 2132_000000 (new columns on users); 2132_000100
#   (VALIDATE) and 2133 (triggers and an UPDATE) change no column: PGB_SKIP.
# Schema snapshot: nothing is dropped or retyped. 2132_000100 matches the engine's VALIDATE pattern, but the
#   constraint is new in this release, so step 4 sees only added lines (SCHEMA_REMOVED_NONE).
# Env: eight new keys, all left to their defaults (ENV_DEFAULT_OK): SIGNUP_HOST blank (no sign-up routes),
#   SIGNUP_ENABLED false, SIGNUP_CACHE_STORE blank, SIGNUP_PER_IP_PER_HOUR 10; TRIAL_CLAIM_KEY blank,
#   TRIAL_CLAIM_KEY_VERSION 1, TRIAL_CLAIM_PREVIOUS_KEY blank, TRIAL_CLAIM_PREVIOUS_KEY_VERSION 0. Nothing reads
#   the trial-claim keys yet; generating TRIAL_CLAIM_KEY is an owner step before sign-up opens. billing:trial-claim-keys
#   is not run here: no key is set yet, and TrialClaims refuses a key that is not set.
# Step 0 also: release 58's billing checks, the AI writing guide check and the platform outbox gate, unchanged.
#   Printed, not gated: the customer owner counts 2133 acts on; websites that turn noindex or carry a cap;
#   whether av1 asks for consent (the consent smoke follows it) and whether av1's plan hides it from search.
# Smoke also: the four schema facts of #1551; no sign-up route and sign-up off; a guest still gets 404 on an
#   unpublished av1 address (when av1 has one); POST /_consent answers 422 to an empty body (nothing stored);
#   when av1 asks for consent: the hidden bar, its three buttons, the footer's «Cài đặt cookie» and the banner's
#   config (l, v, p, g; no `c` on av1.baoson.net) (no 204 POST: it would store a made-up consent row in av1's
#   real records); else the page prints no banner. robots.txt of av1 as before unless its plan hides it.
#   #1554: admin.search.quick is a GET|HEAD route behind Authenticate, and a guest's GET (Accept: JSON, no
#   session, no sign-in) gets 302 to /admin/login, never JSON. The build of sf-consent.js carries
#   `__Host-bs_consent` (BUILD_MARKERS, step 8), so the island that ships is #1555's.
# Rollback: code only. The old code never names trial_claims, trial_claim_keys or the consent columns and never
#   writes tenants.owner_user_id; the triggers, the filled owners and the tables stay. The old code has no
#   banner and reads only a `bs_consent` cookie of shape v1, which nothing writes (the new island writes
#   v2), so a lead's sends grant nothing, as before this release; the old admin has no /admin/search/quick.
# shellcheck shell=bash disable=SC2034
OLD=879bc461b95a17a196ed641a50aaa308cc131d0b
TARGET=b433a916e354ac39d1b75669bf3ae693b4a4b1b4
HOST=av1.baoson.net
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /admin/login)

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds).
DECLARED=(migration)

MIGRATIONS=(
    2131_01_01_000000_create_trial_claims
    2132_01_01_000000_add_terms_and_marketing_consent_to_users
    2132_01_01_000100_validate_users_terms_accepted_check
    2133_01_01_000000_keep_customer_owners_on_real_accounts
)
declare -gA MIG_OK=(
    [2131_01_01_000000_create_trial_claims]="two new platform tables with CHECKs, a SET NULL foreign key to sites and grants to app_user; one transaction, lock_timeout 5 s; reviewed in #1551 (Opus 5.5, Fable 5.2)"
    [2132_01_01_000000_add_terms_and_marketing_consent_to_users]="three nullable columns on users and a NOT VALID CHECK; one transaction, lock_timeout 5 s; reviewed in #1551"
    [2132_01_01_000100_validate_users_terms_accepted_check]="VALIDATE CONSTRAINT of the check the file before adds; SHARE UPDATE EXCLUSIVE on users; reviewed in #1551"
    [2133_01_01_000000_keep_customer_owners_on_real_accounts]="two triggers on tenants/users, owners pointing at no account cleared, empty owners filled only when unambiguous; LOCK users, tenants SHARE ROW EXCLUSIVE, lock_timeout 5 s; reviewed in #1551"
)
declare -gA MIG_NOTX_OK=()
declare -gA PGB_SKIP=(
    [2132_01_01_000100_validate_users_terms_accepted_check]="VALIDATE only, no column changes"
    [2133_01_01_000000_keep_customer_owners_on_real_accounts]="triggers and an UPDATE of existing rows only, no column changes"
)
SCHEDULE_ADDED=()
SCHEDULE_REMOVED=()
ENV_DEFAULT_OK=(
    SIGNUP_HOST SIGNUP_ENABLED SIGNUP_CACHE_STORE SIGNUP_PER_IP_PER_HOUR
    TRIAL_CLAIM_KEY TRIAL_CLAIM_KEY_VERSION TRIAL_CLAIM_PREVIOUS_KEY TRIAL_CLAIM_PREVIOUS_KEY_VERSION
)
SCHEMA_REMOVED_OK=()
SCHEMA_REMOVED_NONE="2132_000100 validates users_terms_accepted_check, which 2132_000000 adds in this same release: step 4's snapshot before the migrations has no line for it, so the check only adds a line"
BUILD_DYNAMIC=()
BUILD_MARKERS=("resources/js/sf-consent.js [data-sf-consent-bar]" "resources/js/sf-consent.js __Host-bs_consent" "resources/css/sf-consent.css .sf-cookie-dlg")
ONEOFFS_PRE=()
ONEOFFS=()

PLATFORM_MAIL_SQL="select count(*) from platform_settings p cross join lateral (select p.value as v) c where p.group_name = 'email' and p.key = 'config' and jsonb_typeof(c.v) = 'object' and coalesce(c.v->>'provider', '') <> 'platform' and case when coalesce(c.v->>'method', 'smtp_password') = 'smtp_password' then coalesce(c.v->'smtp'->>'password', '') <> '' and case when c.v->>'relay' in ('sendgrid', 'postmark', 'resend', 'mailtrap') then true when c.v->>'relay' = 'brevo' then coalesce(c.v->'smtp'->>'username', '') <> '' when c.v->>'relay' = 'mailgun' then coalesce(c.v->'smtp'->>'username', '') <> '' and coalesce(c.v->>'relay_region', '') in ('us', 'eu') when c.v->>'relay' = 'ses' then coalesce(c.v->'smtp'->>'username', '') <> '' and coalesce(c.v->>'relay_region', '') in ('us-east-1', 'us-east-2', 'us-west-2', 'eu-west-1', 'eu-central-1', 'ap-southeast-1', 'ap-southeast-2', 'ap-northeast-1', 'ap-south-1') else coalesce(c.v->'smtp'->>'host', '') <> '' and coalesce(c.v->'smtp'->>'username', '') <> '' end else coalesce(c.v->'oauth'->>'provider', '') <> '' and coalesce(c.v->'oauth'->>'refresh_token', '') <> '' end"
PLATFORM_SENT_SQL="select coalesce(sum(sent), 0) || ' gửi được, ' || coalesce(sum(failed), 0) || ' không gửi được' from mail_daily where via = 'platform' and day >= current_date - 30"
GUIDE_VERSION=8df0806854d6
GUIDE_OTHER_SQL="select count(*) from platform_settings where group_name = 'ai' and key = 'writing_guide' and value->>'version' not like '${GUIDE_VERSION}-%'"

CHECKOUT_SWITCH_SQL="select count(*) from platform_settings where group_name = 'billing' and key = 'checkout_enabled'"
# the smoke expects the release 50 jobs to find nothing: step 0 checks there is nothing (any row would be news,
# since nothing on prod can open a checkout or a subscription yet)
RUNNING_SUBS_SQL="select count(*) from subscriptions where status in ('active', 'past_due', 'pending')"
LIVE_CHECKOUTS_SQL="select count(*) from billing_checkouts where status in ('open', 'expired')"
PAID_WAITING_INVOICES_SQL="select count(*) from einvoices e join billing_checkouts c on c.id = e.checkout_id where e.status in ('requested', 'failed') and c.status = 'paid'"
PAID_WITHOUT_ISSUED_SQL="select count(*) from billing_checkouts c where c.status = 'paid' and not exists (select 1 from einvoices e where e.checkout_id = c.id and e.kind = 'original' and e.status = 'issued')"
EINVOICES_BY_KIND_SQL="select coalesce(string_agg(kind || ':' || status || '=' || n, ',' order by kind, status), 'none') from (select kind, status, count(*) as n from einvoices group by kind, status) a"
BY_STATUS_SQL="select coalesce((select string_agg(status || '=' || n, ',' order by status) from (select status, count(*) as n from subscriptions group by status) a), 'none') || ' | ' || coalesce((select string_agg(status || '=' || n, ',' order by status) from (select status, count(*) as n from billing_checkouts group by status) b), 'none')"

# #1551, migration 2133: what it will clear and fill (the migration's own selection; counts only)
OWNER_GONE_SQL="select count(*) from tenants t where t.owner_user_id is not null and not exists (select 1 from users u where u.id = t.owner_user_id)"
OWNER_NONE_SQL="select count(*) from tenants where owner_user_id is null"
OWNER_CANDIDATES="with first_site as (select distinct on (s.tenant_id) s.tenant_id, s.id as site_id from sites s where s.deleted_at is null order by s.tenant_id, s.id), c as (select distinct f.tenant_id, m.model_id as user_id, exists (select 1 from tenant_users tu where tu.tenant_id = f.tenant_id and tu.user_id = m.model_id) as member from first_site f join model_has_roles m on m.site_id = f.site_id and m.model_type = 'App\Modules\Identity\Models\User' join roles r on r.id = m.role_id and r.site_id = f.site_id and r.name = 'owner' and r.deleted_at is null join users u on u.id = m.model_id)"
OWNER_EMPTY_AFTER_CLEAR="c.tenant_id from c join tenants t on t.id = c.tenant_id where t.owner_user_id is null or not exists (select 1 from users u where u.id = t.owner_user_id) group by c.tenant_id"
OWNER_FILL_SQL="${OWNER_CANDIDATES} select count(*) from (select ${OWNER_EMPTY_AFTER_CLEAR} having count(*) filter (where c.member) = 1) x"
SOLE_NOT_MEMBER_SQL="${OWNER_CANDIDATES} select count(*) from (select ${OWNER_EMPTY_AFTER_CLEAR} having count(*) = 1 and not bool_or(c.member)) x"
AMBIGUOUS_OWNER_SQL="${OWNER_CANDIDATES} select count(*) from (select ${OWNER_EMPTY_AFTER_CLEAR} having count(*) > 1 and count(*) filter (where c.member) <> 1) x"
# #1551, after step 4
OWNER_TRIGGERS_SQL="select count(*) from pg_trigger where not tgisinternal and tgname in ('tenants_owner_user_exists', 'users_release_customer_ownership')"
TERMS_CHECK_SQL="select coalesce((select case when convalidated then 't' else 'f' end from pg_constraint where conname = 'users_terms_accepted_check' and conrelid = 'public.users'::regclass), 'none')"
TRIAL_TABLES_SQL="select to_regclass('public.trial_claims') is not null and to_regclass('public.trial_claim_keys') is not null"

# #1548: a value is falsy as FeatureRegistry::read reads a boolean ((bool) of the decoded jsonb); a website's
# own override first, else its plan (the website's, else its customer's), else the registry default (true)
FALSY_JSONB="('false', '0', '\"\"', '\"0\"', 'null', '[]', '{}')"
INDEXABLE_OF_SITE="coalesce((select sf.value from site_features sf where sf.site_id = s.id and sf.feature_key = 'seo.indexable'), (select pf.value from plan_features pf where pf.plan_id = coalesce(s.plan_id, t.plan_id) and pf.feature_key = 'seo.indexable'))"
ENTRIES_CAP_OF_SITE="coalesce((select sf.value from site_features sf where sf.site_id = s.id and sf.feature_key = 'trial.entries_max'), (select pf.value from plan_features pf where pf.plan_id = coalesce(s.plan_id, t.plan_id) and pf.feature_key = 'trial.entries_max'))"
PRODUCTS_CAP_OF_SITE="coalesce((select sf.value from site_features sf where sf.site_id = s.id and sf.feature_key = 'trial.products_max'), (select pf.value from plan_features pf where pf.plan_id = coalesce(s.plan_id, t.plan_id) and pf.feature_key = 'trial.products_max'))"
NOINDEX_SITES_SQL="select count(*) from sites s join tenants t on t.id = s.tenant_id where s.deleted_at is null and ${INDEXABLE_OF_SITE} in ${FALSY_JSONB}"
CAPPED_SITES_SQL="select count(*) from sites s join tenants t on t.id = s.tenant_id where s.deleted_at is null and (${ENTRIES_CAP_OF_SITE} is not null or ${PRODUCTS_CAP_OF_SITE} is not null)"
AV1_NOINDEX_SQL="select count(*) from sites s join tenants t on t.id = s.tenant_id join domains d on d.site_id = s.id where d.hostname = 'av1.baoson.net' and s.deleted_at is null and ${INDEXABLE_OF_SITE} in ${FALSY_JSONB}"

# #1553: the tools that make av1 print the banner, as ConsentBanner decides (ConsentNotices::tools(): enabled,
# a public id the tool's pattern accepts, a consent group; TrackingProviders), and the tracking setting stored
# as an object or list whose consent_mode is not off
AV1_CONSENT_SQL="select count(*) from site_integrations i join domains d on d.site_id = i.site_id where d.hostname = 'av1.baoson.net' and i.enabled and i.public_id is not null and char_length(i.public_id) between 1 and 2048 and case i.provider when 'ga4' then i.public_id ~* '^G-[A-Z0-9]{6,}$' when 'clarity' then i.public_id ~* '^[a-z0-9]{6,}$' when 'meta' then i.public_id ~ '^[0-9]{10,20}$' when 'gads' then i.public_id ~* '^AW-[0-9]{6,}$' when 'tiktok' then i.public_id ~ '^C[A-Z0-9]{10,}$' when 'zalo' then i.public_id ~ '^[0-9]{8,}$' when 'messenger' then i.public_id ~ '^[0-9]{8,}$' when 'gtm' then i.public_id ~* '^GTM-[A-Z0-9]{5,}$' when 'pinterest' then i.public_id ~ '^[0-9]{6,}$' when 'linkedin' then i.public_id ~ '^[0-9]{4,}$' when 'x_ads' then i.public_id ~* '^[a-z0-9]{5,}$' when 'snapchat' then i.public_id ~* '^[a-z0-9-]{8,}$' when 'reddit' then i.public_id ~* '^[at]2_[a-z0-9]+$' else false end and exists (select 1 from site_settings ss where ss.site_id = i.site_id and ss.group_name = 'tracking' and ss.key = 'config' and jsonb_typeof(ss.value) in ('object', 'array') and coalesce(ss.value->>'consent_mode', '') <> 'off')"

# #1549: av1 addresses (default language) of pages and posts that exist but are not published
AV1_UNPUBLISHED_SQL="select r.path from routes r join entries e on e.id = r.entry_id join site_locales l on l.site_id = r.site_id and l.locale = r.locale and l.is_default join domains d on d.site_id = r.site_id where d.hostname = 'av1.baoson.net' and e.status in ('draft', 'pending', 'archived') and e.deleted_at is null order by r.id limit 5"

rel_count() { # rel_count <text> <string>: how many times the string occurs (not lines)
    { grep -oF -- "$2" <<< "$1" || true; } | grep -c . || true
}
rel_consent_post() { # rel_consent_post <body>: POST /_consent on av1 through the app, the final status code
    docker exec "${PREFIX}app" curl -s -m 10 -o /dev/null -w '%{http_code}' -X POST -H "Host: $HOST" \
        -H 'Content-Type: text/plain' --data-binary "$1" "http://localhost:80/_consent"
}

release_before() { # read-only, step 0, old code serving
    expect "công tắc mở đơn thanh toán chưa có (đang tắt)" "$(q "$CHECKOUT_SWITCH_SQL")" "0"
    expect "thuê bao đang chạy, quá hạn hoặc chờ trả" "$(q "$RUNNING_SUBS_SQL")" "0"
    expect "đơn đang mở hoặc đã hết hạn" "$(q "$LIVE_CHECKOUTS_SQL")" "0"
    expect "hoá đơn điện tử chờ xuất (requested/failed) của đơn đã trả" "$(q "$PAID_WAITING_INVOICES_SQL")" "0"
    expect "đơn đã trả chưa có hoá đơn gốc đã xuất" "$(q "$PAID_WITHOUT_ISSUED_SQL")" "0"
    # the guide release 55 loaded is still the one stored
    expect "không có hướng dẫn viết cho AI của phiên bản khác" "$(q "$GUIDE_OTHER_SQL")" "0"
    # the owner invitation leaves through the platform outbox: with none usable it would end in the mail log
    expect "hộp thư gửi của nền tảng đã cài đủ (máy chủ, tài khoản, mật khẩu hoặc đăng nhập OAuth)" "$(q "$PLATFORM_MAIL_SQL")" "1"
    echo "     thư của các website qua hộp thư nền tảng 30 ngày qua: $(q "$PLATFORM_SENT_SQL")"
    local s n p found=-
    s=$(q "$EINVOICES_BY_KIND_SQL")
    [[ -n "$s" ]] || die "đếm hoá đơn điện tử theo loại và trạng thái không ra kết quả"
    printf '%s\n' "$s" > "$STATE/einvoices-before"
    echo "     hoá đơn điện tử theo loại:trạng thái trước khi lên: ${s}"
    s=$(q "$BY_STATUS_SQL")
    [[ -n "$s" ]] || die "đếm thuê bao và đơn theo trạng thái không ra kết quả"
    printf '%s\n' "$s" > "$STATE/by-status-before"
    echo "     thuê bao | đơn theo trạng thái trước khi lên: ${s}"
    # #1551: what migration 2133 will do to customer owners (printed only; the migration decides)
    note "khách hàng có chủ trỏ tới tài khoản không còn (2133 xoá về trống): $(q "$OWNER_GONE_SQL")"
    note "khách hàng chưa có chủ: $(q "$OWNER_NONE_SQL")"
    note "  2133 sẽ điền chủ (đúng một người giữ vai trò owner ở website đầu tiên là thành viên của khách): $(q "$OWNER_FILL_SQL")"
    note "  giữ trống vì chủ duy nhất không là thành viên của khách: $(q "$SOLE_NOT_MEMBER_SQL")"
    note "  giữ trống vì có nhiều chủ mà không đúng một người là thành viên: $(q "$AMBIGUOUS_OWNER_SQL")"
    # #1548: what the trial's limits change (printed only)
    note "website sẽ ẩn khỏi công cụ tìm kiếm (gói hay ghi đè riêng tắt seo.indexable): $(q "$NOINDEX_SITES_SQL")"
    note "website có giới hạn số trang/bài viết hay sản phẩm (gói hay ghi đè riêng): $(q "$CAPPED_SITES_SQL")"
    n=$(q "$AV1_NOINDEX_SQL")
    [[ "$n" =~ ^[01]$ ]] || die "đọc seo.indexable của av1 không ra 0 hay 1: '$n'"
    printf '%s\n' "$n" > "$STATE/av1-noindex"
    note "gói của av1 ẩn av1 khỏi công cụ tìm kiếm: $n (0 = không; bước 8 so robots.txt với lúc này)"
    s=$(page /robots.txt) || die "không gọi được /robots.txt của av1"
    printf '%s' "$s" | sha256sum | cut -c1-64 > "$STATE/av1-robots"
    s=$(page /) || die "không gọi được trang chủ av1"
    rel_count "$s" 'content="noindex' > "$STATE/av1-home-noindex"
    # #1553: whether av1 asks for consent decides what the smoke expects of its home page
    n=$(q "$AV1_CONSENT_SQL")
    [[ "$n" =~ ^[0-9]+$ ]] || die "đếm công cụ phải hỏi đồng ý của av1 không ra số: '$n'"
    printf '%s\n' "$n" > "$STATE/av1-consent-tools"
    note "công cụ av1 đã bật mà phải hỏi đồng ý (thanh cookie hiện sau khi lên khi > 0): $n"
    # #1549: an av1 address that exists but is not published, 404 now for a guest
    while IFS= read -r p; do
        [ -n "$p" ] || continue
        [[ "$p" =~ ^/[A-Za-z0-9/_.~%-]*$ ]] || continue
        if [ "$(code "$p" '%{http_code}')" = 404 ]; then found=$p; break; fi
    done <<< "$(q "$AV1_UNPUBLISHED_SQL")"
    printf '%s\n' "$found" > "$STATE/av1-unpublished"
    note "địa chỉ av1 chưa công khai, khách nhận 404 lúc này: $found"
}

release_schema() { # step 4, right after the migrations (old code serving)
    expect "hai trigger giữ chủ khách hàng trên tài khoản thật" "$(q "$OWNER_TRIGGERS_SQL")" "2"
    expect "ràng buộc điều khoản của tài khoản đã VALIDATE" "$(q "$TERMS_CHECK_SQL")" "t"
    expect "có bảng trial_claims và trial_claim_keys" "$(q "$TRIAL_TABLES_SQL")" "t"
    expect "khách hàng có chủ trỏ tới tài khoản không còn" "$(q "$OWNER_GONE_SQL")" "0"
    note "khách hàng chưa có chủ sau 2133: $(q "$OWNER_NONE_SQL")"
}

release_smoke() {
    local n out h p v l
    need_state by-status-before 0
    need_state einvoices-before 0
    for p in av1-noindex av1-robots av1-home-noindex av1-consent-tools av1-unpublished; do need_state "$p" 0; done
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/login" || true)
    expect "trang đăng nhập quản trị av1 trả lời" "${n}" "200"
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/content" || true)
    expect "màn nội dung trả lời khách bằng chuyển sang đăng nhập" "${n}" "302"
    expect "công tắc mở đơn thanh toán vẫn chưa có" "$(q "$CHECKOUT_SWITCH_SQL")" "0"
    out=$(art billing:roll 2>&1) || die "billing:roll lỗi: ${out}"
    expect "billing:roll chạy được và không có gì để làm" "$(grep -cF 'Renewed 0 plan(s); ended 0; 0 past due; 0 with a paid renewal staff must settle; 0 failed.' <<<"$out")" "1"
    out=$(art billing:renew 2>&1) || die "billing:renew lỗi: ${out}"
    expect "billing:renew từ chối vì công tắc đang tắt" "$(grep -cF 'Checkout is switched off (checkout_off)' <<<"$out")" "1"
    out=$(art billing:expire 2>&1) || die "billing:expire lỗi: ${out}"
    expect "billing:expire chạy được và không có gì để làm" "$(grep -cF 'Expired 0 checkout(s); cancelled 0 plan change checkout(s) past their days of grace; expired 0 plan(s) never paid; 0 failed.' <<<"$out")" "1"
    expect "thuê bao | đơn theo trạng thái không đổi so với bước 0" "$(q "$BY_STATUS_SQL")" "$(cat "$STATE/by-status-before")"
    expect "hoá đơn điện tử theo loại:trạng thái không đổi so với bước 0" "$(q "$EINVOICES_BY_KIND_SQL")" "$(cat "$STATE/einvoices-before")"
    # #1551 (again here: step 4's checks do not run on a resume past it)
    expect "hai trigger giữ chủ khách hàng trên tài khoản thật" "$(q "$OWNER_TRIGGERS_SQL")" "2"
    expect "ràng buộc điều khoản của tài khoản đã VALIDATE" "$(q "$TERMS_CHECK_SQL")" "t"
    expect "có bảng trial_claims và trial_claim_keys" "$(q "$TRIAL_TABLES_SQL")" "t"
    expect "khách hàng có chủ trỏ tới tài khoản không còn" "$(q "$OWNER_GONE_SQL")" "0"
    # #1552: sign-up stays shut (SIGNUP_HOST blank, SIGNUP_ENABLED false)
    out=$(art route:list --name=signup. 2>&1) || die "route:list lỗi: ${out}"
    expect "không có đường nào của trang đăng ký khách hàng" "$(grep -cF "doesn't have any routes matching" <<<"$out" || true)" "1"
    out=$(art config:show signup.enabled 2>&1) || die "config:show lỗi: ${out}"
    expect "đăng ký khách hàng đang tắt" "$(grep -cE 'signup\.enabled[ .]+false' <<<"$out" || true)" "1"
    # #1554: the quick search route is there, behind the admin's sign-in; a guest (no session, no sign-in here)
    # gets the redirect every admin guest gets (redirectGuestsTo; shouldRenderJsonWhen covers api/* only), never JSON
    out=$(art route:list --name=admin.search.quick -v 2>&1) || die "route:list lỗi: ${out}"
    expect "có đường tìm nhanh của quản trị (GET|HEAD admin/search/quick)" "$(grep -cE '^ *GET\|HEAD +admin/search/quick ' <<<"$out" || true)" "1"
    expect "đường tìm nhanh đi qua bước đăng nhập (Authenticate)" "$(grep -cE 'Illuminate\\Auth\\Middleware\\Authenticate *$' <<<"$out" || true)" "1"
    n=$(curl -s -o /dev/null -H 'Accept: application/json' -w '%{http_code} %{redirect_url}' "https://${HOST}/admin/search/quick?q=ab" || true)
    expect "khách gọi tìm nhanh (không phiên) nhận chuyển hướng, không có JSON" "${n%% *}" "302"
    v=${n#* }
    expect "khách gọi tìm nhanh được chuyển sang trang đăng nhập quản trị" "${v#http*://}" "${HOST}/admin/login"
    # #1549: a guest keeps the 404
    p=$(cat "$STATE/av1-unpublished")
    if [ "$p" != - ]; then
        expect "khách vào địa chỉ chưa công khai $p vẫn nhận 404" "$(code "$p" '%{http_code}')" "404"
    else
        note "av1 không có trang hay bài chưa công khai trả 404 ở bước 0: chưa kiểm 404 của khách"
    fi
    # #1553: the route answers without storing anything for a body of the wrong shape
    expect "POST /_consent với thân rỗng trả 422 (không ghi gì)" "$(rel_consent_post '{}')" "422"
    h=$(page /) || die "không gọi được trang chủ av1"
    if [ "$(cat "$STATE/av1-consent-tools")" != 0 ]; then
        expect "trang chủ av1 có thanh cookie (ẩn, sf-consent.js mở)" "$(rel_count "$h" 'data-sf-consent-bar hidden>')" "1"
        expect "nút «Từ chối» (thanh và hộp thoại)" "$(rel_count "$h" 'data-sf-consent-do="reject">')" "2"
        expect "nút «Tùy chọn» của thanh" "$(rel_count "$h" 'data-sf-consent-do="options"')" "1"
        expect "nút «Đồng ý tất cả» (thanh và hộp thoại)" "$(rel_count "$h" 'data-sf-consent-do="accept">')" "2"
        expect "chân trang có «Cài đặt cookie»" "$(rel_count "$h" 'data-sf-consent-open')" "1"
        # #1555: the dialog's config as consent.blade.php encodes it: l, v, p, g and no `c` (av1.baoson.net is not
        # `www.` + a domain of av1's own, so a refusal names no parent domain)
        v=$(grep -oE 'data-sf-consent="[^"]*"' <<<"$h" || true)
        expect "hộp thoại có đúng một cấu hình data-sf-consent" "$(grep -c . <<<"$v" || true)" "1"
        expect "cấu hình có l, v, p = /_consent, g và không có c" "$(grep -cE '^data-sf-consent="\{&quot;l&quot;:&quot;[a-z]{2,3}(-[A-Za-z0-9]{2,8})?&quot;,&quot;v&quot;:&quot;[A-Za-z0-9._-]{1,64}&quot;,&quot;p&quot;:&quot;/_consent&quot;,&quot;g&quot;:\[[^]]*\]\}"$' <<<"$v" || true)" "1"
        note "chữ trên các nút: $(grep -oE 'data-sf-consent-do="(reject|options|accept)"[^>]*>[^<]*<' <<<"$h" | sed -E 's/.*>([^<]*)<$/«\1»/' | paste -sd' ' - || true)"
        note "POST /_consent 204 không chạy ở đây: một lần gọi thật sẽ ghi một dòng đồng ý giả vào dữ liệu thật của av1"
    else
        expect "trang chủ av1 không in thanh cookie (av1 không bật công cụ nào phải hỏi)" "$(rel_count "$h" 'data-sf-consent')" "0"
        note "av1 không hỏi đồng ý: thanh cookie, «Cài đặt cookie» và POST 204 chưa kiểm ở đây"
    fi
    # #1548
    out=$(page /robots.txt) || die "không gọi được /robots.txt của av1"
    if [ "$(cat "$STATE/av1-noindex")" = 0 ]; then
        expect "robots.txt của av1 như trước khi lên" "$(printf '%s' "$out" | sha256sum | cut -c1-64)" "$(cat "$STATE/av1-robots")"
        expect "trang chủ av1 noindex như trước khi lên" "$(rel_count "$h" 'content="noindex')" "$(cat "$STATE/av1-home-noindex")"
    else
        expect "robots.txt của av1 đóng (gói ẩn khỏi công cụ tìm kiếm)" "$(grep -cx 'Disallow: /' <<<"$out" || true)" "1"
    fi
}
