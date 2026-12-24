#!/usr/bin/env bash
#
# Gate #1 — real-Octane HTTP concurrency hammer (the strongest tenant-isolation
# proof: a real worker pool, not a single-process simulation). Provisions two sites
# and fires many INTERLEAVED requests across both hostnames through one Octane
# worker pool, asserting every response carries ONLY its own site's content.
# A second leg does the same for support sign-in: platform staff signed in as each
# site's owner from two browsers, interleaved, must each see only their own member.
# A third leg takes a permission away from another process once every worker has loaded the
# permissions: no worker may still let it through (STALE).
# A fourth leg suspends one of two websites whose sign-in page is open in a browser: from then on that tab's
# Livewire updates are refused on every worker, and those of the website still open go on.
#
# Run on-demand inside the app container (NOT part of the default CI suite, which
# runs against Postgres directly in one process):
#   docker compose run --rm --no-deps app bash tests/Concurrency/octane-hammer.sh
#
set -euo pipefail

PORT="${HAMMER_PORT:-8088}"
REQUESTS="${HAMMER_REQUESTS:-200}"
CONCURRENCY="${HAMMER_CONCURRENCY:-24}"
BASE="http://127.0.0.1:${PORT}"
# ProvisionSite only starts a site on a platform subdomain: provision and serve both sites under
# the same neutral base the Pest suite uses, whatever the container's .env says.
export BASE_DOMAINS=platform.test PRIMARY_BASE=platform.test

# The storefront renders through Vite: without the built manifest every request is a 500.
# Say so up front instead of reporting 200 failures.
if [[ ! -f public/build/manifest.json ]]; then
    echo "❌ The Vite manifest (public/build/manifest.json) is missing — run 'pnpm run build', or copy the dev tree's built assets into this worktree, first." >&2
    exit 2
fi

echo "▶ migrate:fresh (privileged role) + provision two sites…"
# Quiet when it works, loud when it does not: a setup step that fails must say why, not just stop.
quietly() {
    local out
    if ! out=$("$@" 2>&1); then
        echo "❌ setup step failed: $*" >&2
        echo "${out}" | tail -20 >&2
        exit 1
    fi
}
# migrate:fresh drops tables only: the audit-log and mail-log functions (CREATE FUNCTION, owned by their roles) would stay
# behind and make their migration fail with "already exists" on a database that ran it before.
quietly php artisan tinker --execute 'DB::connection("pgsql_admin")->statement("DROP FUNCTION IF EXISTS public.audit_log_month_create(date), public.audit_log_months_ensure(), public.audit_log_month_drop(date, text), public.audit_log_months(), public.audit_log_month_count(date), public.mail_log_month_create(date), public.mail_log_months_ensure(), public.mail_log_month_drop(date), public.mail_log_months(), public.mail_daily_prune(date)");'
quietly php artisan migrate:fresh --database=pgsql_admin --force
quietly php artisan rbac:sync

php artisan tinker --execute '
use App\Modules\Provisioning\Actions\ProvisionSite;
use App\Modules\Provisioning\Data\ProvisionSiteData;
app(ProvisionSite::class)->handle(new ProvisionSiteData(tenantName:"An Vinh",siteName:"An Vinh",hostname:"anvinh.platform.test",ownerEmail:"o@anvinh.test",ownerName:"Owner-Alpha",ownerPassword:"x"));
app(ProvisionSite::class)->handle(new ProvisionSiteData(tenantName:"Other",siteName:"Other Co",hostname:"other.platform.test",ownerEmail:"o@other.test",ownerName:"Owner-Beta",ownerPassword:"x"));
'

echo "▶ booting Octane (frankenphp) on :${PORT}…"
php artisan octane:start --server=frankenphp --host=127.0.0.1 --port="${PORT}" &>/tmp/octane-hammer.log &
OCT=$!
# What failed is told however the run ends: a later setup step that stops it must not hide a leak found before.
report() {
    if [[ -s "${FAILS:-}" ]]; then
        echo "❌ $(wc -l <"${FAILS}") request(s) FAILED (server errors, not isolation) — see /tmp/octane-hammer.log and storage/logs:"
        head -20 "${FAILS}"
    fi
    if [[ -s "${LEAKS:-}" ]]; then
        echo "❌ TENANT LEAK DETECTED across interleaved requests:"
        cat "${LEAKS}"
    fi
}
trap 'report; kill "${OCT}" 2>/dev/null || true' EXIT

for _ in $(seq 1 30); do
    curl -fsS "${BASE}/up" >/dev/null 2>&1 && break
    sleep 1
done

FAILS="$(mktemp)"
LEAKS="$(mktemp)"

