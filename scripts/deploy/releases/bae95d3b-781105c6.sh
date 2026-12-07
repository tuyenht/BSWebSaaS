# Release file: prod bae95d3b → 781105c6 (main on 07/12). Data and one-off commands only; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/bae95d3b-781105c6.sh
# Runs after f3ec8015-bae95d3b.sh (step 0 stops unless prod is at bae95d3b).
# Range:
#   chore(deploy): release file f3ec8015 → bae95d3b (#1278) — release file only
# What changes: no code the app runs. The point of this release is its one-off: the owner chose (07/12) the plan
#   set of the pricing proposal and the «Chuyên nghiệp» plan for An Vinh. The one-off creates the five plans
#   with what each grants, through `platform:plan` (audited, the same path as the «Gói & tính năng» screen), and
#   puts the customer who owns av1.baoson.net on «Chuyên nghiệp»: 5 languages per website, 3 own domains,
#   20 GB, 25 users, 200,000 AI words a month, 300 mails a day, editorial workflow and the two role switches.
#   Websites with no plan keep the built-in defaults; plans carry no price in the system yet.
#   ⚠ «Chuyên nghiệp» and «Doanh nghiệp» grant 1 website until the AI quota is shared per customer.
# Rollback: code only. The plans and the plan change stay (the old code reads the same tables); to undo the
#   change of plan, put the customer back with «Gói & tính năng» or `platform:plan <key> --assign-to=…`.
# shellcheck shell=bash disable=SC2034
OLD=bae95d3b4eddcc430133c97fdc7af5e493b18b30
TARGET=781105c64ca8ce54aa2e015b1003f1dba42b0042
HOST=av1.baoson.net
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /admin/login)

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds).
DECLARED=()

MIGRATIONS=()
declare -gA MIG_OK=()
declare -gA PGB_SKIP=()
SCHEDULE_ADDED=()
SCHEDULE_REMOVED=()
ENV_DEFAULT_OK=()
SCHEMA_REMOVED_OK=()
BUILD_DYNAMIC=()
BUILD_MARKERS=()

ONEOFFS_PRE=()
ONEOFFS=(plans_pricing_261207)

# The five plans, in sale order: name|feature=value … (values as `platform:plan` takes them).
PLAN_SPECS=(
    "Miễn phí|sites.max=1 locales.max=1 custom_domains.max=0 media.storage_mb=500 users.max=2 ai.words_monthly=5000 mail.platform_daily=30 workflow.editorial=off rbac.custom_roles=off rbac.category_scopes=off"
    "Khởi đầu|sites.max=1 locales.max=1 custom_domains.max=1 media.storage_mb=1024 users.max=3 ai.words_monthly=20000 mail.platform_daily=30 workflow.editorial=off rbac.custom_roles=off rbac.category_scopes=off"
    "Cơ bản|sites.max=1 locales.max=2 custom_domains.max=1 media.storage_mb=5120 users.max=10 ai.words_monthly=60000 mail.platform_daily=100 workflow.editorial=off rbac.custom_roles=off rbac.category_scopes=off"
    "Chuyên nghiệp|sites.max=1 locales.max=5 custom_domains.max=3 media.storage_mb=20480 users.max=25 ai.words_monthly=200000 mail.platform_daily=300 workflow.editorial=on rbac.custom_roles=on rbac.category_scopes=on"
    "Doanh nghiệp|sites.max=1 locales.max=20 custom_domains.max=10 media.storage_mb=51200 users.max=100 ai.words_monthly=450000 mail.platform_daily=1000 workflow.editorial=on rbac.custom_roles=on rbac.category_scopes=on"
)
AV_REASON="Owner 07/12: An Vinh dùng gói Chuyên nghiệp (5 ngôn ngữ) theo đề xuất Gói và giá"

# read-only checks (q); CI runs every *_SQL of a release file on a migrated PostgreSQL (DeployEngineSqlTest)
PLANS_MISSING_SQL="select count(*) from (values ('Miễn phí'), ('Khởi đầu'), ('Cơ bản'), ('Chuyên nghiệp'), ('Doanh nghiệp')) v(n) where not exists (select 1 from plans p where p.name = v.n)"
PLANS_SHORT_SQL="select count(*) from plans p where p.id in (select distinct on (name) id from plans where name in ('Miễn phí', 'Khởi đầu', 'Cơ bản', 'Chuyên nghiệp', 'Doanh nghiệp') order by name, id) and (select count(*) from plan_features f where f.plan_id = p.id and f.feature_key in ('sites.max', 'locales.max', 'custom_domains.max', 'media.storage_mb', 'users.max', 'ai.words_monthly', 'mail.platform_daily', 'workflow.editorial', 'rbac.custom_roles', 'rbac.category_scopes')) < 10"
PLAN_GRANTS_SQL="select count(*) from plan_features f where f.plan_id in (select distinct on (name) id from plans where name in ('Miễn phí', 'Khởi đầu', 'Cơ bản', 'Chuyên nghiệp', 'Doanh nghiệp') order by name, id) and f.feature_key in ('sites.max', 'locales.max', 'custom_domains.max', 'media.storage_mb', 'users.max', 'ai.words_monthly', 'mail.platform_daily', 'workflow.editorial', 'rbac.custom_roles', 'rbac.category_scopes')"
PLANS_DUPLICATE_SQL="select count(*) - count(distinct name) from plans where name in ('Miễn phí', 'Khởi đầu', 'Cơ bản', 'Chuyên nghiệp', 'Doanh nghiệp')"
AV_LOCALE_OVERRIDE_SQL="select count(*) from site_features sf join domains d on d.site_id = sf.site_id where d.hostname = 'av1.baoson.net' and sf.feature_key in ('locales.max', 'locales.extra')"
AV_OVERRIDES_SQL="select coalesce(string_agg(sf.feature_key || '=' || sf.value::text, ' ' order by sf.feature_key), 'không có') from site_features sf join domains d on d.site_id = sf.site_id where d.hostname = 'av1.baoson.net'"
PLANS_EXISTING_SQL="select coalesce(string_agg(key || ' («' || name || '»)', ', ' order by id), 'chưa có') from plans where name in ('Miễn phí', 'Khởi đầu', 'Cơ bản', 'Chuyên nghiệp', 'Doanh nghiệp')"
PRO_LOCALES_SQL="select coalesce(max(f.value::text), 'none') from plan_features f where f.plan_id = (select min(id) from plans where name = 'Chuyên nghiệp') and f.feature_key = 'locales.max'"
PRO_NOT_SOLD_SQL="select count(*) from plans where id = (select min(id) from plans where name = 'Chuyên nghiệp') and not is_active"
AV_ON_PRO_SQL="select count(*) from domains d join sites s on s.id = d.site_id join tenants t on t.id = s.tenant_id where d.hostname = 'av1.baoson.net' and t.plan_id = (select min(id) from plans where name = 'Chuyên nghiệp')"

