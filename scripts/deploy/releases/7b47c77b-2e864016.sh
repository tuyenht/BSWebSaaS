# Release file: prod 7b47c77b → 2e864016 (main on 16/12, the merge of #1584). Data checks only; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/7b47c77b-2e864016.sh
# Runs after 75e64e20-7b47c77b.sh (step 0 stops unless prod is at 7b47c77b).
# Range (release 65):
#   feat(editor): a page made only of text opens in «Soạn thảo», its page band kept first (#1577): Editor.php,
#     EntryProseBody, the editor views and the lazy builder chunk (resources/js/admin-builder.js, loaded through
#     admin-lazy.js). No schema, no data step.
#   feat(cms): page kind on entries; a page's layout follows its kind (#1582): migrations 2136 (below); the
#     storefront draws a page by its kind (EntryPage.php:180: legal → page-toc, any other kind or none → page),
#     no longer by its template_override; a post still follows its template_override. PageKind enum, the cast on
#     Entry, «Nhân bản» keeps a page's kind.
#   fix(editor): labels «Băng tiêu đề trang» and «Đoạn văn» (#1584): lang/*.json only.
#   chore(deploy): the release 64 file (#1576).
# Migrations (raw SQL, so each has its MIG_OK line; reviewed in #1582 by Opus twice and Fable 5.2):
#   - 2136_000000, in one transaction with SET LOCAL lock_timeout 3 s: ADD COLUMN IF NOT EXISTS entries.page_kind
#     varchar(20) NULL (no default: no row is rewritten), then entries_page_kind_check (NULL, or a page with one of
#     home, standard, about, service, contact, legal) added NOT VALID when absent. ACCESS EXCLUSIVE on entries
#     until the commit: one lock wait of up to 3 s.
#   - 2136_000100 ($withinTransaction = false): stops unless the role is superuser or BYPASSRLS; marks every page
#     with template_override = 'page-toc' and no kind as legal (trashed ones too; template_override and updated_at
#     untouched), by id in chunks of 1000, each UPDATE its own transaction with lock_timeout 3 s; then VALIDATE
#     CONSTRAINT entries_page_kind_check (SHARE UPDATE EXCLUSIVE: reads and writes go on), lock_timeout 3 s.
#   On a lock timeout the engine tries a file 3 times in all, 20 s apart.
# PgBouncer: restarts after 2136_000000 (new column); 2136_000100 changes no column: PGB_SKIP.
# Schema snapshot: step 4 only adds col|entries|page_kind|character varying(20)|null and
#   con|entries|entries_page_kind_check|c|validated; VALIDATE matches the engine's shrink pattern, so the reason is
#   in SCHEMA_REMOVED_NONE (step 0 stops unless neither the column nor the constraint exists yet).
# Schedule: unchanged. Env: no new key. Config, routes: unchanged. Assets: admin-builder.js (BUILD_DYNAMIC; the
#   smoke reads its new code in the chunk app.js names).
# Step 0: release 64's standing checks (both switches, no website paused, the billing gates, the AI writing guide
#   check, the platform outbox gate; av1's noindex, robots.txt, home page noindex, consent tools, domain kind; the
#   queued jobs of the four encrypted mails, printed; an unpublished av1 address that answers 404 to a guest).
#   Release 64's transition checks (pg_trgm, no relation named like the new index, domains count, websites found by
#   address) are dropped: 2135 is on prod since release 64. New:
#   - a stop unless entries.page_kind and entries_page_kind_check do not exist yet;
#   - printed and kept for step 4: the pages with template_override = 'page-toc', outside and inside the trash;
#   - kept for the smoke: the contents links av1's /chinh-sach-bao-mat draws now (old code, through the app).
# Step 4 (release_schema): the column (varchar(20), nullable), the constraint validated, no page-toc page left
#   without a kind, and at least as many legal pages as step 0 counted page-toc pages. That last line stops step 4
#   (migrated, old code serving, which never reads page_kind) if a page-toc page is deleted for good or moved off
#   page-toc between step 0 and step 4 (entries:purge-trash runs daily at 00:00 UTC: do not run across it).
# Smoke also: release 64's standing checks (the 2134 facts, both switches and the dry run, sign-up off, both
#   quick-search routes behind Authenticate with a guest's 302 to its host's sign-in, POST /_consent 422, the bar
#   and its config with the domain kind, robots.txt as at step 0, /admin/login's app.js and its quick-search chunk,
#   av1's cookie dialog naming no «Facebook Messenger Chat», the console's customer list and website limit count by
#   tinker, the console's website search by tinker, billing:roll/renew/expire with nothing to do); 2135's index
#   definition, valid (a cheap standing line: AuditLogIndexesTest pins it). Release 64's index plan, scan count and
#   its «chưa kiểm» console search line are dropped. New:
#   - #1577: app.js names the admin-builder chunk, served 200, holding the band code (proseHead);
#   - #1582: the column and the constraint again; printed only: page-toc pages without a kind (old code could add
#     one between step 4 and step 7) and the legal pages; av1's /chinh-sach-bao-mat draws at least 2 contents links,
#     through the app and through the public address, when step 0 counted at least 2 (else «chưa kiểm»);
#   - «chưa kiểm» (needs an admin session): the page editor on Chính sách bảo mật.
# Rollback: code only. The column and the CHECK stay; the code at 7b47c77b never names page_kind and draws a page
#   by its template_override, which 2136 leaves as it is. The release writes no row outside 2136.
# shellcheck shell=bash disable=SC2034
OLD=7b47c77b53c0c00ae72463cf4e8b0f8d758e7105
TARGET=2e864016492f00b1310a990ba8458e99fae0cff9
HOST=av1.baoson.net
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /admin/login)

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds).
DECLARED=(migration)

