#!/usr/bin/env bash
set -e

BP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

fail() { echo "FAIL: $*" >&2; exit 1; }

for f in "${BP_DIR}/bin/detect" "${BP_DIR}/bin/compile" "${BP_DIR}/bin/release" "${BP_DIR}/bin/common.sh" "${BP_DIR}/support/20-freshrss.sh"; do
  bash -n "${f}" || fail "syntax error in ${f}"
done
if command -v shellcheck >/dev/null 2>&1; then
  shellcheck "${BP_DIR}/bin/detect" "${BP_DIR}/bin/compile" "${BP_DIR}/bin/release" "${BP_DIR}/bin/common.sh" "${BP_DIR}/support/20-freshrss.sh" || fail "shellcheck failed"
fi
if command -v php >/dev/null 2>&1; then
  php -l "${BP_DIR}/support/freshrss-setup.php" >/dev/null || fail "php syntax error in freshrss-setup.php"
fi
echo "OK: syntax valid"

for f in bin/detect bin/compile bin/release; do
  mode=$(git -C "${BP_DIR}" ls-files -s "${f}" | awk '{print $1}')
  [ "${mode}" = "100755" ] || fail "${f} is not executable in git (${mode})"
done
echo "OK: bin/* are executable in git"

work="$(mktemp -d)"
trap 'rm -rf "${work}"' EXIT

app="${work}/app"
cache="${work}/cache"
env_dir="${work}/env"
mkdir -p "${app}" "${cache}" "${env_dir}"

if "${BP_DIR}/bin/detect" "${app}" >/dev/null 2>&1; then
  fail "detect should reject an app dir without the marker file"
fi
touch "${app}/freshrss.buildpack"
"${BP_DIR}/bin/detect" "${app}" | grep -q "FreshRSS" || fail "detect should accept the marker file"
echo "OK: detect honours the freshrss.buildpack marker"

echo "1.31.0" > "${env_dir}/FRESHRSS_VERSION"
"${BP_DIR}/bin/compile" "${app}" "${cache}" "${env_dir}" >/dev/null || fail "compile failed"

[ -f "${app}/FreshRSS/p/index.php" ] || fail "FreshRSS/p/index.php missing after compile"
[ -f "${app}/FreshRSS/cli/do-install.php" ] || fail "FreshRSS/cli/do-install.php missing after compile"
[ -f "${app}/.profile.d/20-freshrss.sh" ] || fail ".profile.d/20-freshrss.sh missing after compile"
[ -f "${app}/bin/freshrss-setup.php" ] || fail "bin/freshrss-setup.php missing after compile"
[ -d "${app}/FreshRSS/data" ] || fail "FreshRSS/data missing after compile"
echo "OK: compile downloaded and staged FreshRSS"

release_out="$("${BP_DIR}/bin/release" "${app}")"
echo "${release_out}" | grep -q '^---$' || fail "release output is not YAML"
echo "OK: release produces valid YAML"

echo "SMOKE TEST PASSED"