# One request. A failed request is a FAIL (the server broke); a page missing its own marker or
# showing the other site's is a LEAK (isolation broke). They are different problems.
#   probe <n> <host> <path> <want> <bad> [cookie jar]
probe() {
    local n=$1 host=$2 path=$3 want=$4 bad=$5 jar=${6:-}
    local body
    if ! body=$(curl -fsS ${jar:+-b "$jar"} -A octane-hammer "${BASE}${path}" -H "Host: ${host}"); then
        echo "FAIL host=${host} path=${path} n=${n}" >> "${FAILS}"
    elif ! grep -q "${want}" <<<"${body}" || grep -q "${bad}" <<<"${body}"; then
        echo "LEAK host=${host} path=${path} n=${n}" >> "${LEAKS}"
    fi
}
export -f probe
export BASE FAILS LEAKS

echo "▶ storefront: ${REQUESTS} interleaved requests at ${CONCURRENCY}-way concurrency…"
seq 1 "${REQUESTS}" | xargs -P "${CONCURRENCY}" -I{} bash -c '
    if (( {} % 2 == 0 )); then probe {} anvinh.platform.test / "An Vinh" "Other Co"
    else                       probe {} other.platform.test  / "Other Co" "An Vinh"; fi
'

echo "▶ support sign-in: staff enter each site as its owner, two browsers, interleaved…"
LINKS=$(php artisan tinker --execute '
use App\Modules\Admin\Support\SupportSignIn;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Models\Domain;
use App\Modules\Tenancy\Models\Site;
// One staff member per site: a staff member has one open support session at a time, and entering
// a second one ends the first.
foreach (["anvinh.platform.test" => "o@anvinh.test", "other.platform.test" => "o@other.test"] as $host => $owner) {
    $staff = new User;
    $staff->forceFill(["name" => "Hammer Staff ".$host, "email" => "staff@".$host, "password" => "x", "email_verified_at" => now()])->save();
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole("support"));
    $site = Site::query()->findOrFail(Domain::query()->where("hostname", $host)->value("site_id"));
    $member = User::query()->where("email", $owner)->firstOrFail();
    echo "LINK ".$host." ".app(SupportSignIn::class)->issue($staff, $site, $member, "hammer", 15, "octane-hammer").PHP_EOL;
}
' | grep '^LINK ')

