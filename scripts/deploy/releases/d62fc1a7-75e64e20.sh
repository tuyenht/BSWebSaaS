# Release file: prod d62fc1a7 → 75e64e20 (main on 13/12, the merge of #1565). Data checks only; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/d62fc1a7-75e64e20.sh
# Runs after 54627006-d62fc1a7.sh (step 0 stops unless prod is at d62fc1a7).
# Range (release 63):
#   feat(billing): website limit counts unsubscribed websites, one unpaid website per customer, no second trial
#     after an unpaid order (#1565):
#     - `sites.max` counts every website not in the trash except one holding a plan subscription active or
#       pending (Tenancy\Entitlement\SiteLimit, PaidSitePlans::unsubscribedSiteCount); a past-due one counts. At
#       d62fc1a7 every website not in the trash counted, so no customer's count goes up. ProvisionSite, the
#       site wizard, the customer page, the change-plan dialog and the site's feature board read the new count.
#       The customer list (CustomerDirectory, withCount('sites')) is not changed.
#     - A website on the free plan that leaves a plan subscription is a trial again only under
#       TrialSiteGuard::fallBack() (the customer's other open websites not paid up < sites.max, and the owner's
#       email trial claim free or the customer's own), else it is paused (billing.site.paused_unpaid). Three
#       callers: ExpireBilling (a first plan never paid), CheckoutCancellation (the last checkout of such a plan
#       cancelled) and RollPeriod (a plan stopped at its period end). ResumeIdleSite reopens a paused trial
#       website on sign-in only under the same guard.
#     - ExpireBilling also expires a pending first plan ExpireBilling::PENDING_MAX_DAYS = 28 days after it was
#       made, whatever its checkouts.
#     - OpenCheckout refuses a first plan (pending_site_exists) while another website of the customer has a
#       pending plan subscription. Rows already there stay as they are: the check runs only when a new pending
#       subscription is about to be written.
#     - Two lang keys in the four lang files (an audit action, a refusal).
#   test(storefront) (#1570): tests only. chore(deploy): the release 62 file (#1569).
# Migrations: none. Schedule: unchanged. Env: no new key. Config, routes, assets (resources/): unchanged.
# Step 0: release 62's standing checks: both switches (trial idle pause, sign-up), the billing checks, the AI
#   writing guide check, the platform outbox gate; av1's noindex, robots.txt and home page noindex (the smoke
#   compares them); av1's consent tools and domain kind; the queued jobs of the four encrypted mails (read-only,
#   printed, not gated); an unpublished av1 address that answers 404 to a guest. Release 62's Messenger prints are
#   dropped (that release is done). New:
#   - no website paused (the smoke has expected it since release 60; the new sign-in guard judges paused ones);
#   - printed only: customers over or at their website limit under the new count (and over under the old count),
#     and customers with more than one website waiting for a first payment;
#   - a stop: pending first plans whose website the new code would pause, not send back to the trial, when the
#     plan expires or its order is cancelled: a superset at this moment only (a claim written later, or the
#     28 days between now and the expiry, can change it); the real guarantee is RUNNING_SUBS_SQL = 0 (no pending row).
#   The billing gates (no running, past-due or pending subscription, no live checkout, no paid-waiting invoice,
#   checkout switch off) mean the new rules have no row to act on at the deploy.
# Smoke also: release 62's standing checks (the 2134 facts, the trial idle pause switch and dry run, sign-up off,
#   both quick-search routes behind Authenticate with a guest's 302 to its host's sign-in, POST /_consent 422, the
#   bar and its config with the domain kind, robots.txt as at step 0, /admin/login's app.js with the top-bar quick
#   search and its chunk served, av1's cookie dialog naming no «Facebook Messenger Chat»). Release 62's compiled
#   view and tinker checks are dropped. billing:expire and billing:roll now build ExpireBilling and
#   RollPeriod with the new TrialSiteGuard. #1565: the console's customer list query (CustomerDirectory::page,
#   the first page) and the new count and limit (SiteLimit) of each customer on it, run by tinker in a READ ONLY
#   transaction that is rolled back. The signed-in screens are printed as «chưa kiểm» for the owner.
# Rollback: code only. The release writes nothing, and with step 0's billing gates no row reaches the new rules.
# shellcheck shell=bash disable=SC2034
OLD=d62fc1a747abf0bbc2c1d001efe3bb0a5b138ea1
TARGET=75e64e20f404dc8d8bf6dadefc8b11e77e514d36
HOST=av1.baoson.net
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /admin/login)

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds).
DECLARED=()

