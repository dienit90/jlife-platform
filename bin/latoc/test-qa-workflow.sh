#!/usr/bin/env bash
# Tests the safety logic of .github/workflows/deploy-latoc-qa.yml (#337 review
# B1/B2) by running the workflow's own step scripts, extracted verbatim, in the
# shell GitHub Actions uses for `shell: bash` (bash --noprofile --norc -eo
# pipefail). Needs only bash, git and awk; touches no host and no secrets.
# GPL-2.0-or-later.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
WF="$ROOT/.github/workflows/deploy-latoc-qa.yml"
W="$(mktemp -d)"; trap 'rm -rf "$W"' EXIT
PASSES=0
fail() { echo "FAIL: $*" >&2; exit 1; }
pass() { PASSES=$((PASSES + 1)); echo "PASS $*"; }

# step NAME: print the dedented `run: |` block of the step with that name.
step() {
  awk -v name="$1" '
    $0 ~ "^ *- name: " name "$" { found=1; next }
    found && !inrun && /^ *run: \|$/ { inrun=1; match($0, /^ */); key=RLENGTH; next }
    found && !inrun && /^ *- name: / { exit }
    inrun {
      if ($0 ~ /^ *$/) { print ""; next }
      match($0, /^ */); if (RLENGTH <= key) exit
      if (!indent) indent=RLENGTH
      print substr($0, indent + 1)
    }' "$WF"
}
# run_step NAME: run that step's script as GitHub would; output in $W/out.txt.
run_step() { step "$1" > "$W/step.sh"; [ -s "$W/step.sh" ] || fail "step '$1' not found"; bash --noprofile --norc -eo pipefail "$W/step.sh" > "$W/out.txt" 2>&1; }
expect_ok() { local label="$1"; shift; "$@" || { cat "$W/out.txt"; fail "$label: expected success"; }; pass "$label"; }
expect_fail() { local label="$1" fragment="$2"; shift 2
  if "$@"; then cat "$W/out.txt"; fail "$label: expected failure"; fi
  grep -qF -- "$fragment" "$W/out.txt" || { cat "$W/out.txt"; fail "$label: output lacks '$fragment'"; }
  pass "$label"; }

# --- Workflow-wide shell ------------------------------------------------------
grep -Eq '^defaults:$' "$WF" && awk '/^defaults:$/{d=1;next} d&&/^  run:$/{r=1;next} d&&r&&/^    shell: bash$/{ok=1} /^[^ ]/{d=0} END{exit !ok}' "$WF" \
  || fail "workflow must set defaults.run.shell: bash (pipefail)"
pass "every step runs with bash -eo pipefail"

# --- B1: host result handling ----------------------------------------------------
mkdir -p "$W/bin"
cat > "$W/bin/ssh" <<'EOF'
#!/usr/bin/env bash
cat "$FAKE_OUTPUT"; exit "${FAKE_EXIT:-0}"
EOF
chmod +x "$W/bin/ssh"
host() { # host EXIT OUTPUT-LINES...
  local code="$1"; shift; printf '%s\n' "$@" > "$W/remote-fixture.txt"
  PATH="$W/bin:$PATH" FAKE_OUTPUT="$W/remote-fixture.txt" FAKE_EXIT="$code" RUNNER_TEMP="$W" run_step 'Back up, upgrade and verify on the QA host'
}
UP='Result: {"result":"upgraded","from_commit":"a","application_commit":"b"}'
SAME='Result: {"result":"already-deployed","application_commit":"b"}'
expect_ok "upgraded result accepted" host 0 "Upgrade phase: verify" "$UP" "Receipt: {}"
expect_ok "already-deployed result accepted" host 0 "$SAME" "Receipt: {}"
expect_fail "host refusal fails the step through tee" "" host 1 "Refused: Not enough free space"
expect_fail "failed upgrade fails the step" "" host 1 "Refused: Upgrade NOT complete (phase code)"
expect_fail "non-zero exit fails even after a success line" "" host 1 "$UP" "Receipt failed"
expect_fail "exit 0 without a Result line fails" "did not report a completed upgrade" host 0 "Upgrade phase: verify"
expect_fail "exit 0 with an unexpected result fails" "did not report a completed upgrade" host 0 'Result: {"result":"refused"}'
expect_fail "a quoted success inside another line is not accepted" "did not report a completed upgrade" host 0 'Result: Refused: {"result":"upgraded",}'

# --- B2: deploy tooling must equal main -----------------------------------------
R="$W/repo"; git init -q "$R"; cd "$R"
git config user.email ci@example.test; git config user.name CI; git config commit.gpgsign false
mkdir -p bin/latoc plugins; echo guard > bin/latoc/qa-deploy.sh; echo v1 > plugins/app.php
git add -A; git commit -qm main; MAIN="$(git rev-parse HEAD)"
git checkout -qb latoc-ux; echo v2 > plugins/app.php; git commit -qam ux; SAME_TOOLS="$(git rev-parse HEAD)"
echo weakened > bin/latoc/qa-deploy.sh; git commit -qam tooling; CHANGED_TOOLS="$(git rev-parse HEAD)"
git checkout -q "$MAIN"
gate() { GITHUB_SHA="$MAIN" SHA="$1" GITHUB_OUTPUT="$W/gh-output" GITHUB_STEP_SUMMARY="$W/summary" run_step 'Require deploy tooling identical to main'; }
: > "$W/gh-output"
expect_ok "commit with main's bin/latoc accepted" gate "$SAME_TOOLS"
grep -qx "tools_tree=$(git rev-parse "$MAIN:bin/latoc")" "$W/gh-output" || fail "gate did not output main's tooling tree"
pass "gate outputs main's tooling tree"
expect_fail "commit with modified bin/latoc refused" "differs from main" gate "$CHANGED_TOOLS"
expect_fail "unknown commit refused" "has no bin/latoc" gate 0123456789abcdef0123456789abcdef01234567

deploy_check() { git checkout -q "$1"; SHA="$1" REF=latoc-ux TOOLS_TREE="$2" QA_URL=https://qa.example.test run_step 'Confirm the checked-out commit'; }
TREE="$(git rev-parse "$MAIN:bin/latoc")"
expect_ok "deploy job accepts checkout whose bin/latoc matches the gate" deploy_check "$SAME_TOOLS" "$TREE"
expect_fail "deploy job refuses checkout whose bin/latoc differs" "not the tooling the gate matched" deploy_check "$CHANGED_TOOLS" "$TREE"
expect_fail "deploy job refuses a missing gate tree" "not the tooling the gate matched" deploy_check "$SAME_TOOLS" ""

# --- No early-exit readers in a pipe (pipefail + SIGPIPE) ---------------------
# `cmd | grep -q` or `cmd | head` fails under pipefail when the reader stops
# early; that refused a valid commit on the first QA run (Dec 5).
if grep -vE '^ *#' "$WF" | grep -nE '\| *(grep -q|head)([^a-z]|$)'; then fail "workflow pipes into grep -q or head under pipefail"; fi
pass "no pipe into grep -q or head in the workflow"

echo "All $PASSES workflow safety checks passed."
