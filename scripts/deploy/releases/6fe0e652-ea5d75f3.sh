# Release file: prod 6fe0e652 → ea5d75f3 (main on 10/12, release 32). Data and one-off commands only; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/6fe0e652-ea5d75f3.sh
# Runs after 24423d1f-32b25c71.sh (release 30) and 32b25c71-6fe0e652.sh (release 31): step 0 stops unless prod is at
# 6fe0e652.
# Range (the rest is docs, CI, the release 31 file and the engine's MIG_EDIT_OK, #1440):
#   feat(admin): «Gửi sự kiện thử» checks a tracking tool's tag and connection (#1415) — no migration
#   feat(tracking): each new lead goes to the website's own webhook, signed and SSRF-guarded (#1431) · fix(tracking):
#     one webhook test waiting per website, a busy lead send waits out the lock (#1438) — Horizon: queue `tracking`
#     moves to its own supervisor-tracking (timeout 40 s, 2 processes in production); no migration, no env key
#   feat(editor): video options in «Chèn video» (#1425) — sanitizer keeps the frame-shape classes (dry run only)
#   feat(tenancy): a website's features read from the plan it carries, sites.plan_id (#1430) — the PRE one-off below;
#     also edits 2115_01_01_000000 (down() lock order, a lock-wait property, docblock, error text; up() unchanged): MIG_EDIT_OK below
#   feat(tenancy): a customer's AI words pooled over its active websites (#1433) — read by rederive_plans
#   feat(tenancy): the catalog's plan keys declared (#1434) · feat(forms): drawings and pictures follow the plan's
#     attachments switch, switch shipped OFF (#1435) · feat(tenancy): the trial plan's keys (#1436) — the two one-offs
#   feat(tenancy): a website's own feature value keeps a reason and who set it (#1439) — migration 2117
#   fix(admin): #1428, #1429 · docs(billing): #1437
# What changes:
#   - site_features gains reason varchar(500) and set_by (FK users ON DELETE SET NULL, created validated), both
#     nullable, no default, no backfill; the new code writes both on every website value.
#   - plan_features / site_features gain rows of the new keys (one-offs below); nothing reads them to limit anything
#     yet (config forms.attachments_by_plan = false), except that ADDING a new drawing or picture field in «Biểu mẫu»
#     asks the website's plan from this release on (FormFieldTypes::addableFileKinds).
#   - Horizon: supervisor-1 keeps `default` only; supervisor-tracking takes `tracking` (engine restarts Horizon).
#   - Entitlement reads sites.plan_id (falling back to the customer's plan while it is empty).
# PgBouncer: 2117 adds columns, so PgBouncer restarts after it (not in PGB_SKIP).
# One-offs (they run only with the owner's OK for this release):
#   PRE site_plans_resync_261210 (before the reload, new code, old workers serving): tenancy:backfill-site-plans
#     --resync --dry-run must print 0; if not, --resync puts every website back on its customer's plan, and the dry
#     run again must print 0. Release 31's backfill left 0 drift and its code keeps both columns in step, so 0 is
#     expected; the step exists because from the reload on a website's features follow sites.plan_id. The write is
#     harmless to the old code (it already writes the column the same way).
#   kept_features_261210 (after the reload): billing:keep-existing-features --in-use
#     - each plan from before the catalog, and each website with no plan, gets the new switches on and an unlimited
#       page count (forms.attachments included), unless staff already set a value; composed plans untouched;
#     - --in-use: every website (any plan, trash included) whose forms have a drawing or picture field gets
#       forms.attachments on as a value of its own that no plan change takes away (a planless kept value is made
#       one). --in-use is named only here and by the release that turns the switch on.
#     - re-runnable (writes only what is missing). Gate in its preview: nobody on a plan the catalog composed.
#     Window: from the reload (or a worker restarted after step 5) until this one-off ends, a website on a plan from
#     before the catalog, or with no plan, does not hold the key yet, so a member ADDING a new drawing or picture
#     field is refused (the kind is not offered). No data is lost: existing fields keep drawing and collecting; the
#     same add works once the one-off has finished.
#   rederive_plans_261210 (after kept_features): billing:rederive-plans derives the catalog's composed plans again
#     with the new keys, ai.quota_per_website (#1433) and the trial plan (#1436); a plan whose customers would lose a
#     value is left alone and named. Gates in its preview: nobody on the trial plan, no stored 3f value outside it.
# Race: a website with no plan created between an apply and its re-preview makes the re-preview non-zero and stops
#   the deploy. Resuming at 7 is safe: the commands write only what is missing.
# Rollback: code only. The old code (6fe0e652):
#   - never names site_features.reason/set_by: it writes its rows with both NULL (nullable, no default), reads the
#     rows as before; a reason kept on a row is not shown, the customer's history keeps it.
#   - plan_features rows of the new keys: the old registry does not know them and Entitlement ignores them, but a
#     staff save of such a plan on the old code (SetPlanFeatures deletes keys not in the table it is given) removes
#     them; after a redeploy rerun billing:keep-existing-features --in-use, then billing:rederive-plans.
#   - site_features rows of the new keys (planless and in-use values): ignored (old screens list the old registry);
#     the old code does not clear planless kept values when a customer buys a plan (no key is enforced, so nothing
#     visible changes).
#   - sites.plan_id: kept in step by the old code too (release 31).
#   - site_integrations webhook rows (provider 'webhook'): ignored; the old screen and senders list only their own
#     tools (GoogleTag::TOOLS, TrackingProviders::all()), so no lead is sent to a webhook.
#   - queued SendLeadWebhook jobs: the class is missing, so they fail into failed_jobs (payload: site id, lead ulid,
#     host, locale; never the address or key); the lead stays saved and shown in admin. The old Horizon config puts
#     `tracking` back on supervisor-1. Let `tracking` drain before a rollback when time allows.
#   - a video body saved with a 4:3 or 1:1 frame: the old RichHtml finds the modifier class off its list and cleans
#     the body again at render (RichHtml.php:116 at 6fe0e652), so it draws at 16:9; no error.
# shellcheck shell=bash disable=SC2034
OLD=6fe0e652e9f594579c7c513ad21f476970faa79f
TARGET=ea5d75f3331ad8d004951494d66fcd6baae4f2dd
HOST=av1.baoson.net
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /admin/login)

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds).
DECLARED=(migration sanitizer)