plan_key() { # plan_key <name>: the key of the first plan with that name (none: nothing printed); a plan the owner
    # already made under one of these names is reused and set to the proposal's grants (release_before stops on duplicates)
    q "select key from plans where name = '$1' order by id limit 1"
}

release_before() { # read-only, before the code switch: stop while nothing has changed yet
    expect "không có hai gói trùng tên trong 5 gói của đề xuất" "$(q "$PLANS_DUPLICATE_SQL")" "0"
    expect "av1 không có giá trị riêng về số ngôn ngữ (nếu có, nó thắng gói và av1 sẽ không thấy 5)" "$(q "$AV_LOCALE_OVERRIDE_SQL")" "0"
    expect "gói «Chuyên nghiệp» dùng lại (nếu có) vẫn đang bán, để gán được cho khách" "$(q "$PRO_NOT_SOLD_SQL")" "0"
    note "gói cùng tên đã có (dùng lại, đặt lại quyền lợi theo đề xuất): $(q "$PLANS_EXISTING_SQL")"
    note "giá trị riêng hiện có của av1 (chỉ để xem, vẫn thắng gói): $(q "$AV_OVERRIDES_SQL")"
}

oneoff_plans_pricing_261207() {
    local spec name grants key out pair n
    case "$1" in
        preview) n=$(( $(q "$PLANS_MISSING_SQL") + $(q "$PLANS_SHORT_SQL") ))
            [ "$(q "$AV_ON_PRO_SQL")" = 0 ] && n=$((n + 1))
            echo "$n" ;;
        apply)
            for spec in "${PLAN_SPECS[@]}"; do
                name=${spec%%|*}; grants=${spec#*|}
                key=$(plan_key "$name")
                if [ -z "$key" ]; then
                    out=$(art platform:plan --create="$name" 2>&1) || die "tạo gói «$name» thất bại: $(tail -2 <<< "$out")"
                    key=$(plan_key "$name")
                    [ -n "$key" ] || die "đã tạo gói «$name» nhưng không đọc được khoá của nó"
                    echo "     tạo gói «$name» (khoá $key)"
                fi
                for pair in $grants; do
                    out=$(art platform:plan "$key" "${pair%%=*}" "${pair#*=}" 2>&1) || die "gói «$name»: đặt ${pair} thất bại: $(tail -2 <<< "$out")"
                done
                echo "     gói «$name»: đã đặt $grants"
            done
            key=$(plan_key "Chuyên nghiệp")
            out=$(art platform:plan "$key" --assign-to="$HOST" --reason="$AV_REASON" 2>&1) || die "gán gói Chuyên nghiệp cho khách av1 thất bại: $(tail -2 <<< "$out")"
            echo "     khách sở hữu $HOST: gói Chuyên nghiệp ($key)" ;;
        verify)
            expect "5 gói theo đề xuất Gói và giá đều có" "$(q "$PLANS_MISSING_SQL")" "0"
            expect "mỗi gói đủ 10 quyền lợi của đề xuất (50 dòng)" "$(q "$PLAN_GRANTS_SQL")" "50"
            expect "gói Chuyên nghiệp cho 5 ngôn ngữ" "$(q "$PRO_LOCALES_SQL")" "5"
            expect "khách sở hữu av1 ở gói Chuyên nghiệp" "$(q "$AV_ON_PRO_SQL")" "1"
            out=$(art site:feature "$HOST" 2>&1 | grep -F '| locales.max ' | awk -F'|' '{gsub(/ /, "", $3); print $3}')
            expect "av1 được bật tối đa 5 ngôn ngữ" "$out" "5" ;;
    esac
}

release_smoke() {
    local n
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/login" || true)
    expect "trang đăng nhập quản trị av1 trả lời" "${n}" "200"
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/content" || true)
    expect "màn nội dung trả lời khách bằng chuyển sang đăng nhập" "${n}" "302"
}

release_rollback() { # data the old code (bae95d3b) cannot read
    echo "     Không có: bản này không đổi code chạy trên web; 5 gói và việc gán gói nằm trong bảng có sẵn, code cũ đọc được. Không mất dữ liệu."
}
