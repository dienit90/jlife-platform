#!/usr/bin/env bash
# Disposable-install upgrade tests for the guarded `upgrade` command (#337).
# GPL-2.0-or-later. CI only: needs PHP 8.4 (mysqli, zip, gd, exif, fileinfo,
# openssl), a local MySQL server reachable as root/root on 127.0.0.1:3306,
# curl, zip and network access to wordpress.org and GitHub releases.
#
# Everything lives in a fresh temporary directory and a fresh database. It
# installs a synthetic .test site with the real installer, adds synthetic data
# and an "owner edit", then checks: wrong-target refusals change nothing;
# backup failure stops before any change; a real upgrade preserves data and
# applies schema; a same-build rerun changes nothing; and interrupted upgrades
# are held in maintenance, refused by every other command, and resume safely.
set -euo pipefail
umask 077

REPO="$(cd "$(dirname "$0")/../.." && pwd)"
TOOLS="$REPO/bin/latoc"
W="$(mktemp -d "${RUNNER_TEMP:-/tmp}/latoc-upgrade-XXXXXX")"
PHP="$(command -v php)"
PORT=8099
HOST=latoc-ci.test
URL="http://$HOST"
DB=latoc_upgrade_ci
DB_USER=latoc_upgrade_ci
DB_PASS="ci-$(head -c 16 /dev/urandom | od -An -tx1 | tr -d ' \n')"
WP_CLI_VERSION=2.11.0
CORE_VERSION="$(jq -r '.core' "$REPO/.wp-env.json" | sed 's/.*#//')"
BASE=1111111111111111111111111111111111111111
NEXT=2222222222222222222222222222222222222222
NEXT2=3333333333333333333333333333333333333333
NEXT3=4444444444444444444444444444444444444444
PASSES=0
SERVER_PID=""

cleanup() { [ -n "$SERVER_PID" ] && kill "$SERVER_PID" 2>/dev/null || true; }
trap cleanup EXIT
fail() { echo "FAIL: $*" >&2; [ -f "$W/server.log" ] && tail -n 20 "$W/server.log" >&2; exit 1; }
pass() { PASSES=$((PASSES + 1)); echo "PASS $*"; }
installer() { "$PHP" "$TOOLS/installer.php" "$@"; }
state() { "$PHP" "$TOOLS/test-upgrade-state.php" "$W/private/installation.json"; }
journal() { jq -r "$1" "$W/state/installation.json"; }
http_code() { curl -s -o /dev/null -w '%{http_code}' -H "Host: $HOST" "http://127.0.0.1:$PORT$1"; }
wp_cli() { "$PHP" "$W/cli/wp-cli.phar" --path="$W/root" --url="$URL" "$@"; }

# refuse LABEL EXPECTED_MESSAGE_FRAGMENT COMMAND...: must exit non-zero with "Refused:".
refuse() {
  local label="$1" fragment="$2"; shift 2
  if "$@" >"$W/out.txt" 2>&1; then cat "$W/out.txt"; fail "$label: expected a refusal"; fi
  grep -q '^Refused:' "$W/out.txt" || { cat "$W/out.txt"; fail "$label: no refusal message"; }
  grep -qF -- "$fragment" "$W/out.txt" || { cat "$W/out.txt"; fail "$label: refusal did not mention '$fragment'"; }
  pass "refused: $label"
}
unchanged() { [ "$1" = "$(state)" ] || { echo "before: $1"; echo "after:  $(state)"; fail "$2: installation changed"; }; pass "nothing changed: $2"; }

echo "Work directory: $W"
# Host-like CLI settings for every PHP process (installer, WP-CLI, web server):
# enough memory for WP-CLI, and diagnostics on stderr so JSON output stays clean.
mkdir -p "$W/php-ini"
printf 'memory_limit=512M\ndisplay_errors=stderr\nerror_reporting=E_ALL & ~E_DEPRECATED\n' > "$W/php-ini/latoc-ci.ini"
export PHP_INI_SCAN_DIR="${PHP_INI_SCAN_DIR:-}:$W/php-ini"
mkdir -p "$W"/{cli,root,state,photos,backups,private,releases,core,production-root,src-base,src-next,src-next2,src-next3}
chmod 755 "$W/root" "$W/core" "$W/releases"
echo "synthetic live site" > "$W/production-root/index.html"
PRODUCTION_BEFORE="$(find "$W/production-root" -type f -exec sha256sum {} + | sort)"