MIGRATIONS=(
    2136_01_01_000000_add_page_kind_to_entries
    2136_01_01_000100_mark_contents_pages_legal_and_validate_page_kind
)
declare -gA MIG_OK=(
    [2136_01_01_000000_add_page_kind_to_entries]="nullable varchar(20) column on entries, no default, and entries_page_kind_check added NOT VALID; one transaction, lock_timeout 3 s; reviewed in #1582 (Opus 5.5 twice, Fable 5.2)"
    [2136_01_01_000100_mark_contents_pages_legal_and_validate_page_kind]="UPDATE page_kind = 'legal' on pages with template_override = 'page-toc' and no kind, by id in chunks of 1000 (each its own transaction, lock_timeout 3 s), then VALIDATE CONSTRAINT entries_page_kind_check (SHARE UPDATE EXCLUSIVE, lock_timeout 3 s); stops unless the role sees every row; reviewed in #1582"
)
declare -gA MIG_NOTX_OK=(
    [2136_01_01_000100_mark_contents_pages_legal_and_validate_page_kind]="no column change: batched UPDATE of page_kind (a handful of pages) and VALIDATE CONSTRAINT; the column comes in 2136_000000, before it, with its own PgBouncer restart"
)
declare -gA PGB_SKIP=(
    [2136_01_01_000100_mark_contents_pages_legal_and_validate_page_kind]="UPDATE and VALIDATE only, no column change"
)
SCHEDULE_ADDED=()
SCHEDULE_REMOVED=()
ENV_DEFAULT_OK=()
SCHEMA_REMOVED_OK=()
SCHEMA_REMOVED_NONE="2136_000100 validates entries_page_kind_check, which 2136_000000 adds NOT VALID in this release (step 0 stops unless neither the column nor the constraint exists): the snapshot only gains col|entries|page_kind|character varying(20)|null and con|entries|entries_page_kind_check|c|validated"
# #1577 changes the page builder, a lazy chunk app.js loads through admin-lazy.js (bsBuilder); the engine checks it
# is still a dynamic entry of the manifest, and the smoke reads its new code (proseHead) in the chunk served.
BUILD_DYNAMIC=(resources/js/admin-builder.js)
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

