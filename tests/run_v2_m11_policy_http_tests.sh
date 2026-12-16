#!/usr/bin/env bash
set -Eeuo pipefail

# Keep the historical focused entry point, but delegate to the maintained
# isolated M11 HTTP harness. It provisions the canonical access-audit fixture,
# dedicated read-only and writer-cut servers, and the MariaDB 10.11.19 socket DB.
SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
exec bash "$SCRIPT_DIR/run_v2_f02_m11_http_1011.sh" "$@"