# --- Tools and pinned inputs -------------------------------------------------
base_url="https://github.com/wp-cli/wp-cli/releases/download/v${WP_CLI_VERSION}/wp-cli-${WP_CLI_VERSION}.phar"
curl -fsSL -o "$W/cli/wp-cli.phar" "$base_url"
[ "$(curl -fsSL "$base_url.sha512" | awk '{print $1}')" = "$(sha512sum "$W/cli/wp-cli.phar" | awk '{print $1}')" ] || fail "WP-CLI checksum"
"$PHP" "$W/cli/wp-cli.phar" core download --version="$CORE_VERSION" --path="$W/core" --quiet
curl -fsSL -o "$W/polylang.3.9.2.zip" https://downloads.wordpress.org/plugin/polylang.3.9.2.zip

mysql -uroot -proot -h127.0.0.1 -e "CREATE DATABASE $DB; CREATE DATABASE latoc_production;" 2>/dev/null
mysql -uroot -proot -h127.0.0.1 -e "CREATE USER '$DB_USER'@'%' IDENTIFIED WITH mysql_native_password BY '$DB_PASS'" 2>/dev/null \
  || mysql -uroot -proot -h127.0.0.1 -e "CREATE USER '$DB_USER'@'%' IDENTIFIED BY '$DB_PASS'" 2>/dev/null
mysql -uroot -proot -h127.0.0.1 -e "GRANT ALL ON $DB.* TO '$DB_USER'@'%'" 2>/dev/null

# Plugin sources: BASE has a file the next build retires; each later build adds a canary.
for d in src-base src-next src-next2 src-next3; do
  for p in jlife-studies jlife-huddles jlife-challenges jlife-auth jlife-scripture; do cp -R "$REPO/plugins/$p" "$W/$d/"; done
done
echo "retired by the next build" > "$W/src-base/jlife-huddles/ci-retired.txt"
printf '<?php // CI upgrade canary (next)\n' > "$W/src-next/jlife-challenges/includes/ci-canary-next.php"
cp "$W/src-next/jlife-challenges/includes/ci-canary-next.php" "$W/src-next2/jlife-challenges/includes/"
cp "$W/src-next/jlife-challenges/includes/ci-canary-next.php" "$W/src-next3/jlife-challenges/includes/"
printf '<?php // CI upgrade canary (next2)\n' > "$W/src-next2/jlife-auth/ci-canary-next2.php"
cp "$W/src-next2/jlife-auth/ci-canary-next2.php" "$W/src-next3/jlife-auth/"
printf '<?php // CI upgrade canary (next3)\n' > "$W/src-next3/jlife-studies/ci-canary-next3.php"

# make_inputs DIR SOURCE: the same file set the QA workflow uploads.
make_inputs() {
  local dir="$1" src="$2"; mkdir -p "$dir"
  for p in jlife-studies jlife-huddles jlife-challenges jlife-auth jlife-scripture; do
    (cd "$src" && zip -qrX "$dir/$p.zip" "$p" -x "$p/vendor/*" "$p/tests/*" "$p/composer.*" "$p/phpunit.xml*" "$p/.phpunit.result.cache")
  done
  cp "$REPO/bin/deploy/latoc-landing.php" "$REPO/bin/deploy/latoc-landing-content.php" \
     "$REPO/content/reading-plans/2026-12-20_life-and-teachings-of-jesus_primary.json" \
     "$REPO/LICENSE" "$REPO/THIRD_PARTY_NOTICES.md" "$dir/"
}
cat > "$W/private/profile.json" <<EOF
{"version":"ci-synthetic","title":"LATOC CI","core_version":"$CORE_VERSION","approved_for_this_deployment":true,
 "rights_review":"CI-only disposable synthetic test; not a distribution approval.",
 "seed_scripts":["latoc-landing.php"],"reading_plans":["2026-12-20_life-and-teachings-of-jesus_primary.json"],"support_files":["latoc-landing-content.php"]}
