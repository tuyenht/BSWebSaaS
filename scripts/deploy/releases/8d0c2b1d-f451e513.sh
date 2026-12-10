# Release file: prod 8d0c2b1d → f451e513 (main on 10/12, release 34). Data and one-off commands only; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/8d0c2b1d-f451e513.sh
# Runs after ea5d75f3-8d0c2b1d.sh (release 33): step 0 stops unless prod is at 8d0c2b1d.
# Range:
#   feat(forms): drawings and pictures follow the website's plan; --in-use keeps only websites with no plan (#1448)
#     — config('forms.attachments_by_plan') turns on (a literal in config/forms.php, no env key). A website's
#     drawing or picture field (a file field not limited to CVs) is drawn and its files kept only while the
#     website's own value or its plan takes forms.attachments; otherwise the field is hidden, never deleted.
#   feat(tracking): keep where each lead came from in lead_attributions (#1451) — migration 2119 (new table)
#   fix(admin): the lead download writes its byte-order mark first (#1450) — app code only
#   chore(deploy): release 33 file (#1449) — this folder only
# What changes:
#   - a new, empty tenant table lead_attributions (RLS + FORCE, fail closed; FKs to sites and form_submissions,
#     both CASCADE; app_user may SELECT, INSERT, DELETE only). It fills only for a real lead whose page carried
#     utm tags; click ids only with ads consent (no consent banner exists yet). No test lead is posted on prod.
#   - two runs of billing:keep-existing-features --in-use --key=forms.attachments: before the reload (new code,
#     old workers still serving; it writes only «on» values, which the old code reads the same way) and after it (a website with no
#     plan may add a drawing field in between). Each gives a website with no plan that uses drawings or
#     pictures a value of its own that no plan change takes away; a website on a plan gets nothing (its plan
#     decides). A plan from before the catalog missing the key gets it too (a second run writes nothing).
#   - no schedule, no env key.
# Gates (a stop before step 4 changes nothing; the dump is already taken). Each lists the websites or plans it
# counts; a person then decides for each and runs the deploy line again:
#   - release_check:
#     · no website would lose its drawing fields when the switch turns on, except one whose value a person set
#       off (that hiding is the person's decision): ATTACH_AT_RISK_UNDECIDED = 0. ATTACH_AT_RISK itself (the
#       #1448 spec count) is printed beside it.
#     · no website the runs would adopt has a drawing field older than its customer's last move to «không gói»
#       (the runs' known gap: staff moving a customer off its plan after the field existed would otherwise
#       hand it a lasting value): ATTACH_GAP = 0. Way through: set the website's forms.attachments by hand in
#       the admin, off to refuse or on to grant; a value a person set is never counted again.
#     · no plan the catalog did not compose lacks the key (the run would switch drawings on for all its
#       websites; one lacks it when staff left it unset, on an old plan or a new one): ATTACH_PLAN_FILL = 0.
#     ATTACH_GAP and ATTACH_PLAN_FILL are read again before each run (a plan change during the deploy).
#   - after each run: no website with no plan is left without a lasting value (one rerun first; a field added
#     between the run and the engine's own re-preview already stops at that re-preview, which a resume from
#     step 7 repeats safely, the run being idempotent and unmarked); ATTACH_AT_RISK_UNDECIDED = 0 again.
# PgBouncer: 2119 creates a table, so PgBouncer restarts after it (not in PGB_SKIP).
# Rollback: code only. The old code (8d0c2b1d):
#   - has the switch off: every drawing field is drawn again, whatever the plan; the values the runs wrote stay
#     and are what the next redeploy reads.
#   - never names lead_attributions: the table and its rows stay; old code neither reads nor writes it.
#   - the lead download writes its byte-order mark after the first read again (a file that fails on its first
#     read shows its «unfinished» line garbled).
# shellcheck shell=bash disable=SC2034
OLD=8d0c2b1d37c4bb6708bbacd0cbd61fae590d577e
TARGET=f451e513f36aaed4624be0562b0c1df27774cf18
HOST=av1.baoson.net
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /admin/login)

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds).
DECLARED=(migration)