MIGRATIONS=()
declare -gA MIG_OK=()
declare -gA MIG_NOTX_OK=()
declare -gA PGB_SKIP=()
SCHEDULE_ADDED=()
SCHEDULE_REMOVED=()
ENV_DEFAULT_OK=()
SCHEMA_REMOVED_OK=()
SCHEMA_REMOVED_NONE=
# nothing under resources/ changes in this range (git diff --name-status d62fc1a7 75e64e20); release 61's marker
# (quickText) is already in OLD, which the engine refuses as proof of a new build. The smoke still fetches app.js.
BUILD_DYNAMIC=()
BUILD_MARKERS=()
ONEOFFS_PRE=()
ONEOFFS=()

# the console host (tenancy.platform_host on prod; earlier release files curl its /login and expect 200)
REL_CONSOLE=website.baoson.net
REL_CONSOLE_RE='website\.baoson\.net'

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

# #1556, migrations 2134 (on prod since release 60): the column (type|null) and the CHECK (t/f validated, p when it allows paused)
SEEN_COL_SQL="select coalesce((select format_type(a.atttypid, a.atttypmod) || '|' || case when a.attnotnull then 'notnull' else 'null' end from pg_attribute a where a.attrelid = 'public.sites'::regclass and a.attname = 'last_admin_seen_at' and not a.attisdropped), 'none')"
STATUS_CHECK_SQL="select coalesce((select case when k.convalidated then 't' else 'f' end || case when pg_get_constraintdef(k.oid) like '%''paused''%' then 'p' else '-' end from pg_constraint k where k.conname = 'sites_status_check' and k.conrelid = 'public.sites'::regclass), 'none')"
PAUSED_SQL="select count(*) from sites where status = 'paused'"

# #1565: the website limit as Entitlement::tenantFeatureValue() reads it for customer `t`: its plan's sites.max
# grant held to 0…LIMIT_MAX as Entitlement::limitSql() does, else FeatureRegistry's default 1 (also for a customer
# in the trash, which Tenant's soft-delete scope does not find)
SITES_MAX_OF="coalesce((select case jsonb_typeof(pf.value) when 'number' then case when (pf.value)::numeric < 0.5 then 0 else trunc(least((pf.value)::numeric, 999999999))::bigint end when 'string' then case when (pf.value #>> '{}') ~ '^[[:space:]]*[+-]?([0-9]+([.][0-9]*)?|[.][0-9]+)([eE][+-]?[0-9]+)?[[:space:]]*\$' and pg_input_is_valid(pf.value #>> '{}', 'numeric') then case when (pf.value #>> '{}')::numeric < 0.5 then 0 else trunc(least((pf.value #>> '{}')::numeric, 999999999))::bigint end else 0 end else 0 end from plan_features pf where pf.plan_id = t.plan_id and pf.feature_key = 'sites.max' and t.deleted_at is null), 1)"
# the count at 75e64e20 (SiteLimit::counted(): not in the trash, no plan subscription active or pending) and at d62fc1a7
# (every website not in the trash)
COUNTED_NEW="(select count(*) from sites s where s.tenant_id = t.id and s.deleted_at is null and not exists (select 1 from subscriptions x where x.site_id = s.id and x.kind = 'plan' and x.status in ('pending', 'active')))"
COUNTED_OLD="(select count(*) from sites s where s.tenant_id = t.id and s.deleted_at is null)"
SITE_LIMIT_SQL="select count(*) filter (where n > m) || ' khách vượt, ' || count(*) filter (where n = m) || ' khách vừa đủ (cách đếm mới); ' || count(*) filter (where o > m) || ' khách vượt theo cách đếm cũ' from (select ${COUNTED_NEW} as n, ${COUNTED_OLD} as o, ${SITES_MAX_OF} as m from tenants t where t.deleted_at is null) a"
SITE_OVER_SQL="select count(*) from tenants t where t.deleted_at is null and ${COUNTED_NEW} > ${SITES_MAX_OF}"
# customers with more than one website waiting for its first payment (OpenCheckout's new cap counts these rows)
PENDING_MULTI_SQL="select count(*) from (select x.tenant_id from subscriptions x where x.kind = 'plan' and x.status = 'pending' and x.site_id is not null group by x.tenant_id having count(distinct x.site_id) > 1) a"
# pending first plans whose website TrialSiteGuard::fallBack() would pause when the plan expires (ExpireBilling) or
# its last checkout is cancelled (CheckoutCancellation): judge() takes an active website not in the trash, on a
# free plan, paying for no plan (active, past_due); refused when the customer's other open websites not paid up
# (status not paused, no active plan) reach sites.max, or by the owner's email claim. A claim's email is an HMAC, so
# the claim side counts any verified email claim made for another customer's website or for none (a superset of
# «claimed»); with no TRIAL_CLAIM_KEY any verified claim refuses («unchecked»). A customer with no owner is never
# refused by a claim.
PENDING_PAUSE_BASE="select count(*) from subscriptions x join sites s on s.id = x.site_id join tenants t on t.id = s.tenant_id where x.kind = 'plan' and x.status = 'pending' and s.status = 'active' and s.deleted_at is null and exists (select 1 from plans p where p.id = coalesce(s.plan_id, t.plan_id) and p.is_free) and not exists (select 1 from subscriptions y where y.site_id = s.id and y.kind = 'plan' and y.status in ('active', 'past_due')) and ((select count(*) from sites o where o.tenant_id = t.id and o.deleted_at is null and o.id <> s.id and o.status <> 'paused' and not exists (select 1 from subscriptions z where z.site_id = o.id and z.kind = 'plan' and z.status = 'active')) >= ${SITES_MAX_OF}"
PENDING_PAUSE_KEYED_SQL="${PENDING_PAUSE_BASE} or (t.owner_user_id is not null and exists (select 1 from trial_claims c where c.kind = 'email' and c.verified and (c.site_id is null or not exists (select 1 from sites w where w.id = c.site_id and w.tenant_id = t.id)))))"
PENDING_PAUSE_UNKEYED_SQL="${PENDING_PAUSE_BASE} or (t.owner_user_id is not null and exists (select 1 from trial_claims c where c.verified)))"