# #1573 (since release 64): the index's definition and state (none = no index of that name)
REL_IDX=domains_hostname_lower_trgm_index
REL_IDX_DEF="CREATE INDEX ${REL_IDX} ON public.domains USING gin (lower((hostname)::text) gin_trgm_ops)"
IDX_DEF_SQL="select coalesce((select pg_get_indexdef(x.indexrelid) || '|' || case when x.indisvalid and x.indisready then 'valid' else 'INVALID' end from pg_index x where x.indexrelid = to_regclass('public.${REL_IDX}')), 'none')"
# the live websites SiteDirectory's address lookup finds for «baoson.net» (lower(hostname::text) LIKE '%…%', the
# website not in the trash): a lower bound of what matches() and matchCountUpTo() find (they also look in names)
REL_SEARCH=baoson.net
SEARCH_BY_HOST_SQL="select count(distinct s.id) from domains d join sites s on s.id = d.site_id where s.deleted_at is null and lower(d.hostname::text) like '%${REL_SEARCH}%'"

# #1582, migrations 2136: the column (type|null), the constraint (validated or NOT-VALID; none = absent), the pages
# 2136_000100 marks (outside and inside the trash), those it would have left without a kind, and the legal pages
KIND_COL_SQL="select coalesce((select format_type(a.atttypid, a.atttypmod) || '|' || case when a.attnotnull then 'notnull' else 'null' end from pg_attribute a where a.attrelid = 'public.entries'::regclass and a.attname = 'page_kind' and not a.attisdropped), 'none')"
KIND_CHECK_SQL="select coalesce((select case when k.convalidated then 'validated' else 'NOT-VALID' end from pg_constraint k where k.conname = 'entries_page_kind_check' and k.conrelid = 'public.entries'::regclass), 'none')"
TOC_PAGES_SQL="select count(*) filter (where deleted_at is null) || ' ' || count(*) filter (where deleted_at is not null) from entries where type = 'page' and template_override = 'page-toc'"
TOC_UNKINDED_SQL="select count(*) from entries where type = 'page' and template_override = 'page-toc' and page_kind is null"
LEGAL_SQL="select count(*) from entries where type = 'page' and page_kind = 'legal'"
# av1's privacy page and one link of its contents list (themes/default/layouts/page-toc.blade.php:41)
REL_TOC_PATH=/chinh-sach-bao-mat
REL_TOC_LINK='<a class="sf-doc__toc-link" href="#'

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
    # #1582: 2136 adds the column and its CHECK from nothing (SCHEMA_REMOVED_NONE rests on the CHECK being new)
    expect "chưa có cột entries.page_kind" "$(q "$KIND_COL_SQL")" "none"
    expect "chưa có ràng buộc entries_page_kind_check" "$(q "$KIND_CHECK_SQL")" "none"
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
    # #1582: the pages 2136_000100 will mark as legal texts (step 4 counts the legal pages against this)
    s=$(q "$TOC_PAGES_SQL")
    [[ "$s" =~ ^[0-9]+\ [0-9]+$ ]] || die "đếm trang page-toc không ra hai số: '$s'"
    printf '%s\n' "$(( ${s% *} + ${s#* } ))" > "$STATE/toc-pages"
    note "trang dùng bố cục có mục lục (page-toc): ${s% *} ngoài thùng rác, ${s#* } trong thùng rác (2136 ghi chúng là văn bản pháp lý; bước 4 đếm lại)"
    # #1582: what the smoke expects of av1's privacy page (its contents list, drawn now by template_override)
    s=$(page "$REL_TOC_PATH") || die "không gọi được ${REL_TOC_PATH} của av1"
    rel_count "$s" "$REL_TOC_LINK" > "$STATE/av1-toc-links"
    note "mục lục của ${REL_TOC_PATH} trên av1 lúc này có $(cat "$STATE/av1-toc-links") mục (bước 8 cần ít nhất 2 khi lúc này có từ 2)"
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

release_schema() { # step 4, right after the migrations (old code serving)
    local n w
    need_state toc-pages 0
    expect "cột entries.page_kind có, varchar(20), được để trống" "$(q "$KIND_COL_SQL")" "character varying(20)|null"
    expect "ràng buộc entries_page_kind_check đã VALIDATE" "$(q "$KIND_CHECK_SQL")" "validated"
    expect "trang page-toc chưa có loại (2136 bỏ sót)" "$(q "$TOC_UNKINDED_SQL")" "0"
    n=$(q "$LEGAL_SQL")
    [[ "$n" =~ ^[0-9]+$ ]] || die "đếm trang văn bản pháp lý không ra số: '$n'"
    w=$(cat "$STATE/toc-pages")
    # printed only: a page-toc page emptied from the trash or moved to another template between step 0 and here
    # (the nightly purge-trash at 00:00 UTC, an admin) lowers it, and a stop here could neither resume (the file is
    # pinned) nor restart (step 0 stops once the column exists); the line above is the real check
    note "trang văn bản pháp lý: ${n} (trang page-toc ở bước 0: ${w})"
}