MIGRATIONS=(2117_01_01_000000_add_reason_and_set_by_to_site_features)
# 2117 locks users (SHARE ROW EXCLUSIVE) before site_features (ACCESS EXCLUSIVE). A request that reads site_features
# and then writes users can deadlock with it, or a long transaction can hold either table: Postgres then aborts one
# side, or lock_timeout 5s runs out. The migration is one transaction, so it rolls back whole and the deploy step
# can simply be run again.
declare -gA MIG_OK=(
    [2117_01_01_000000_add_reason_and_set_by_to_site_features]="raw statements only for SET LOCAL lock_timeout 5s and LOCK TABLE users; adds two nullable columns and a validated FK to users in one transaction, no data change; rerunnable after a deadlock or lock timeout (rolls back whole); reviewed in #1439 (Opus 5.5, Fable 5.2)"
)
declare -gA MIG_NOTX_OK=()
declare -gA PGB_SKIP=()
declare -gA MIG_EDIT_OK=([2115_01_01_000000_add_plan_id_to_sites]="eaf214307d815c49a05710b813efde6906d6875ee7d3125f7f82f41353cef865 · PR #1430: down() hardening, docblock and message text; up() unchanged (prod ran it in release 31)")
SCHEDULE_ADDED=()
SCHEDULE_REMOVED=()
ENV_DEFAULT_OK=()
SCHEMA_REMOVED_OK=()
BUILD_DYNAMIC=()
BUILD_MARKERS=()
RESANITIZE=dry-run   # the sanitizer only keeps two more classes on the video wrapper: no stored body changes
ONEOFFS_PRE=(site_plans_resync_261210)
ONEOFFS=(kept_features_261210 rederive_plans_261210)

