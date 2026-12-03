#!/usr/bin/env bash
set -Eeuo pipefail
API_ROOT="$(cd "$(dirname "$0")/.." && pwd -P)"
PORTAL_ROOT="${CHECADOR_PORTAL3_ROOT:-/home/silvinol/Proyectos/Portal3}"
PORTAL_ROOT="$(cd "$PORTAL_ROOT" && pwd -P)"
TROOT="$(mktemp -d /tmp/checador-m11-e2e-wrapper-XXXXXXXX)"
chmod 700 "$TROOT"
cleanup() {
  if [[ "$TROOT" =~ ^/tmp/checador-m11-e2e-wrapper-[A-Za-z0-9]+$ && "$(realpath "$TROOT")" == "$TROOT" && "$(stat -c %u "$TROOT")" == "$(id -u)" ]]; then rm -rf -- "$TROOT"; fi
}
trap cleanup EXIT
export M11_WRAPPER_DIR="$TROOT" M11_WRAPPER_PORTAL="$PORTAL_ROOT"
python3 - <<'PY'
import os
from pathlib import Path
t=Path(os.environ['M11_WRAPPER_DIR']); portal=Path(os.environ['M11_WRAPPER_PORTAL'])
runner=(portal/'tests/run_checador_e2e_eight_hours.sh').read_text()
start='PORTAL3_E2E_ROOT="$(cd "$(dirname "$0")/.." && pwd)"'
anchor='for f in \\\n  migraciones/v2/2026_10_01_000001_create_v2_temporary_access_tables.sql'
call='  "$PORTAL3_E2E_ROOT/tests/checador_e2e_eight_hours_fixture.php"'
assert runner.count(start)==runner.count(anchor)==runner.count(call)==1
runner=runner.replace(start,'PORTAL3_E2E_ROOT="$M11_WRAPPER_PORTAL"',1)
runner=runner.replace(anchor,'mariadb --no-defaults -uroot --socket="$TROOT/mysql.sock" checador_batch_isolated_v1 < migraciones/v2/2026_12_02_000001_add_administrative_lateness_provenance.sql\n'+anchor,1)
runner=runner.replace(call,'  "$M11_WRAPPER_DIR/fixture.php"',1)
fixture=(portal/'tests/checador_e2e_eight_hours_fixture.php').read_text()
assertion_anchor="if ($service->calcularAcceptedThrough($db,$device,$gen)!==9) throw new RuntimeException('WATERMARK_NOT_COMPLETE');"
assert fixture.count(assertion_anchor)==1
fixture=fixture.replace(assertion_anchor,'require getenv("E2E_API_ROOT")."/tests/v2_m11_lateness_e2e_assertions.php";\n'+assertion_anchor,1)
(t/'fixture.php').write_text(fixture)
(t/'runner.sh').write_text(runner)
PY
CHECADOR_API_ROOT="$API_ROOT" bash "$TROOT/runner.sh"