release_smoke() {
    local n out h p v sx r c w b t
    need_state by-status-before 0
    need_state einvoices-before 0
    for p in av1-noindex av1-robots av1-home-noindex av1-consent-tools av1-domain-kind av1-unpublished av1-toc-links; do need_state "$p" 0; done
    n=$(curl -s -m 15 -o /dev/null -w '%{http_code}' "https://${HOST}/admin/login" || true)
    expect "trang đăng nhập quản trị av1 trả lời" "${n}" "200"
    # #1560: /admin/login is a guest page on layouts.auth (Login.php:32: no top bar, so no search field to look for);
    # the app.js it links holds the new top-bar code and names the quick-results chunk, served like every build file
    h=$(rel_get "https://${HOST}/admin/login" || true)
    p=$({ grep -oE '/build/assets/app-[A-Za-z0-9_-]+\.js' <<<"$h" || true; } | head -1)
    [ -n "$p" ] || die "trang đăng nhập quản trị av1 không gắn tệp app-….js của bản build"
    out=$(rel_get "https://${HOST}${p}" || true)
    expect "app.js của trang đăng nhập (${p}) có mã ô tìm kiếm mới (quickText)" "$([ "$(rel_count "$out" 'quickText')" -ge 1 ] && echo 1 || echo 0)" "1"
    # #1577: the page builder chunk app.js names (admin-lazy.js: bsBuilder)
    b=$({ grep -oE 'admin-builder-[A-Za-z0-9_-]+\.js' <<<"$out" || true; } | head -1)
    v=$({ grep -oE 'admin-search-quick-[A-Za-z0-9_-]+\.js' <<<"$out" || true; } | head -1)
    [ -n "$v" ] || die "app.js (${p}) không gọi phần «Kết quả nhanh» (admin-search-quick-….js)"
    n=$(rel_get -o /dev/null -w '%{http_code}' "https://${HOST}/build/assets/${v}" || true)
    expect "phần «Kết quả nhanh» tải được (/build/assets/${v})" "${n}" "200"
    out=$(rel_get "https://${HOST}/build/assets/${v}" || true)
    expect "phần «Kết quả nhanh» gửi yêu cầu kèm X-Requested-With" "$([ "$(rel_count "$out" 'X-Requested-With')" -ge 1 ] && echo 1 || echo 0)" "1"
    [ -n "$b" ] || die "app.js (${p}) không gọi phần trình dựng trang (admin-builder-….js)"
    n=$(rel_get -o /dev/null -w '%{http_code}' "https://${HOST}/build/assets/${b}" || true)
    expect "phần trình dựng trang tải được (/build/assets/${b})" "${n}" "200"
    out=$(rel_get "https://${HOST}/build/assets/${b}" || true)
    expect "phần trình dựng trang có mã giữ băng tiêu đề của trang chỉ có chữ (proseHead)" "$([ "$(rel_count "$out" 'proseHead')" -ge 1 ] && echo 1 || echo 0)" "1"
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
    # #1573 (since release 64): the index as release 64 left it
    expect "chỉ mục ${REL_IDX} có, đúng định nghĩa, hợp lệ" "$(q "$IDX_DEF_SQL")" "${REL_IDX_DEF}|valid"
    # the console's website search (Platform\Search → WebsiteSource → SiteDirectory::matches(), ::matchCountUpTo() with
    # AdminSearch::CAP = 100; SELECTs only), one fresh artisan process, in a READ ONLY transaction that is rolled back.
    # Prints: rows of the first page (at most 5), the count up to 101
    n=$(q "$SEARCH_BY_HOST_SQL")
    [[ "$n" =~ ^[0-9]+$ ]] || die "đếm website có địa chỉ chứa «${REL_SEARCH}» không ra số: '$n'"
    out=$(art tinker --execute='use App\Modules\Admin\Support\Sites\SiteDirectory as S; use Illuminate\Support\Facades\DB; DB::beginTransaction(); try { DB::statement("set transaction read only"); $d = app(S::class); $m = $d->matches("baoson.net", 5); echo "ok ", count($m["rows"]), " ", $d->matchCountUpTo("baoson.net", 100); } finally { DB::rollBack(); }' 2>&1 || true)
    # printed before the check so that a stop here shows what tinker said (a step-8 stop cannot be rerun with an edited file)
    note "tinker (tìm website «${REL_SEARCH}»): $(tail -3 <<<"$out" | tr '\n' ' ')"
    out=$(tail -1 <<<"$out")
    expect "tìm website của trang điều hành chạy được (chỉ đọc)" "$(grep -cE '^ok [0-5] [0-9]+ *$' <<<"$out" || true)" "1"
    r=$(cut -d' ' -f2 <<<"$out"); c=$(cut -d' ' -f3 <<<"$out"); c=${c//[[:space:]]/}
    if [ "$n" -ge 1 ]; then
        w=$(( n < 5 ? n : 5 )); v=$(( n < 101 ? n : 101 ))
        expect "tìm «${REL_SEARCH}» ra ít nhất ${w} website ở trang đầu (được ${r})" "$([ "$r" -ge "$w" ] && echo 1 || echo 0)" "1"
        expect "đếm «${REL_SEARCH}» ít nhất ${v} (được ${c})" "$([ "$c" -ge "$v" ] && echo 1 || echo 0)" "1"
    else
        note "chưa kiểm: không website đang dùng nào có địa chỉ chứa «${REL_SEARCH}» lúc này, nên tìm ra ${r} dòng, đếm ${c} không so được với gì"
    fi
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
    # #1582: what step 4 left; then the pages old code may have put on page-toc between step 4 and step 7 (printed
    # only: such a page draws the plain layout until it is given the legal kind)
    expect "cột entries.page_kind có, varchar(20), được để trống" "$(q "$KIND_COL_SQL")" "character varying(20)|null"
    expect "ràng buộc entries_page_kind_check đã VALIDATE" "$(q "$KIND_CHECK_SQL")" "validated"
    note "trang page-toc chưa có loại lúc này (chỉ báo; mỗi trang như vậy hiện bố cục thường, không mục lục): $(q "$TOC_UNKINDED_SQL"); trang văn bản pháp lý: $(q "$LEGAL_SQL")"
    # #1582: av1's privacy page keeps its contents list, now by its kind: the app's own render, then the public
    # address, printed only
    c=$(cat "$STATE/av1-toc-links")
    if [ "$c" -ge 2 ]; then
        t=$(page "$REL_TOC_PATH") || die "không gọi được ${REL_TOC_PATH} của av1"
        n=$(rel_count "$t" "$REL_TOC_LINK")
        expect "${REL_TOC_PATH} của av1 (qua app) có mục lục, ít nhất 2 mục (được ${n}; bước 0: ${c})" "$([ "$n" -ge 2 ] && echo 1 || echo 0)" "1"
        # printed only: the edge may still serve the old render (the purge is queued) or answer this path its own
        # way, so it proves nothing about the new code and step 8 cannot be rerun; the app's render above is the check
        t=$(rel_get "https://${HOST}${REL_TOC_PATH}" || true)
        note "${REL_TOC_PATH} của av1 qua địa chỉ công khai: $(rel_count "$t" "$REL_TOC_LINK") mục lục"
    else
        note "chưa kiểm: mục lục của ${REL_TOC_PATH} trên av1 có ${c} mục ở bước 0 (dưới 2), không so được"
    fi
    note "chưa kiểm (cần phiên quản trị): anh mở av1 → Trang → «Chính sách bảo mật»: trang mở ở «Soạn thảo» và sửa được chữ; ở «Trình dựng» băng đầu tiên tên «Băng tiêu đề trang», phần chữ tên «Đoạn văn»; xem trang ngoài vẫn có mục lục"
}