# #1548: a value is falsy as FeatureRegistry::read reads a boolean ((bool) of the decoded jsonb); a website's
# own override first, else its plan (the website's, else its customer's), else the registry default (true)
FALSY_JSONB="('false', '0', '\"\"', '\"0\"', 'null', '[]', '{}')"
INDEXABLE_OF_SITE="coalesce((select sf.value from site_features sf where sf.site_id = s.id and sf.feature_key = 'seo.indexable'), (select pf.value from plan_features pf where pf.plan_id = coalesce(s.plan_id, t.plan_id) and pf.feature_key = 'seo.indexable'))"
AV1_NOINDEX_SQL="select count(*) from sites s join tenants t on t.id = s.tenant_id join domains d on d.site_id = s.id where d.hostname = 'av1.baoson.net' and s.deleted_at is null and ${INDEXABLE_OF_SITE} in ${FALSY_JSONB}"

# #1553: the tools that make av1 print the banner, as ConsentBanner decides (ConsentNotices::tools(): enabled,
# a public id the tool's pattern accepts, a consent group; TrackingProviders), and the tracking setting stored
# as an object or list whose consent_mode is not off (`messenger` is no tool since d62fc1a7)
AV1_CONSENT_SQL="select count(*) from site_integrations i join domains d on d.site_id = i.site_id where d.hostname = 'av1.baoson.net' and i.enabled and i.public_id is not null and char_length(i.public_id) between 1 and 2048 and case i.provider when 'ga4' then i.public_id ~* '^G-[A-Z0-9]{6,}$' when 'clarity' then i.public_id ~* '^[a-z0-9]{6,}$' when 'meta' then i.public_id ~ '^[0-9]{10,20}$' when 'gads' then i.public_id ~* '^AW-[0-9]{6,}$' when 'tiktok' then i.public_id ~ '^C[A-Z0-9]{10,}$' when 'zalo' then i.public_id ~ '^[0-9]{8,}$' when 'gtm' then i.public_id ~* '^GTM-[A-Z0-9]{5,}$' when 'pinterest' then i.public_id ~ '^[0-9]{6,}$' when 'linkedin' then i.public_id ~ '^[0-9]{4,}$' when 'x_ads' then i.public_id ~* '^[a-z0-9]{5,}$' when 'snapchat' then i.public_id ~* '^[a-z0-9-]{8,}$' when 'reddit' then i.public_id ~* '^[at]2_[a-z0-9]+$' else false end and exists (select 1 from site_settings ss where ss.site_id = i.site_id and ss.group_name = 'tracking' and ss.key = 'config' and jsonb_typeof(ss.value) in ('object', 'array') and coalesce(ss.value->>'consent_mode', '') <> 'off')"
# #1559: the kind of av1's domain as SiteResolver reads it (a verified row; `subdomain` = a platform subdomain)
AV1_KIND_SQL="select coalesce((select kind from domains where hostname = 'av1.baoson.net' and verified_at is not null), 'none')"
# #1549: av1 addresses (default language) of pages and posts that exist but are not published
AV1_UNPUBLISHED_SQL="select r.path from routes r join entries e on e.id = r.entry_id join site_locales l on l.site_id = r.site_id and l.locale = r.locale and l.is_default join domains d on d.site_id = r.site_id where d.hostname = 'av1.baoson.net' and e.status in ('draft', 'pending', 'archived') and e.deleted_at is null order by r.id limit 5"