MIGRATIONS=(2119_01_01_000000_create_lead_attributions)
# 2119 takes a brief SHARE ROW EXCLUSIVE lock on sites and form_submissions for its two FKs; lock_timeout 5s ends
# the wait behind a long transaction, and the migration is one transaction, so the deploy step can be run again.
declare -gA MIG_OK=(
    [2119_01_01_000000_create_lead_attributions]="raw statements: SET LOCAL lock_timeout 5s; CREATE TABLE with its unique key and CHECKs, one (site_id, created_at, id) index on the new empty table, RLS ENABLE + FORCE + DROP POLICY IF EXISTS / CREATE POLICY (site isolation), REVOKE ALL then GRANT SELECT, INSERT, DELETE to app_user; no data change"
)
declare -gA MIG_NOTX_OK=()
declare -gA PGB_SKIP=()
declare -gA MIG_EDIT_OK=()
SCHEDULE_ADDED=()
SCHEDULE_REMOVED=()
ENV_DEFAULT_OK=()
SCHEMA_REMOVED_OK=()
BUILD_DYNAMIC=()
BUILD_MARKERS=()
RESANITIZE=dry-run   # the sanitizer does not change in this range
ONEOFFS_PRE=(attach_keep_pre_261210)
ONEOFFS=(attach_keep_post_261210)