# read-only checks (q); CI runs every *_SQL of a release file on a migrated PostgreSQL (DeployEngineSqlTest)
SITE_PLAN_DRIFT_SQL="select count(*) from sites s join tenants t on t.id = s.tenant_id where s.plan_id is distinct from t.plan_id"
WEBHOOK_ROWS_SQL="select count(*) from site_integrations where provider = 'webhook'"
# a kept row written before 2117 would carry reason NULL on site_features (#1439 round 3); prod has run no keep
KEPT_BEFORE_2117_SQL="select count(*) from tenant_history where kind = 'feature_overridden' and actor_user_id is null and reason in ('Giữ quyền đang dùng khi thêm khóa tính năng mới','Giữ tính năng website đang dùng khi thêm khóa tính năng mới')"
# customers and websites on a plan the catalog composed (they get the catalog's answer for the new keys, not what
# they used): none expected
COMPOSED_HOLDERS_SQL="select (select count(*) from tenants t where exists (select 1 from billing_items i where i.plan_id = t.plan_id and i.kind = 'plan' and (exists (select 1 from billing_plan_items c where c.plan_item_id = i.id) or exists (select 1 from billing_item_grants g where g.item_id = i.id)))) + (select count(*) from sites s where exists (select 1 from billing_items i where i.plan_id = s.plan_id and i.kind = 'plan' and (exists (select 1 from billing_plan_items c where c.plan_item_id = i.id) or exists (select 1 from billing_item_grants g where g.item_id = i.id))))"
KEPT_MISSING_SQL="select count(*) from plans p cross join unnest(array['sections.news','sections.services','sections.projects','sections.jobs','sections.documents','module.catalog','module.contacts','contact.floating','tracking.integrations','site.pages_max','forms.attachments']) k where not exists (select 1 from billing_items i where i.plan_id = p.id and i.kind = 'plan' and (exists (select 1 from billing_plan_items c where c.plan_item_id = i.id) or exists (select 1 from billing_item_grants g where g.item_id = i.id))) and not exists (select 1 from plan_features f where f.plan_id = p.id and f.feature_key = k)"
# websites using a drawing/picture field (FormAttachments::inUse: a file field whose kind is not cv) that hold no
# forms.attachments value, or hold only a planless kept one (latest history row = KeepSiteFeatures::REASON, no actor)
ATTACH_USERS_MISSING_SQL="select count(*) from sites s where exists (select 1 from form_fields f where f.site_id = s.id and f.type = 'file' and coalesce(f.options->>'accept', '') <> 'cv') and (not exists (select 1 from site_features sf where sf.site_id = s.id and sf.feature_key = 'forms.attachments') or (select h.reason = 'Giữ quyền đang dùng khi thêm khóa tính năng mới' and h.actor_user_id is null from tenant_history h where h.tenant_id = s.tenant_id and h.kind = 'feature_overridden' and h.meta->>'site' = s.ulid and h.meta->>'feature' = 'forms.attachments' order by h.id desc limit 1) is true)"
# every customer and website on plan.free, removed ones and customers whose websites are all trashed included
# (rederive only sees a customer with a live website)
TRIAL_HOLDERS_SQL="select (select count(*) from tenants t join billing_items i on i.plan_id = t.plan_id where i.code = 'plan.free') + (select count(*) from sites s join billing_items i on i.plan_id = s.plan_id where i.code = 'plan.free')"
# a stored value of a 3f key anywhere but the trial plan (the keys were unknown, writes refused them)
STRAY_3F_SQL="select (select count(*) from plan_features f where f.feature_key in ('seo.indexable','trial.entries_max','trial.products_max','trial.form_submissions_monthly','trial.ads_after_days','trial.footer_notice','trial.readonly') and not exists (select 1 from billing_items i where i.plan_id = f.plan_id and i.code = 'plan.free')) + (select count(*) from site_features where feature_key in ('seo.indexable','trial.entries_max','trial.products_max','trial.form_submissions_monthly','trial.ads_after_days','trial.footer_notice','trial.readonly')) + (select count(*) from billing_item_grants g join billing_items i on i.id = g.item_id where g.feature_key in ('seo.indexable','trial.entries_max','trial.products_max','trial.form_submissions_monthly','trial.ads_after_days','trial.footer_notice','trial.readonly') and i.code <> 'plan.free')"
SITE_FEATURE_REASON_COLS_SQL="select count(*) from information_schema.columns where table_schema = 'public' and table_name = 'site_features' and column_name in ('reason', 'set_by')"