JAR_A="$(mktemp)"
JAR_B="$(mktemp)"
for pair in "anvinh.platform.test:${JAR_A}" "other.platform.test:${JAR_B}"; do
    host=${pair%%:*}
    jar=${pair#*:}
    token=$(awk -v h="${host}" '$2 == h { print $3 }' <<<"${LINKS}")
    code=$(curl -s -o /dev/null -w '%{http_code}' -c "${jar}" -A octane-hammer -H "Host: ${host}" "${BASE}/admin/support/enter?token=${token}")
    if [[ "${code}" != 303 ]]; then
        echo "❌ support sign-in did not open on ${host} (HTTP ${code})"
        exit 1
    fi
done
export JAR_A JAR_B

seq 1 "${REQUESTS}" | xargs -P "${CONCURRENCY}" -I{} bash -c '
    if (( {} % 2 == 0 )); then probe {} anvinh.platform.test /admin Owner-Alpha Owner-Beta "${JAR_A}"
    else                       probe {} other.platform.test  /admin Owner-Beta Owner-Alpha "${JAR_B}"; fi
'

echo "▶ permission change: every worker loads the permissions, another process takes one away…"
# Each Octane worker keeps the loaded permissions in its own memory. A permission taken from a role
# by another process (here artisan, like rbac:sync or a second worker saving a group) must stop
# working on EVERY worker at its next request, not when the worker recycles. Same browser as the
# owner of anvinh above.
STALE="$(mktemp)"
export STALE
# A member without the permission gets the screen's no-permission card (data-state="noperm", still a
# 200) in place of the list, so the body tells the two apart, not the status alone.
content_probe() {
    local n=$1 want=$2 code body noperm=no
    body="$(mktemp)"
    code=$(curl -s -o "${body}" -w '%{http_code} %{redirect_url}' -b "${JAR_A}" -A octane-hammer -H "Host: anvinh.platform.test" "${BASE}/admin/content")
    grep -q 'data-state="noperm"' "${body}" && noperm=yes
    rm -f "${body}"
    if [[ "${want}" == allowed && ( "${code}" != "200 " || "${noperm}" == yes ) ]]; then
        echo "FAIL host=anvinh.platform.test path=/admin/content n=${n} got=${code} noperm=${noperm} (before the change)" >> "${FAILS}"
    elif [[ "${want}" == denied && "${code}" == "200 " && "${noperm}" == no ]]; then
        echo "STALE n=${n}: the content list still opened after entries.view was taken away" >> "${STALE}"
    elif [[ "${want}" == denied && "${code}" != "403 " && "${code}" != "200 " ]]; then
        echo "FAIL host=anvinh.platform.test path=/admin/content n=${n} got=${code} (after the change)" >> "${FAILS}"
    fi
}
export -f content_probe

seq 1 "${REQUESTS}" | xargs -P "${CONCURRENCY}" -I{} bash -c 'content_probe {} allowed'

quietly php artisan tinker --execute '
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\Domain;
$site = (int) Domain::query()->where("hostname", "anvinh.platform.test")->value("site_id");
app(Tenancy::class)->enter($site, fn () => Role::findByName("owner", PermissionRegistry::GUARD)->revokePermissionTo("entries.view"));
'

seq 1 "${REQUESTS}" | xargs -P "${CONCURRENCY}" -I{} bash -c 'content_probe {} denied'

if [[ -s "${STALE}" ]]; then
    echo "❌ STALE PERMISSION: $(wc -l <"${STALE}") of ${REQUESTS} requests still passed a permission another process had taken away:"
    head -5 "${STALE}"
fi

echo "▶ open tabs: one of two websites is suspended while its sign-in page is open in a browser…"
# Livewire judges the page an update came from, and skips that for a component of the same page of the same
# website as the one before it. A worker that kept that memory from one request to the next would let the tab
# through after the suspension, so the last update every worker serves before it is one of that very tab.
OPENTAB="$(mktemp)"
export OPENTAB
for host in anvinh.platform.test other.platform.test; do
    jar="$(mktemp)"
    page="$(mktemp)"
    curl -fsS -c "${jar}" -A octane-hammer -H "Host: ${host}" "${BASE}/admin/login" -o "${page}"
    # The page's own form token and snapshot, as its script sends them back.
    php -r '
        $html = (string) file_get_contents($argv[1]);
        $ok = preg_match("/data-csrf=\"([^\"]+)\"/", $html, $token) && preg_match("/wire:snapshot=\"([^\"]*)\"/", $html, $snapshot);
        if (! $ok) {
            fwrite(STDERR, "no snapshot or form token on the sign-in page\n");
            exit(1);
        }
        echo json_encode(["_token" => $token[1], "components" => [["snapshot" => html_entity_decode($snapshot[1], ENT_QUOTES), "updates" => (object) [], "calls" => []]]]);
    ' "${page}" > "${page}.json"
    declare -x "TAB_${host%%.*}=${page}.json" "TABJAR_${host%%.*}=${jar}"
done
#   tab_probe <n> <site> <code wanted>
# A tab that goes on working (200) is the fault looked for; any other unexpected code is a failed request.
tab_probe() {
    local tab="TAB_$2" jar="TABJAR_$2" code
    code=$(curl -s -o /dev/null -w '%{http_code}' -b "${!jar}" -A octane-hammer -H "Host: $2.platform.test" \
        -H 'Content-Type: application/json' -H 'X-Livewire: 1' --data-binary "@${!tab}" "${BASE}/livewire/update")
    if [[ "${code}" == "$3" ]]; then
        return
    fi
    if [[ "${code}" == 200 ]]; then
        echo "OPEN TAB of $2 n=$1: got 200, wanted $3" >> "${OPENTAB}"
    else
        echo "FAIL host=$2.platform.test path=/livewire/update n=$1 got=${code}, wanted $3" >> "${FAILS}"
    fi
}
export -f tab_probe

seq 1 "${REQUESTS}" | xargs -P "${CONCURRENCY}" -I{} bash -c '
    if (( {} % 2 == 0 )); then tab_probe {} anvinh 200
    else                       tab_probe {} other  200; fi
'
seq 1 "${REQUESTS}" | xargs -P "${CONCURRENCY}" -I{} bash -c 'tab_probe {} other 200'
quietly php artisan tinker --execute '
DB::connection("pgsql_admin")->update("update sites set status = ? where id = (select site_id from domains where hostname = ?)", ["suspended", "other.platform.test"]);
'
seq 1 "${REQUESTS}" | xargs -P "${CONCURRENCY}" -I{} bash -c 'tab_probe {} other 403'
seq 1 "${REQUESTS}" | xargs -P "${CONCURRENCY}" -I{} bash -c 'tab_probe {} anvinh 200'
if [[ -s "${OPENTAB}" ]]; then
    echo "❌ OPEN TAB: $(wc -l <"${OPENTAB}") update(s) of a suspended website were not refused:"
    head -5 "${OPENTAB}"
fi

if [[ -s "${FAILS}" || -s "${LEAKS}" || -s "${STALE}" || -s "${OPENTAB}" ]]; then
    exit 1
fi

echo "✅ No tenant leak across ${REQUESTS} storefront + ${REQUESTS} support-session admin requests, interleaved on a real Octane worker pool."
echo "✅ A permission taken away by another process was refused on all ${REQUESTS} following requests, on every worker."
echo "✅ The open tab of a suspended website was refused in all ${REQUESTS} updates, on every worker; the same page of a website still open went on working."