rel_count() { # rel_count <text> <string>: how many times the string occurs (not lines)
    { grep -oF -- "$2" <<< "$1" || true; } | grep -c . || true
}
rel_consent_post() { # rel_consent_post <body>: POST /_consent on av1 through the app, the final status code
    docker exec "${PREFIX}app" curl -s -m 10 -o /dev/null -w '%{http_code}' -X POST -H "Host: $HOST" \
        -H 'Content-Type: text/plain' --data-binary "$1" "http://localhost:80/_consent"
}
# #1563 (since release 60): the four mails queued encrypted, as each queued job's JSON names them (one job per line;
# "displayName" stays plain in an encrypted job too)
REL_MAIL_JOB_RE='"displayName":"App[\\]+Modules[\\]+Admin[\\]+Notifications[\\]+(EmailOtp|EmailChangeCode|ResetPasswordLink|MemberInvitation)Notification"'
# each call is cut off after 20 s, and a queue longer than REL_QUEUE_READ_MAX is never read whole: prod Valkey also holds
# sessions and cache, so step 0 must not stall it
rel_valkey() { timeout 20 docker exec "${PREFIX}valkey" valkey-cli "$@"; }
REL_QUEUE_READ_MAX=5000
rel_queue_len_ok() { # $1 db, $2 key, $3 LLEN|ZCARD: prints «chưa kiểm …» and fails when the queue is too long or unreadable
    local l
    l=$(rel_valkey -n "$1" "$3" "$2" 2>/dev/null) || { echo "chưa kiểm ($3 $2 không đọc được)"; return 1; }
    l=${l//[[:space:]]/}
    [[ "$l" =~ ^[0-9]+$ ]] || { echo "chưa kiểm ($3 $2 = '$l')"; return 1; }
    [ "$l" -le "$REL_QUEUE_READ_MAX" ] || { echo "chưa kiểm ($2 có $l việc, quá ${REL_QUEUE_READ_MAX} nên không đọc)"; return 1; }
}
rel_queued_mails() { # how many jobs of those mails wait in Valkey (ready, delayed or reserved), read-only; «chưa kiểm» on any error
    local err="$STATE/valkey-read.err" dbs db keys k t c n=0
    dbs=$(rel_valkey INFO keyspace 2>"$err") || { echo "chưa kiểm (valkey-cli INFO: $(tr '\n' ' ' < "$err"))"; return 0; }
    for db in $(sed -nE 's/^db([0-9]+):.*/\1/p' <<< "$dbs"); do
        keys=$(rel_valkey -n "$db" --scan --pattern '*queues:*' 2>"$err") || { echo "chưa kiểm (SCAN db $db: $(tr '\n' ' ' < "$err"))"; return 0; }
        while IFS= read -r k; do
            [ -n "$k" ] || continue
            t=$(rel_valkey -n "$db" TYPE "$k" 2>"$err") || { echo "chưa kiểm (TYPE $k: $(tr '\n' ' ' < "$err"))"; return 0; }
            case "${t//[[:space:]]/}" in
                list) rel_queue_len_ok "$db" "$k" LLEN || return 0
                      c=$(rel_valkey -n "$db" LRANGE "$k" 0 -1 2>"$err") || { echo "chưa kiểm (LRANGE $k: $(tr '\n' ' ' < "$err"))"; return 0; } ;;
                zset) rel_queue_len_ok "$db" "$k" ZCARD || return 0
                      c=$(rel_valkey -n "$db" ZRANGE "$k" 0 -1 2>"$err") || { echo "chưa kiểm (ZRANGE $k: $(tr '\n' ' ' < "$err"))"; return 0; } ;;
                *) continue ;;
            esac
            n=$(( n + $(grep -cE -- "$REL_MAIL_JOB_RE" <<< "$c" || true) ))
        done <<< "$keys"
    done
    echo "$n"
}
# #1566 (since release 62): how many times the cookie dialog's «Đang dùng» lines (themes/default/partials/consent.blade.php:54) name
# the Messenger tool; 0 when av1 prints no banner
rel_dialog_messenger() {
    { grep -oE 'class="sf-cookie-dlg__use">[^<]*' <<< "$1" || true; } | grep -cF 'Facebook Messenger Chat' || true
}
# #1560: the guest login page's app.js (a guest page: no session, nothing written)
REL_UA='Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36'
rel_get() { curl -s --compressed -m 15 --retry 2 --retry-delay 3 -A "$REL_UA" "$@"; }

