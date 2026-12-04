#!/usr/bin/env bash
# Runs ON the QA host, uploaded and invoked by .github/workflows/deploy-latoc-qa.yml
# (#337). GPL-2.0-or-later. Unpacks one reviewed commit's payload into its own
# release directory, stages a candidate build with the installer, then runs the
# installer's guarded `upgrade` (identity checks, verified backup, journaled
# phases, verification, read-only smoke). Never touches production: it refuses
# the production URL and the production deploy state directory (~/.latoc).
# Prints no secrets: only commit, ref, build hashes, backup name and versions.
set -euo pipefail
umask 077

DIR="${HOME}/.latoc-qa-deploy"
ENV_FILE="${DIR}/deploy.env"
die() { printf 'Refused: %s\n' "$*" >&2; exit 1; }
if [ -f "${ENV_FILE}" ]; then
  # shellcheck disable=SC1090
  . "${ENV_FILE}"
  rm -f "${ENV_FILE}"
fi
: "${QA_CONFIG:?}" "${QA_RELEASES:?}" "${QA_PHP_BIN:?}" "${QA_INSTALLATION_ID:?}" "${EXPECTED_URL:?}" "${EXPECTED_PHP:?}"
: "${DEPLOY_REF:?}" "${DEPLOY_SHA:?}" "${PAYLOAD_SHA256:?}" "${RUN_ID:?}" "${RUN_ATTEMPT:?}"

# Hard production guards, independent of any secret's value.
[ "${EXPECTED_URL}" = "https://latoc-qa.vayhub.org" ] || die "This script only deploys the QA site."
case "${QA_CONFIG}/" in "${HOME}/.latoc/"*) die "The QA configuration must not live in the production deploy state directory." ;; esac
case "${QA_RELEASES}/" in "${HOME}/.latoc/"*) die "QA releases must not live in the production deploy state directory." ;; esac
case "${DEPLOY_REF}" in latoc-ux|main) ;; *) die "Ref not allowed." ;; esac
[[ "${DEPLOY_SHA}" =~ ^[0-9a-f]{40}$ ]] || die "Invalid commit SHA."
[ -x "${QA_PHP_BIN}" ] || die "Configured PHP executable not found."
[ "$("${QA_PHP_BIN}" -r 'echo PHP_MAJOR_VERSION,".",PHP_MINOR_VERSION;')" = "${EXPECTED_PHP}" ] || die "PHP CLI is not ${EXPECTED_PHP}."
[ -f "${QA_CONFIG}" ] && [ -d "${QA_RELEASES}" ] || die "QA configuration or releases directory missing."

PAYLOAD="${DIR}/payload.tgz"
[ "$(sha256sum "${PAYLOAD}" | awk '{print $1}')" = "${PAYLOAD_SHA256}" ] || die "Uploaded payload checksum mismatch."
tar -tzf "${PAYLOAD}" | while IFS= read -r name; do
  case "${name}" in /*|*..*) die "Unsafe payload member." ;; tools|tools/*|inputs|inputs/*|./tools*|./inputs*) ;; *) die "Unexpected payload member." ;; esac
done

echo "Deploy: ref=${DEPLOY_REF} sha=${DEPLOY_SHA}"
REL="${QA_RELEASES}/${DEPLOY_SHA}"
if [ -d "${REL}" ]; then
  # Same commit again: the tools must be byte-identical to what is already there.
  CHECK="$(mktemp -d "${DIR}/check.XXXXXX")"
  tar -xzf "${PAYLOAD}" --no-same-owner -C "${CHECK}" tools
  diff -r -q "${CHECK}/tools" "${REL}/tools" >/dev/null || { rm -rf "${CHECK}"; die "Release directory for this commit has different tools; inspect it."; }
  rm -rf "${CHECK}"
  echo "Reusing release directory for this commit."
else
  TMP="$(mktemp -d "${QA_RELEASES}/.incoming.XXXXXX")"
  tar -xzf "${PAYLOAD}" --no-same-owner -C "${TMP}"
  mv "${TMP}" "${REL}"
fi
rm -f "${PAYLOAD}"

CANDIDATE="$(dirname "${QA_CONFIG}")/candidate-${DEPLOY_SHA}.json"
"${QA_PHP_BIN}" "${REL}/tools/installer.php" stage --config="${QA_CONFIG}" --inputs="${REL}/inputs" \
  --commit="${DEPLOY_SHA}" --output="${REL}/bundle" --candidate="${CANDIDATE}"

BACKUP="qa-${DEPLOY_SHA:0:12}-${RUN_ID}-${RUN_ATTEMPT}"
OUT="${DIR}/upgrade-${RUN_ID}-${RUN_ATTEMPT}.log"
"${QA_PHP_BIN}" "${REL}/tools/installer.php" upgrade --config="${QA_CONFIG}" --candidate="${CANDIDATE}" \
  --expect-url="${EXPECTED_URL}" --expect-installation="${QA_INSTALLATION_ID}" --expect-php="${EXPECTED_PHP}" \
  --backup-name="${BACKUP}" --deploy-ref="${DEPLOY_REF}" --deploy-sha="${DEPLOY_SHA}" | tee "${OUT}"
printf 'Result: %s\n' "$(tail -n 1 "${OUT}")"

# Receipt excerpt: identifies the deployed version; no secrets, paths or tester data.
"${QA_PHP_BIN}" -r '
  $c=json_decode(file_get_contents($argv[1]),true,512,JSON_THROW_ON_ERROR);
  $j=json_decode(file_get_contents($c["state"]."/installation.json"),true,512,JSON_THROW_ON_ERROR);
  echo "Receipt: ",json_encode(["status"=>$j["status"],"application_commit"=>$j["application_commit"],"deployment"=>$j["deployment"] ?? null,"php_web"=>$j["web"]["php"] ?? null,"php_cli"=>$j["wordpress"]["php"] ?? null,"core"=>$j["wordpress"]["core"] ?? null,"schema"=>$j["wordpress"]["schema"] ?? null,"verified_at"=>$j["verified_at"] ?? null],JSON_UNESCAPED_SLASHES),"\n";
' "${QA_CONFIG}"