# read-only checks (q); CI runs every *_SQL of a release file on a migrated PostgreSQL (DeployEngineSqlTest)
# ATTACH_AT_RISK, ATTACH_PLANLESS_NOT_LASTING and ATTACH_BY_PLAN_ONLY are the #1448 spec's (§6), checked by
# KeepExistingFeaturesTest. The gate ATTACH_AT_RISK_UNDECIDED leaves out of AT_RISK the websites a person set
# off; ATTACH_GAP narrows NOT_LASTING; ATTACH_PLAN_FILL is a count of its own. Each gate has a list beside it.
# websites whose drawing or picture fields the switch would hide: neither their own value nor their plan takes the key
ATTACH_AT_RISK_SQL="select count(*) from sites s join tenants t on t.id = s.tenant_id where exists (select 1 from form_fields f where f.site_id = s.id and f.type = 'file' and coalesce(f.options->>'accept', '') <> 'cv') and coalesce((select sf.value from site_features sf where sf.site_id = s.id and sf.feature_key = 'forms.attachments'), (select pf.value from plan_features pf where pf.plan_id = coalesce(s.plan_id, t.plan_id) and pf.feature_key = 'forms.attachments')) is distinct from 'true'::jsonb"
# the same, less the websites whose own value a person set off in the admin: the row names who set it (set_by,
# also written when the same value is set again) or the latest history row for that website and key has an
# actor. A value set off from the console has neither and stays counted: set it off again in the admin.
ATTACH_DECIDED_OFF="exists (select 1 from site_features sx where sx.site_id = s.id and sx.feature_key = 'forms.attachments' and sx.value = 'false'::jsonb) and (exists (select 1 from site_features sy where sy.site_id = s.id and sy.feature_key = 'forms.attachments' and sy.set_by is not null) or (select h.actor_user_id is not null from tenant_history h where h.tenant_id = s.tenant_id and h.kind = 'feature_overridden' and h.meta->>'site' = s.ulid and h.meta->>'feature' = 'forms.attachments' order by h.id desc limit 1) is true)"
ATTACH_AT_RISK_UNDECIDED_SQL="${ATTACH_AT_RISK_SQL} and not (${ATTACH_DECIDED_OFF})"
ATTACH_AT_RISK_UNDECIDED_LIST_SQL="select coalesce(string_agg(s.ulid, ', ' order by s.id), 'không có')${ATTACH_AT_RISK_UNDECIDED_SQL#select count(*)}"
# websites with no plan using drawings or pictures that hold no lasting value yet (what --in-use adopts); 0 after each run
ATTACH_PLANLESS_NOT_LASTING_SQL="select count(*) from sites s join tenants t on t.id = s.tenant_id where s.plan_id is null and t.plan_id is null and exists (select 1 from form_fields f where f.site_id = s.id and f.type = 'file' and coalesce(f.options->>'accept', '') <> 'cv') and (not exists (select 1 from site_features sf where sf.site_id = s.id and sf.feature_key = 'forms.attachments') or (select h.reason = 'Giữ quyền đang dùng khi thêm khóa tính năng mới' and h.actor_user_id is null from tenant_history h where h.tenant_id = s.tenant_id and h.kind = 'feature_overridden' and h.meta->>'site' = s.ulid and h.meta->>'feature' = 'forms.attachments' order by h.id desc limit 1) is true)"
ATTACH_PLANLESS_LIST_SQL="select coalesce(string_agg(s.ulid, ', ' order by s.id), 'không có')${ATTACH_PLANLESS_NOT_LASTING_SQL#select count(*)}"
# of those, the ones with a drawing field older than their customer's last move to «không gói» (the known gap)
ATTACH_GAP_SQL="${ATTACH_PLANLESS_NOT_LASTING_SQL} and exists (select 1 from form_fields f where f.site_id = s.id and f.type = 'file' and coalesce(f.options->>'accept', '') <> 'cv' and f.created_at < (select max(h.created_at) from tenant_history h where h.tenant_id = t.id and h.kind = 'plan_changed' and h.from_plan_id is not null and h.to_plan_id is null))"
ATTACH_GAP_LIST_SQL="select coalesce(string_agg(s.ulid, ', ' order by s.id), 'không có')${ATTACH_GAP_SQL#select count(*)}"
# plans the catalog did not compose that hold no forms.attachments row: the run would give them the key (on)
ATTACH_PLAN_FILL_SQL="select count(*) from plans p where not exists (select 1 from billing_items i where i.plan_id = p.id and i.kind = 'plan' and (exists (select 1 from billing_plan_items c where c.plan_item_id = i.id) or exists (select 1 from billing_item_grants g where g.item_id = i.id))) and not exists (select 1 from plan_features f where f.plan_id = p.id and f.feature_key = 'forms.attachments')"
ATTACH_PLAN_FILL_LIST_SQL="select coalesce(string_agg(p.name, ', ' order by p.id), 'không có')${ATTACH_PLAN_FILL_SQL#select count(*)}"
# informational: websites on a plan that use drawings or pictures through the plan only (the runs leave them to it)
ATTACH_BY_PLAN_ONLY_SQL="select count(*) from sites s join tenants t on t.id = s.tenant_id where coalesce(s.plan_id, t.plan_id) is not null and exists (select 1 from form_fields f where f.site_id = s.id and f.type = 'file' and coalesce(f.options->>'accept', '') <> 'cv') and not exists (select 1 from site_features sf where sf.site_id = s.id and sf.feature_key = 'forms.attachments')"
LEAD_ATTRIBUTIONS_RLS_SQL="select count(*) from pg_class where relname = 'lead_attributions' and relrowsecurity and relforcerowsecurity"

release_before() { # read-only, before any migration (old code serving)
    note "website không gói dùng ô bản vẽ/ảnh, chưa giữ hẳn quyền (hai lần chạy sẽ giữ): $(q "$ATTACH_PLANLESS_NOT_LASTING_SQL") — $(q "$ATTACH_PLANLESS_LIST_SQL")"
    note "website có gói dùng ô bản vẽ/ảnh nhờ gói (để gói quyết định): $(q "$ATTACH_BY_PLAN_ONLY_SQL")"
}