EOF
make_inputs "$W/inputs-base" "$W/src-base"
cp "$W/polylang.3.9.2.zip" "$W/inputs-base/"
"$PHP" -r 'require $argv[1]; atomic_json($argv[2]."/manifest.json",["commit"=>$argv[3],"files"=>inventory($argv[2],["manifest.json"])]);' "$TOOLS/installer.php" "$W/inputs-base" "$BASE"
"$PHP" "$TOOLS/assemble.php" "$W/inputs-base" "$W/core" "$W/private/profile.json" "$W/releases/$BASE" | tee "$W/assemble.txt"
MANIFEST_SHA="$(sed -n 's/.*SHA256: //p' "$W/assemble.txt")"

cat > "$W/private/mail.json" <<EOF
{"site_url":"$URL","mode":"blocked","recipient_policy":"allowlist","approved_recipients":["tester@example.test"]}
EOF
INSTALLATION_ID="ci-upgrade-$(head -c 6 /dev/urandom | od -An -tx1 | tr -d ' \n')"
cat > "$W/private/installation.json" <<EOF
{"format":1,"installation_id":"$INSTALLATION_ID","url":"$URL","local_http":true,"probe_origin":"http://127.0.0.1:$PORT",
 "root":"$W/root","state":"$W/state","photos":"$W/photos","backups":"$W/backups","core_source":"$W/core",
 "bundle":"$W/releases/$BASE","manifest_sha256":"$MANIFEST_SHA","php_branch":"8.4","php_bin":"$PHP","wp_cli":"$W/cli/wp-cli.phar",
 "database":{"host":"127.0.0.1","port":3306,"name":"$DB","user":"$DB_USER","password":"$DB_PASS","prefix":"latoc_"},
 "administrator":{"login":"ci-owner","email":"owner@example.test","password":"$DB_PASS-administrator"},
 "mail_file":"$W/private/mail.json","protected_roots":["$W/production-root"],"protected_databases":["latoc_production"]}
EOF
chmod 600 "$W/private/"*.json
CFG="$W/private/installation.json"

PHP_CLI_SERVER_WORKERS=4 "$PHP" -S "127.0.0.1:$PORT" -t "$W/root" "$REPO/bin/cloud-dev-router.php" >"$W/server.log" 2>&1 &
SERVER_PID=$!

# --- Fresh install (unchanged v1 path) ---------------------------------------
installer install --config="$CFG"
wp_cli eval-file "$TOOLS/test-upgrade-fixture.php"
installer verify --config="$CFG"
[ "$(http_code /)" = 200 ] || fail "front page after install"
pass "fresh synthetic install verified with fixture data"

# stage CANDIDATE_SHA SOURCE: build a candidate release the way the QA workflow does.
stage() {
  local sha="$1" src="$2"; rm -rf "$W/inputs-$sha"
  make_inputs "$W/inputs-$sha" "$src"
  installer stage --config="$CFG" --inputs="$W/inputs-$sha" --commit="$sha" --output="$W/releases/$sha" --candidate="$W/private/candidate-$sha.json"
}
# up CANDIDATE_FILE DEPLOY_SHA BACKUP_NAME [EXPECT_URL] [EXPECT_INSTALLATION] [EXPECT_PHP]
up() {
  installer upgrade --config="$CFG" --candidate="$1" --deploy-sha="$2" --backup-name="$3" --deploy-ref=latoc-ux \
    --expect-url="${4:-$URL}" --expect-installation="${5:-$INSTALLATION_ID}" --expect-php="${6:-8.4}"
}
upgrade() { up "$W/private/candidate-$1.json" "$1" "$2"; } # upgrade SHA BACKUP_NAME

stage "$NEXT" "$W/src-next"
[ -f "$W/private/candidate-$NEXT.json" ] && [ "$(stat -c %a "$W/private/candidate-$NEXT.json")" = 600 ] || fail "candidate config not private"
S0="$(state)"
pass "candidate staged without touching the installation"