config_value() { # config_value <key>: the value config:show prints last on its line (a number or a plain word)
    local out
    out=$(art config:show "$1" 2>&1) || die "config:show $1 thất bại"
    awk 'NF {v = $NF} END {print v}' <<< "$out"
}

release_before() { # read-only, before any migration (old code serving; config/queue.php and config/cache.php unchanged)
    local n
    # supervisor-tracking's timeout (40 s) must stay below the queue's retry_after, or a job runs twice
    n=$(config_value queue.connections.redis.retry_after)
    [[ "$n" =~ ^[0-9]+$ ]] && [ "$n" -gt 40 ] || die "queue.connections.redis.retry_after = '$n', cần lớn hơn 40 (timeout của supervisor-tracking)"
    echo "OK   queue.connections.redis.retry_after = $n (> 40)"
    # the webhook send and test locks must be shared by every container
    expect "cache.default" "$(config_value cache.default)" "redis"
    expect "website đã có webhook (code cũ chưa ghi được)" "$(q "$WEBHOOK_ROWS_SQL")" "0"
    # the gates of the step 7 one-offs, read now so a surprise stops the deploy before anything changes
    expect "khách và website đang ở gói dựng từ danh mục" "$(q "$COMPOSED_HOLDERS_SQL")" "0"
    expect "khách và website ở gói Dùng thử (kể cả đã xóa)" "$(q "$TRIAL_HOLDERS_SQL")" "0"
    expect "giá trị đã lưu của khóa 3f ngoài gói Dùng thử" "$(q "$STRAY_3F_SQL")" "0"
    note "website lệch gói của khách (một lần site_plans_resync_261210 sửa trước khi nạp lại): $(q "$SITE_PLAN_DRIFT_SQL")"
}

release_check() { # read-only, step 3 (after the dump, before migrate); only the release that first carries 2117
    # non-zero: a keep run happened before 2117, so kept rows would carry no reason; write a backfill one-off first
    expect "dòng giữ quyền ghi trước cột lý do (2117)" "$(q "$KEPT_BEFORE_2117_SQL")" "0"
}

oneoff_site_plans_resync_261210() { # #1430: every website on its customer's plan before Entitlement reads sites.plan_id
    local out
    case "$1" in
        preview) out=$(art tenancy:backfill-site-plans --resync --dry-run 2>&1) || die "tenancy:backfill-site-plans --resync --dry-run thất bại: $(tail -2 <<< "$out")"
            tail -2 <<< "$out" | head -1 | sed 's/^/     /' >&2
            tail -1 <<< "$out" ;;
        apply) out=$(art tenancy:backfill-site-plans --resync 2>&1) || die "tenancy:backfill-site-plans --resync thất bại (còn lệch): $(tail -2 <<< "$out")"
            echo "     $(tail -1 <<< "$out")" ;;
        verify)
            expect "mọi website mang đúng gói của khách" "$(q "$SITE_PLAN_DRIFT_SQL")" "0" ;;
    esac
}

