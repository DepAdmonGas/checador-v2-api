#!/usr/bin/env bash
set -euo pipefail
cd -- "$(dirname -- "$0")/.."
image=docker.io/library/mariadb:10.11.19
if ! podman image exists "$image"; then
    echo 'MariaDB 10.11.19 image must be available locally.' >&2
    exit 2
fi
scratch=$(mktemp -d /tmp/esmegas-bootstrap.XXXXXX)
container=
cleanup() {
    if [[ -n "$container" ]]; then podman rm --force --volumes "$container" >/dev/null; fi
    rm -rf -- "$scratch"
}
trap cleanup EXIT
mkdir "$scratch/socket"
chmod 777 "$scratch/socket"
container=$(podman run --detach --pull=never --network=none --security-opt label=disable \
    --hostname esmegas-bootstrap-test --volume "$scratch/socket:/bootstrap-socket:rw" \
    --env MARIADB_ALLOW_EMPTY_ROOT_PASSWORD=1 --env MARIADB_DATABASE=esmegas_bootstrap_test \
    "$image" --socket=/bootstrap-socket/mysql.sock --skip-networking --port=0 --server-id=719)
for i in {1..120}; do
    if podman exec "$container" mariadb --no-defaults --protocol=socket \
        --socket=/bootstrap-socket/mysql.sock -uroot -Nse \
        'SELECT @@port FROM information_schema.SCHEMATA WHERE SCHEMA_NAME="esmegas_bootstrap_test"' 2>/dev/null | grep -qx 0
    then
        env -i PATH="$PATH" php tests/esmegas_device_bootstrap_mariadb_tests.php "$scratch/socket/mysql.sock"
        exit 0
    fi
    sleep 0.25
done
echo 'Disposable MariaDB did not become ready.' >&2
exit 2
