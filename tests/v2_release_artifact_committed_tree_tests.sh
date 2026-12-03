#!/usr/bin/env bash
set -euo pipefail
root="$(cd "$(dirname "$0")/.." && pwd -P)"
testroot="$(mktemp -d /tmp/checador-package-test-XXXXXXXX)"
trap 'rm -rf -- "$testroot"' EXIT
mkdir -p "$testroot/work/scripts" "$testroot/work/modelo/v2/journey" "$testroot/extracted"
printf 'gitdir: %s\n' "$(git -C "$root" rev-parse --absolute-git-dir)" > "$testroot/work/.git"
cp "$root/scripts/build_api_release_artifact.sh" "$testroot/work/scripts/"
printf 'LOCAL_UNREVIEWED_CONTENT\n' > "$testroot/work/modelo/v2/journey/JourneyEvaluationV2Controller.php"
printf 'LOCAL_UNTRACKED_CONTENT\n' > "$testroot/work/modelo/untracked-local.php"
printf 'LOCAL_UNREVIEWED_ROUTER\n' > "$testroot/work/index.php"
bash "$testroot/work/scripts/build_api_release_artifact.sh" "$testroot/release.tar.gz" >/dev/null
tar -xzf "$testroot/release.tar.gz" -C "$testroot/extracted"
git -C "$root" show HEAD:modelo/v2/journey/JourneyEvaluationV2Controller.php > "$testroot/expected-controller"
git -C "$root" show HEAD:index.php > "$testroot/expected-index"
git -C "$root" show HEAD:scripts/ChecadorE2EIsolation.php > "$testroot/expected-e2e-isolation"
cmp "$testroot/expected-controller" "$testroot/extracted/modelo/v2/journey/JourneyEvaluationV2Controller.php"
cmp "$testroot/expected-index" "$testroot/extracted/index.php"
cmp "$testroot/expected-e2e-isolation" "$testroot/extracted/scripts/ChecadorE2EIsolation.php"
test ! -e "$testroot/extracted/modelo/untracked-local.php"
test ! -e "$testroot/extracted/tests"
(cd "$testroot/extracted" && sha256sum -c SHA256SUMS >/dev/null)
echo 'RELEASE_HEAD_ONLY PASS (modified and untracked runtime excluded; checksums verified)'