# --- 1. Wrong target: refused before any mutation -----------------------------
refuse "wrong expected URL" "Wrong target" up "$W/private/candidate-$NEXT.json" "$NEXT" t1 https://latoc.example.org
unchanged "$S0" "wrong expected URL"
refuse "wrong installation ID" "installation ID" up "$W/private/candidate-$NEXT.json" "$NEXT" t2 "$URL" some-other-installation
refuse "wrong PHP branch" "PHP branch" up "$W/private/candidate-$NEXT.json" "$NEXT" t3 "$URL" "$INSTALLATION_ID" 8.2
refuse "SHA not the staged build" "requested commit" up "$W/private/candidate-$NEXT.json" "$NEXT2" t4
jq --arg n latoc_production '.database.name=$n' "$W/private/candidate-$NEXT.json" > "$W/private/bad-db.json"; chmod 600 "$W/private/bad-db.json"
refuse "candidate pointing at a protected database" "Protected database" up "$W/private/bad-db.json" "$NEXT" t5
jq '.database.prefix="other_"' "$W/private/candidate-$NEXT.json" > "$W/private/bad-prefix.json"; chmod 600 "$W/private/bad-prefix.json"
refuse "candidate changing more than the build" "more than the build" up "$W/private/bad-prefix.json" "$NEXT" t6
jq --arg r "$W/production-root" '.root=$r' "$W/private/candidate-$NEXT.json" > "$W/private/bad-root.json"; chmod 600 "$W/private/bad-root.json"
refuse "candidate pointing at the live document root" "protected existing installation" up "$W/private/bad-root.json" "$NEXT" t7
echo '<?php // unexpected' > "$W/root/wp-content/plugins/jlife-auth/unexpected.php"
refuse "installed code drift" "Installed code differs" upgrade "$NEXT" t8
rm "$W/root/wp-content/plugins/jlife-auth/unexpected.php"
unchanged "$S0" "all wrong-target refusals"

# --- 2. Backup failure: stop before any change --------------------------------
chmod 500 "$W/backups"
refuse "unwritable backup location" "Pre-upgrade backup failed" upgrade "$NEXT" t9
chmod 700 "$W/backups"
unchanged "$S0" "backup location failure"
LATOC_TEST_INTERRUPT=backup refuse "backup interrupted" "Pre-upgrade backup failed" upgrade "$NEXT" t10
unchanged "$S0" "backup interruption"
LATOC_TEST_FREE_BYTES=1048576 refuse "not enough free space for the backup" "Not enough free space" upgrade "$NEXT" t11
unchanged "$S0" "free-space preflight"