release_before() { # read-only, step 0, old code serving
    # the smoke expects both switches still off: read them here too, so a switch turned on since release 60 stops
    # the run before anything changes instead of at step 8 with the new code live
    local sw
    sw=$(art config:show trial.idle_pause_enabled 2>&1) || die "config:show lỗi: ${sw}"
    expect "tạm dừng website dùng thử bỏ không đang tắt trước khi lên" "$(grep -cE 'trial\.idle_pause_enabled[ .]+false' <<<"$sw" || true)" "1"
    sw=$(art config:show signup.enabled 2>&1) || die "config:show lỗi: ${sw}"
    expect "đăng ký khách hàng đang tắt trước khi lên" "$(grep -cE 'signup\.enabled[ .]+false' <<<"$sw" || true)" "1"
    # #1565: a paused trial website reopens on sign-in only under the new guard; none is paused (the smoke expects 0)
    expect "không website nào tạm dừng trước khi lên" "$(q "$PAUSED_SQL")" "0"
    # #1565, printed only: the new count leaves out websites paid up or waiting for a first payment, so it never
    # exceeds the old one. A customer over it keeps every website as it is; it gets no new website (only staff
    # going past the limit in the console's «Tạo website», recorded); a trial website of its own that falls back (an
    # unpaid first plan, a plan stopped) or a paused one signed into is paused or stays paused while its other open
    # websites not paid up fill the limit (TrialSiteGuard counts open ones only)
    local over k pp
    over=$(q "$SITE_OVER_SQL")
    [[ "$over" =~ ^[0-9]+$ ]] || die "đếm khách vượt giới hạn website không ra số: '$over'"
    note "giới hạn website (sites.max): $(q "$SITE_LIMIT_SQL")"
    [ "$over" = 0 ] || note "${over} khách đã vượt giới hạn: sau khi lên không website nào của họ bị đóng; họ không tạo thêm website được (trừ nhân viên «Tạo website» vượt giới hạn, có ghi lại); khi các website đang mở chưa trả tiền khác của họ đã đủ giới hạn, website dùng thử hết gói hoặc đơn đầu không trả sẽ tạm dừng thay vì về dùng thử, website đang tạm dừng không mở lại khi đăng nhập"
    # OpenCheckout refuses only a new pending plan; rows already there are left as they are (no constraint)
    note "khách có hơn một website chờ trả gói lần đầu (bản mới chỉ chặn đơn mới, không đụng dòng cũ): $(q "$PENDING_MULTI_SQL")"
    # the claim side depends on whether TRIAL_CLAIM_KEY is set (TrialClaims::configured() at 75e64e20; only 0/1 is printed)
    k=$(art tinker --execute='echo \App\Modules\Shared\Support\Cast::string(config("billing.trial_claim_keys.current.key")) !== "" ? 1 : 0;' 2>&1 | tail -1 || true)
    k=${k//[[:space:]]/}
    case "$k" in
        1) pp=$(q "$PENDING_PAUSE_KEYED_SQL") ;;
        0) pp=$(q "$PENDING_PAUSE_UNKEYED_SQL") ;;
        *) note "không đọc được TRIAL_CLAIM_KEY có đặt hay không ('$k'): đếm theo cách rộng hơn (khoá chưa đặt)"
           pp=$(q "$PENDING_PAUSE_UNKEYED_SQL") ;;
    esac
    [[ "$pp" =~ ^[0-9]+$ ]] || die "đếm gói chờ trả lần đầu sẽ bị tạm dừng không ra số: '$pp'"
    [ "$pp" = 0 ] || die "${pp} gói chờ trả lần đầu (hết hạn trong vòng 28 ngày) mà bản mới sẽ TẠM DỪNG website khi gói hết hạn hoặc đơn bị huỷ, thay vì cho về dùng thử: hỏi phòng TT trước khi lên"
    echo "OK   gói chờ trả lần đầu mà bản mới sẽ tạm dừng website (khách hết chỗ hoặc lượt dùng thử đã dùng) = 0"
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
    # #1548: what the smoke compares av1's robots.txt and home page noindex with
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
    note "công cụ av1 đã bật mà phải hỏi đồng ý (thanh cookie có khi > 0): $n"
    # #1559: a platform subdomain gets `s` in the banner's config
    s=$(q "$AV1_KIND_SQL")
    [[ "$s" =~ ^(subdomain|custom)$ ]] || die "loại tên miền av1.baoson.net (đã xác minh) không ra subdomain hay custom: '$s'"
    printf '%s\n' "$s" > "$STATE/av1-domain-kind"
    note "loại tên miền av1.baoson.net: $s (subdomain = cấu hình thanh cookie có s = 1)"
    # #1563: a job of these mails, plain or encrypted, runs on either code (CallQueuedHandler reads `O:` as is, decrypts any other)
    note "việc gửi thư mã đăng nhập, mã đổi email, liên kết đặt lại mật khẩu, lời mời thành viên đang chờ trong hàng đợi (chỉ báo; vẫn chạy sau khi lên): $(rel_queued_mails)"
    # #1549: an av1 address that exists but is not published, 404 now for a guest
    while IFS= read -r p; do
        [ -n "$p" ] || continue
        [[ "$p" =~ ^/[A-Za-z0-9/_.~%-]*$ ]] || continue
        if [ "$(code "$p" '%{http_code}')" = 404 ]; then found=$p; break; fi
    done <<< "$(q "$AV1_UNPUBLISHED_SQL")"
    printf '%s\n' "$found" > "$STATE/av1-unpublished"
    note "địa chỉ av1 chưa công khai, khách nhận 404 lúc này: $found"
}