release_check() { # read-only, step 3 (after the dump, before migrate): the one-time gates of turning the switch on
    # a stop here changes nothing: a person sets forms.attachments by hand on each listed website (off to refuse,
    # on to grant) or the key on each listed plan, then runs the deploy line again
    note "website sẽ ẩn ô bản vẽ/ảnh (số theo đặc tả #1448, kể cả website người đã tắt): $(q "$ATTACH_AT_RISK_SQL")"
    note "trong đó chưa ai quyết: $(q "$ATTACH_AT_RISK_UNDECIDED_LIST_SQL")"
    expect "website sẽ mất ô bản vẽ/ảnh khi bật công tắc theo gói, chưa ai quyết" "$(q "$ATTACH_AT_RISK_UNDECIDED_SQL")" "0"
    note "website không gói có ô bản vẽ/ảnh từ trước khi khách bị chuyển sang «không gói»: $(q "$ATTACH_GAP_LIST_SQL")"
    expect "website sẽ được giữ quyền dù ô có từ lúc khách còn gói" "$(q "$ATTACH_GAP_SQL")" "0"
    note "gói cũ thiếu khóa forms.attachments (lần chạy sẽ bật cho mọi website của gói): $(q "$ATTACH_PLAN_FILL_LIST_SQL")"
    expect "gói cũ thiếu khóa forms.attachments" "$(q "$ATTACH_PLAN_FILL_SQL")" "0"
    note "website có gói dùng ô bản vẽ/ảnh nhờ gói: $(q "$ATTACH_BY_PLAN_ONLY_SQL")"
}

attach_keep() { # attach_keep <preview|apply|verify> [post]: one run of the keep for drawings and pictures
    local out
    case "$1" in
        preview) # the step-3 gates again, in case a plan changed since; inside the engine's capture a mismatch
            # ends the preview with no count, which stops the deploy before the run writes anything
            expect "website sẽ được giữ quyền dù ô có từ lúc khách còn gói" "$(q "$ATTACH_GAP_SQL")" "0" >&2
            expect "gói cũ thiếu khóa forms.attachments" "$(q "$ATTACH_PLAN_FILL_SQL")" "0" >&2
            out=$(art billing:keep-existing-features --dry-run --in-use --key=forms.attachments 2>&1) || die "billing:keep-existing-features --dry-run --in-use --key=forms.attachments thất bại: $(tail -2 <<< "$out")"
            tail -2 <<< "$out" | head -1 | sed 's/^/     /' >&2
            tail -1 <<< "$out" ;;
        apply) out=$(art billing:keep-existing-features --in-use --key=forms.attachments 2>&1) || die "billing:keep-existing-features --in-use --key=forms.attachments thất bại: $(tail -2 <<< "$out")"
            echo "     $(tail -1 <<< "$out")" ;;
        verify)
            if [ "$(q "$ATTACH_PLANLESS_NOT_LASTING_SQL")" != 0 ]; then
                # a website may have added a drawing field between the run and this check: run once more
                echo "     còn website không gói chưa giữ hẳn quyền: chạy lại một lần"
                attach_keep apply
            fi
            expect "website không gói dùng ô bản vẽ/ảnh chưa giữ hẳn quyền" "$(q "$ATTACH_PLANLESS_NOT_LASTING_SQL")" "0"
            expect "website sẽ mất ô bản vẽ/ảnh, chưa ai quyết${2:+ (công tắc đã bật)}" "$(q "$ATTACH_AT_RISK_UNDECIDED_SQL")" "0" ;;
    esac
}
oneoff_attach_keep_pre_261210() { attach_keep "$1"; }       # before the reload: new code, old workers serve
oneoff_attach_keep_post_261210() { attach_keep "$1" post; }  # after the reload: the switch is on

release_smoke() {
    local n
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/login" || true)
    expect "trang đăng nhập quản trị av1 trả lời" "${n}" "200"
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/content" || true)
    expect "màn nội dung trả lời khách bằng chuyển sang đăng nhập" "${n}" "302"
    expect "lead_attributions có RLS và FORCE" "$(q "$LEAD_ATTRIBUTIONS_RLS_SQL")" "1"
}

release_rollback() { # data the old code (8d0c2b1d) cannot read
    echo "     Code cũ tắt công tắc theo gói: mọi ô bản vẽ/ảnh hiện lại; giá trị giữ quyền đã ghi ở lại cho lần deploy sau. Code cũ không đọc lead_attributions: bảng và dòng ở lại."
}