# --- 3. Data-preserving upgrade with a pending schema migration ---------------
# Start where production really is: DB version 14 when the build targets 15 or later (so v15/v16 are the
# pending steps); on a build whose target is 14 (main) there is nothing above 14, so start at 13.
TARGET="$(sed -n "s/^const JLIFE_CHALLENGES_DB_VERSION = '\([0-9]*\)';/\1/p" "$REPO/plugins/jlife-challenges/includes/schema.php")"
if [ "$TARGET" -ge 15 ]; then START=14; else START=13; fi
# Direct SQL on purpose: WP-CLI would load the plugins, and plugins_loaded runs the pending schema migration
# before the installer does (which would also make the installer's schema phase a no-op).
sql() { mysql -uroot -proot -h127.0.0.1 -N -B "$DB" -e "$1" 2>/dev/null; }
groups_probe() {
  local col secret=0
  col="$(sql "SHOW COLUMNS FROM latoc_jlife_groups LIKE 'invite_secret'")"
  [ -n "$col" ] && secret="IF(invite_secret IS NULL,0,1)"
  jq -cn --argjson column "$([ -n "$col" ] && echo true || echo false)" \
    --arg end "$(sql "SELECT end_date FROM latoc_jlife_campaigns WHERE campaign_key='ci-upgrade'")" \
    --argjson rows "$(sql "SELECT COALESCE(JSON_ARRAYAGG(JSON_OBJECT('name',name,'status',status,'invite_hash',invite_hash,'invite_expires',DATE_FORMAT(invite_expires,'%Y-%m-%d %H:%i:%s'),'has_secret',($secret))),JSON_ARRAY()) FROM latoc_jlife_groups WHERE name LIKE 'CI invite %'")" \
    '{column:$column,campaign_end:$end,rows:($rows|sort_by(.name))}'
}
stored_version() { sql "SELECT option_value FROM latoc_options WHERE option_name='jlife_challenges_db_version'"; }
# Make the "before" state physically the older schema, not just the stored number. CI checks out one tree, so
# a genuine older plugin build is not available here: install the current build, then remove exactly the column
# the pending migration adds (v16: groups.invite_secret; on a v14 target: v14's group_shares.starter) and set the
# stored version. WP-CLI/plugins are NOT loaded from here until the installer upgrade (that would migrate early).
column_present() { [ -n "$(sql "SHOW COLUMNS FROM latoc_jlife_$1 LIKE '$2'")" ]; }
if [ "$TARGET" -ge 16 ]; then PROBE_TABLE=groups; PROBE_COLUMN=invite_secret; else PROBE_TABLE=group_shares; PROBE_COLUMN=starter; fi
column_present "$PROBE_TABLE" "$PROBE_COLUMN" || fail "fixture install lacks $PROBE_TABLE.$PROBE_COLUMN"
sql "ALTER TABLE latoc_jlife_$PROBE_TABLE DROP COLUMN $PROBE_COLUMN"
sql "UPDATE latoc_options SET option_value='$START' WHERE option_name='jlife_challenges_db_version'"
echo "Schema: stored $START, build target $TARGET; $PROBE_TABLE.$PROBE_COLUMN dropped to match"
GROUPS_BEFORE="$(groups_probe)"
[ "$(jq '.rows | length' <<<"$GROUPS_BEFORE")" = 5 ] || fail "fixture invite-code groups missing"
[ "$(stored_version)" = "$START" ] || fail "schema moved to $(stored_version) before the installer upgrade (something loaded the plugins)"
! column_present "$PROBE_TABLE" "$PROBE_COLUMN" || fail "$PROBE_TABLE.$PROBE_COLUMN present before the installer upgrade"
pass "before the installer upgrade: stored version $START and $PROBE_TABLE.$PROBE_COLUMN physically absent; the installer does the migration"
BEFORE="$(state)"
upgrade "$NEXT" qa-next | tee "$W/out.txt"
grep -q '"result":"upgraded"' "$W/out.txt" || fail "upgrade result"
AFTER="$(state)"
for key in data uploads photos mail; do
  [ "$(jq -c ".$key" <<<"$BEFORE")" = "$(jq -c ".$key" <<<"$AFTER")" ] || fail "upgrade changed $key"
done
pass "accounts, campaign, group, reflection, pages (owner edit), uploads, photos and mail policy preserved"
[ "$(jq -r '.schema["jlife-challenges"]' <<<"$AFTER")" = "$(sed -n "s/^const JLIFE_CHALLENGES_DB_VERSION = '\([0-9]*\)';/\1/p" "$REPO/plugins/jlife-challenges/includes/schema.php")" ] || fail "schema not upgraded"
column_present "$PROBE_TABLE" "$PROBE_COLUMN" || fail "$PROBE_TABLE.$PROBE_COLUMN still absent after the installer upgrade"
pass "pending schema migration ($START -> $TARGET) applied by the installer; $PROBE_TABLE.$PROBE_COLUMN absent -> present"