release_smoke() {
    local n out h p v sx
    need_state by-status-before 0
    need_state einvoices-before 0
    for p in av1-noindex av1-robots av1-home-noindex av1-consent-tools av1-domain-kind av1-unpublished; do need_state "$p" 0; done
    n=$(curl -s -m 15 -o /dev/null -w '%{http_code}' "https://${HOST}/admin/login" || true)
    expect "trang đăng nhập quản trị av1 trả lời" "${n}" "200"
    # #1560: /admin/login is a guest page on layouts.auth (Login.php:32: no top bar, so no search field to look for);
    # the app.js it links holds the new top-bar code and names the quick-results chunk, served like every build file
    h=$(rel_get "https://${HOST}/admin/login" || true)
    p=$({ grep -oE '/build/assets/app-[A-Za-z0-9_-]+\.js' <<<"$h" || true; } | head -1)
    [ -n "$p" ] || die "trang đăng nhập quản trị av1 không gắn tệp app-….js của bản build"
    out=$(rel_get "https://${HOST}${p}" || true)
    expect "app.js của trang đăng nhập (${p}) có mã ô tìm kiếm mới (quickText)" "$([ "$(rel_count "$out" 'quickText')" -ge 1 ] && echo 1 || echo 0)" "1"
    v=$({ grep -oE 'admin-search-quick-[A-Za-z0-9_-]+\.js' <<<"$out" || true; } | head -1)
    [ -n "$v" ] || die "app.js (${p}) không gọi phần «Kết quả nhanh» (admin-search-quick-….js)"
    n=$(rel_get -o /dev/null -w '%{http_code}' "https://${HOST}/build/assets/${v}" || true)
    expect "phần «Kết quả nhanh» tải được (/build/assets/${v})" "${n}" "200"
    out=$(rel_get "https://${HOST}/build/assets/${v}" || true)
    expect "phần «Kết quả nhanh» gửi yêu cầu kèm X-Requested-With" "$([ "$(rel_count "$out" 'X-Requested-With')" -ge 1 ] && echo 1 || echo 0)" "1"
    note "chưa kiểm: tìm khi đã đăng nhập (gõ «Gi» ở ô tìm trên thanh trên cùng → danh sách «Kết quả nhanh», /admin/search/quick trả 200 JSON) cần một phiên quản trị; anh thử tay trên av1 sau khi lên"
    # #1565: the console's customer list (Platform\Tenants\Index → CustomerDirectory::page, first page, no search: SELECTs
    # only) and, for each customer on it, the new count and the limit the customer page, the site wizard and
    # ProvisionSite read (SiteLimit::counted(), ::max(): SELECTs). One fresh artisan process (the code on disk), in a
    # READ ONLY transaction that is rolled back. Prints: Billing's count bound (1), rows, customers, the rows' counts
    out=$(art tinker --execute='use App\Modules\Admin\Support\Customers\CustomerDirectory as D; use App\Modules\Tenancy\Entitlement\SiteLimit as L; use App\Modules\Shared\Contracts\SitePlanHolder as H; use Illuminate\Support\Facades\DB; DB::beginTransaction(); try { DB::statement("set transaction read only"); $p = app(D::class)->page("", "", [], 10, "", ""); $l = app(L::class); $c = 0; foreach ($p["rows"] as $t) { $c += $l->counted((int) $t->id); $l->max((int) $t->id); } echo "ok ", (int) app()->bound(H::class), " ", count($p["rows"]), " ", $p["counts"]["groups"]["all"], " ", $c; } finally { DB::rollBack(); }' 2>&1 | tail -1 || true)
    # printed before the check so that a stop here shows what tinker said (a step-8 stop cannot be rerun with an edited file)
    note "tinker (danh sách khách hàng): $(tail -3 <<<"$out" | tr '\n' ' ')"
    expect "danh sách khách hàng của trang điều hành và số website tính vào giới hạn của từng khách đọc được (chỉ đọc)" "$(grep -cE '^ok 1 ([0-9]|10) [0-9]+ [0-9]+ *$' <<<"$out" || true)" "1"
    note "trang đầu danh sách khách hàng: ${out#ok 1 } (dòng, tổng khách, tổng website tính vào giới hạn của các dòng)"
    note "chưa kiểm: trang điều hành → Khách hàng → một khách (thẻ website «N / giới hạn»), hộp đổi gói và «Tạo website» cần phiên đăng nhập; anh mở sau khi lên, số website không tính website đã trả tiền hoặc đang chờ trả lần đầu"
    n=$(curl -s -m 15 -o /dev/null -w '%{http_code}' "https://${HOST}/admin/content" || true)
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
    # #1556: what release 60's step 4 left (2134), and nothing paused since
    expect "sites.last_admin_seen_at có, timestamptz, được để trống" "$(q "$SEEN_COL_SQL")" "timestamp with time zone|null"
    expect "ràng buộc trạng thái website nhận paused và đã VALIDATE" "$(q "$STATUS_CHECK_SQL")" "tp"
    expect "không website nào tạm dừng" "$(q "$PAUSED_SQL")" "0"
    out=$(art config:show trial.idle_pause_enabled 2>&1) || die "config:show lỗi: ${out}"
    expect "tạm dừng website dùng thử bỏ không đang tắt (TRIAL_IDLE_PAUSE_ENABLED)" "$(grep -cE 'trial\.idle_pause_enabled[ .]+false' <<<"$out" || true)" "1"
    # --dry-run only reads (count(): SELECTs); every website counts its idle days from release 60's step 4
    out=$(art billing:pause-idle-trials --dry-run 2>&1) || die "billing:pause-idle-trials --dry-run lỗi: ${out}"
    expect "billing:pause-idle-trials --dry-run chạy được, không website nào sẽ bị tạm dừng" "$(grep -cF 'Dry run: 0 idle trial website(s) would be paused now (pausing is off).' <<<"$out" || true)" "1"
    # #1552/#1557: sign-up stays shut (SIGNUP_HOST blank, SIGNUP_ENABLED false): the new routes are inside the same host block
    out=$(art route:list --name=signup. 2>&1) || die "route:list lỗi: ${out}"
    expect "không có đường nào của trang đăng ký khách hàng" "$(grep -cF "doesn't have any routes matching" <<<"$out" || true)" "1"
    out=$(art config:show signup.enabled 2>&1) || die "config:show lỗi: ${out}"
    expect "đăng ký khách hàng đang tắt" "$(grep -cE 'signup\.enabled[ .]+false' <<<"$out" || true)" "1"
    # #1554: the quick search route is there, behind the admin's sign-in; a guest (no session, no sign-in here)
    # gets the redirect every admin guest gets (redirectGuestsTo; shouldRenderJsonWhen covers api/* only), never JSON
    out=$(art route:list --name=admin.search.quick -v 2>&1) || die "route:list lỗi: ${out}"
    expect "có đường tìm nhanh của quản trị (GET|HEAD admin/search/quick)" "$(grep -cE '^ *GET\|HEAD +admin/search/quick ' <<<"$out" || true)" "1"
    expect "đường tìm nhanh đi qua bước đăng nhập (Authenticate)" "$(grep -cE 'Illuminate\\Auth\\Middleware\\Authenticate *$' <<<"$out" || true)" "1"
    n=$(curl -s -m 15 -o /dev/null -H 'Accept: application/json' -w '%{http_code} %{redirect_url}' "https://${HOST}/admin/search/quick?q=ab" || true)
    expect "khách gọi tìm nhanh (không phiên) nhận chuyển hướng, không có JSON" "${n%% *}" "302"
    v=${n#* }
    expect "khách gọi tìm nhanh được chuyển sang trang đăng nhập quản trị" "${v#http*://}" "${HOST}/admin/login"
    # #1561: the console's quick search, on the console host behind the operator stack; a guest goes to the
    # console's sign-in (redirectGuestsTo: the platform host → platform.login), never JSON
    out=$(art route:list --name=platform.search.quick -v 2>&1) || die "route:list lỗi: ${out}"
    expect "có đường tìm nhanh của trang điều hành (GET|HEAD ${REL_CONSOLE}/search/quick)" "$(grep -cE "^ *GET\\|HEAD +${REL_CONSOLE_RE}/search/quick platform\\.search\\.quick " <<<"$out" || true)" "1"
    expect "đường tìm nhanh của trang điều hành đi qua bước đăng nhập (Authenticate)" "$(grep -cE 'Illuminate\\Auth\\Middleware\\Authenticate *$' <<<"$out" || true)" "1"
    expect "đường tìm nhanh của trang điều hành chỉ cho người điều hành (EnsurePlatformAccess)" "$(grep -cE 'App\\Modules\\Rbac\\Http\\Middleware\\EnsurePlatformAccess *$' <<<"$out" || true)" "1"
    n=$(curl -s -m 15 -o /dev/null -H 'Accept: application/json' -w '%{http_code} %{redirect_url}' "https://${REL_CONSOLE}/search/quick?q=ab" || true)
    expect "khách gọi tìm nhanh trang điều hành (không phiên) nhận chuyển hướng, không có JSON" "${n%% *}" "302"
    v=${n#* }
    expect "khách gọi tìm nhanh trang điều hành được chuyển sang trang đăng nhập của nó" "${v#http*://}" "${REL_CONSOLE}/login"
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
    # #1566: whatever av1 had on, the dialog names no Messenger tool now
    expect "hộp thoại cookie av1 không nêu «Facebook Messenger Chat»" "$(rel_dialog_messenger "$h")" "0"
    if [ "$(cat "$STATE/av1-consent-tools")" != 0 ]; then
        expect "trang chủ av1 có thanh cookie (ẩn, sf-consent.js mở)" "$(rel_count "$h" 'data-sf-consent-bar hidden>')" "1"
        expect "nút «Từ chối» (thanh và hộp thoại)" "$(rel_count "$h" 'data-sf-consent-do="reject">')" "2"
        expect "nút «Tùy chọn» của thanh" "$(rel_count "$h" 'data-sf-consent-do="options"')" "1"
        expect "nút «Đồng ý tất cả» (thanh và hộp thoại)" "$(rel_count "$h" 'data-sf-consent-do="accept">')" "2"
        expect "chân trang có «Cài đặt cookie»" "$(rel_count "$h" 'data-sf-consent-open')" "1"
        # #1555 + #1559: the dialog's config as consent.blade.php encodes it: l, v, p, g, no `c` (av1.baoson.net is
        # not `www.` + a domain of av1's own), and `s` = 1 exactly when av1's domain is a platform subdomain
        sx=
        [ "$(cat "$STATE/av1-domain-kind")" != subdomain ] || sx=',&quot;s&quot;:1'
        v=$(grep -oE 'data-sf-consent="[^"]*"' <<<"$h" || true)
        expect "hộp thoại có đúng một cấu hình data-sf-consent" "$(grep -c . <<<"$v" || true)" "1"
        expect "cấu hình có l, v, p = /_consent, g, không có c${sx:+, có s = 1}" "$(grep -cE '^data-sf-consent="\{&quot;l&quot;:&quot;[a-z]{2,3}(-[A-Za-z0-9]{2,8})?&quot;,&quot;v&quot;:&quot;[A-Za-z0-9._-]{1,64}&quot;,&quot;p&quot;:&quot;/_consent&quot;,&quot;g&quot;:\[[^]]*\]'"${sx}"'\}"$' <<<"$v" || true)" "1"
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