oneoff_kept_features_261210() { # existing customers keep the new keys' current answer; websites using drawings keep them for good
    local out
    case "$1" in
        preview) # gate: nobody is on a composed plan yet (they would get the catalog's answer, not what they used)
            expect "khách và website đang ở gói dựng từ danh mục" "$(q "$COMPOSED_HOLDERS_SQL")" "0" >&2   # inside $(…): a mismatch ends the preview with no count, which stops the deploy
            out=$(art billing:keep-existing-features --dry-run --in-use 2>&1) || die "billing:keep-existing-features --dry-run --in-use thất bại: $(tail -2 <<< "$out")"
            tail -2 <<< "$out" | head -1 | sed 's/^/     /' >&2
            tail -1 <<< "$out" ;;
        apply) out=$(art billing:keep-existing-features --in-use 2>&1) || die "billing:keep-existing-features --in-use thất bại: $(tail -2 <<< "$out")"
            echo "     $(tail -1 <<< "$out")" ;;
        verify)
            expect "mọi gói cũ có đủ khóa tính năng mới" "$(q "$KEPT_MISSING_SQL")" "0"
            expect "website có ô bản vẽ/ảnh chưa giữ hẳn quyền nhận tệp" "$(q "$ATTACH_USERS_MISSING_SQL")" "0" ;;
    esac
}

oneoff_rederive_plans_261210() { # composed plans derived again (the trial plan too); a plan whose customers would lose stays and is named
    local out
    case "$1" in
        preview)
            expect "khách và website ở gói Dùng thử (kể cả đã xóa)" "$(q "$TRIAL_HOLDERS_SQL")" "0" >&2   # inside $(…): a mismatch ends the preview with no count, which stops the deploy
            expect "giá trị đã lưu của khóa 3f ngoài gói Dùng thử" "$(q "$STRAY_3F_SQL")" "0" >&2
            out=$(art billing:rederive-plans --dry-run 2>&1) || die "billing:rederive-plans --dry-run thất bại: $(tail -2 <<< "$out")"
            sed -n -E '/left as it is|cannot be derived/s/^/     /p' <<< "$out" >&2   # sed, not grep: a no-match grep fails under pipefail
            tail -1 <<< "$out" ;;
        apply) out=$(art billing:rederive-plans 2>&1) || die "billing:rederive-plans thất bại: $(tail -3 <<< "$out")"
            sed -n '/left as it is/s/^/     /p' <<< "$out" >&2   # a plan refused when written (named, the run goes on)
            echo "     $(tail -1 <<< "$out")" ;;
        verify)
            expect "giá trị đã lưu của khóa 3f ngoài gói Dùng thử" "$(q "$STRAY_3F_SQL")" "0" ;;   # the re-preview reaching 0 is the other check
    esac
}

release_smoke() {
    local n out i
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/login" || true)
    expect "trang đăng nhập quản trị av1 trả lời" "${n}" "200"
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/content" || true)
    expect "màn nội dung trả lời khách bằng chuyển sang đăng nhập" "${n}" "302"
    expect "site_features có cột reason và set_by" "$(q "$SITE_FEATURE_REASON_COLS_SQL")" "2"
    # Horizon registers its supervisors a few seconds after its restart in step 7
    n=0
    for i in $(seq 1 15); do
        out=$(art horizon:supervisors 2>&1) || true
        n=$(grep -c 'supervisor-tracking' <<< "$out" || true)
        [ "$n" -ge 1 ] && break
        sleep 2
    done
    [ "$n" -ge 1 ] || die "horizon:supervisors chưa có supervisor-tracking (hàng tracking không có worker)"
    echo "OK   horizon:supervisors có supervisor-tracking"
}

release_rollback() { # data the old code (6fe0e652) cannot read
    echo "     Code cũ không đọc site_features.reason/set_by: cột ở lại, dòng code cũ ghi để trống. Khóa tính năng mới trên gói và website: code cũ bỏ qua, nhưng lưu một gói cũ trên code cũ xoá các khóa đó: sau khi deploy lại chạy billing:keep-existing-features --in-use rồi billing:rederive-plans. Dòng webhook trong site_integrations: code cũ bỏ qua (không gửi). Việc SendLeadWebhook đang chờ sẽ vào failed_jobs (chỉ id website, ulid khách liên hệ, host, ngôn ngữ); khách liên hệ vẫn được lưu. Video khung 4:3/1:1 hiện 16:9."
}