# v15 (invite codes extended to the campaign end) and v16 (invite_secret column): only when the build has them.
GROUPS_AFTER="$(groups_probe)"
row() { jq -c --arg n "$2" '.rows[] | select(.name==$n)' <<<"$1"; }
if [ "$TARGET" -ge 15 ]; then
  CAMPAIGN_END="$(jq -r .campaign_end <<<"$GROUPS_AFTER") 23:59:59" # fixture campaign is UTC
  for n in "CI invite valid-earlier" "CI invite expired" "CI invite revoked" "CI invite disabled group" "CI invite later-expiry"; do
    b="$(row "$GROUPS_BEFORE" "$n")"; a="$(row "$GROUPS_AFTER" "$n")"
    [ "$(jq -r .invite_hash <<<"$b")" = "$(jq -r .invite_hash <<<"$a")" ] || fail "v15: invite hash changed for '$n' (a code rotated)"
    [ "$(jq -r .status <<<"$b")" = "$(jq -r .status <<<"$a")" ] || fail "v15: status changed for '$n'"
    if [ "$n" = "CI invite valid-earlier" ]; then
      [ "$(jq -r .invite_expires <<<"$a")" = "$CAMPAIGN_END" ] || fail "v15: valid earlier expiry not extended to $CAMPAIGN_END"
      [ "$(jq -r .invite_expires <<<"$b")" \< "$CAMPAIGN_END" ] || fail "v15: fixture expiry was not earlier than the campaign end"
    else
      [ "$(jq -r .invite_expires <<<"$b")" = "$(jq -r .invite_expires <<<"$a")" ] || fail "v15: expiry changed for '$n'"
    fi
  done
  pass "v15: only the still-valid earlier expiry was extended to the campaign end; expired, revoked, disabled and later-expiry rows unchanged; every invite hash unchanged"
  [ "$(jq -c '[.rows[] | select(.invite_hash != "") | .invite_hash] | sort' <<<"$GROUPS_BEFORE")" = "$(jq -c '[.rows[] | select(.invite_hash != "") | .invite_hash] | sort' <<<"$GROUPS_AFTER")" ] || fail "v15: invite hash set changed"
  pass "v15: existing invite codes still resolve to the same groups (hash and group unchanged)"
else
  echo "skipped: schema < 15 (build target $TARGET): v15 invite-expiry assertions"
fi
if [ "$TARGET" -ge 16 ]; then
  [ "$(jq -r .column <<<"$GROUPS_AFTER")" = true ] || fail "v16: groups.invite_secret column missing"
  [ "$(jq '[.rows[] | select(.has_secret != 0)] | length' <<<"$GROUPS_AFTER")" = 0 ] || fail "v16: invite_secret is not NULL on an existing row"
  [ "$(sql "SHOW COLUMNS FROM latoc_jlife_groups LIKE 'invite_secret'" | cut -f3)" = YES ] || fail "v16: invite_secret is not nullable"
pass "v16: groups.invite_secret absent before, present and nullable after; NULL on every existing row, nothing rotated"
else
  echo "skipped: schema < 16 (build target $TARGET): v16 invite_secret assertions"
fi
[ "$(journal .status)" = complete ] && [ "$(journal .application_commit)" = "$NEXT" ] && [ "$(journal .deployment.sha)" = "$NEXT" ] && [ "$(journal .deployment.ref)" = latoc-ux ] || fail "receipt"
[ "$(journal '.upgrades[0].backup.manifest_sha256')" = "$(sha256sum "$W/backups/qa-next/manifest.json" | awk '{print $1}')" ] || fail "backup reference"
[ "$(journal 'has("upgrade")')" = false ] || fail "upgrade marker left behind"
pass "receipt records commit, ref and the verified backup"
[ -f "$W/root/wp-content/plugins/jlife-challenges/includes/ci-canary-next.php" ] || fail "new file missing"
[ ! -e "$W/root/wp-content/plugins/jlife-huddles/ci-retired.txt" ] || fail "retired file still present"
[ "$(jq -r .bundle "$CFG")" = "$W/releases/$NEXT" ] && [ ! -e "$W/private/candidate-$NEXT.json" ] || fail "configuration not switched"
[ "$(jq -r '.maintenance' <<<"$AFTER")" = false ] && [ "$(http_code /)" = 200 ] || fail "site not reopened"
installer verify --config="$CFG" >/dev/null || fail "ordinary verify after upgrade"
pass "new code applied, retired file removed, site reopened, ordinary verify passes"

# --- 4. Same-build rerun is safe ---------------------------------------------
S1="$(state)"
stage "$NEXT" "$W/src-next"
upgrade "$NEXT" qa-next-again | tee "$W/out.txt"
grep -q '"result":"already-deployed"' "$W/out.txt" || fail "same-build result"
S2="$(state)"
for key in code data uploads photos mail backups config maintenance; do
  [ "$(jq -c ".$key" <<<"$S1")" = "$(jq -c ".$key" <<<"$S2")" ] || fail "same-build rerun changed $key"
done
[ "$(groups_probe)" = "$GROUPS_AFTER" ] || fail "same-build rerun changed invite-code rows"
pass "same-build rerun: verified, no backup, no code/data/config change, invite-code rows identical (v15/v16 idempotent)"

# --- 5. Interrupted upgrade (mid-code): held, refused elsewhere, resumable -----
stage "$NEXT2" "$W/src-next2"
LATOC_TEST_INTERRUPT=code-partial refuse "interrupted mid-code" "Upgrade NOT complete" upgrade "$NEXT2" qa-next2
[ "$(journal .status)" = upgrading ] && [ "$(journal .upgrade.status)" = failed ] && [ "$(journal .upgrade.failed_phase)" = code ] || fail "interrupted journal"
[ -f "$W/state/maintenance" ] && [ "$(http_code /)" = 503 ] || fail "interrupted site not held"
pass "interrupted upgrade recorded as failed; site held in maintenance (503)"
refuse "verify during interrupted upgrade" "Interrupted or failed upgrade" installer verify --config="$CFG"
refuse "backup during interrupted upgrade" "Interrupted or failed upgrade" installer backup --config="$CFG" --name=during
refuse "resume (install) during interrupted upgrade" "Interrupted or failed upgrade" installer resume --config="$CFG"
stage "$NEXT3" "$W/src-next3"
refuse "a different upgrade during an interrupted one" "different upgrade" upgrade "$NEXT3" qa-other
upgrade "$NEXT2" qa-next2-retry | tee "$W/out.txt"
grep -q 'Resuming interrupted upgrade' "$W/out.txt" && grep -q '"result":"upgraded"' "$W/out.txt" || fail "resume"
[ ! -e "$W/backups/qa-next2-retry" ] || fail "resume took a second backup"
[ "$(journal .application_commit)" = "$NEXT2" ] && [ "$(journal '.upgrades | length')" = 2 ] && [ ! -f "$W/state/maintenance" ] || fail "resumed receipt"
[ "$(jq -c .data <<<"$(state)")" = "$(jq -c .data <<<"$BEFORE")" ] || fail "data changed across interrupted upgrade"
pass "explicit rerun resumed from the journal and completed with data preserved"

# --- 6. Failure during verification is never reported as success -------------
rm -f "$W/private/candidate-$NEXT3.json"; stage "$NEXT3" "$W/src-next3"
LATOC_TEST_INTERRUPT=verify refuse "failure during verification" "Upgrade NOT complete" upgrade "$NEXT3" qa-next3
[ "$(journal .status)" = upgrading ] && [ "$(journal .application_commit)" = "$NEXT2" ] && [ -f "$W/state/maintenance" ] || fail "verify failure receipt"
pass "verification failure: receipt still names the previous build and status upgrading"
upgrade "$NEXT3" qa-next3-retry >/dev/null
[ "$(journal .status)" = complete ] && [ "$(journal .application_commit)" = "$NEXT3" ] || fail "resume after verify failure"
pass "rerun after verification failure completed"

# --- 7. Schema downgrade (older build) refused before change -------------------
mysql -uroot -proot -h127.0.0.1 "$DB" -e "UPDATE latoc_options SET option_value='999' WHERE option_name='jlife_challenges_db_version'" 2>/dev/null
stage "$NEXT" "$W/src-next" >/dev/null 2>&1 || true
S3="$(state)"
refuse "older build against a newer schema" "Schema downgrade refused" upgrade "$NEXT" qa-downgrade
unchanged "$S3" "schema downgrade refusal"

[ "$PRODUCTION_BEFORE" = "$(find "$W/production-root" -type f -exec sha256sum {} + | sort)" ] || fail "decoy live root changed"
[ "$(mysql -uroot -proot -h127.0.0.1 -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='latoc_production'" 2>/dev/null)" = 0 ] || fail "decoy live database changed"
pass "decoy live document root and database untouched"
echo "$PASSES upgrade checks passed."
