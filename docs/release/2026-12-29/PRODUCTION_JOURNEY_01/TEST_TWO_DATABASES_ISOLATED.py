#!/usr/bin/env python3
"""Install only synthetic API fixtures into two isolated canonical DB names."""
from pathlib import Path
import importlib.util
import io
import subprocess
import sys
import time
from contextlib import redirect_stdout

PACKAGE = Path(__file__).resolve().parents[1] / 'PRODUCTION_API_02'
IMAGE = 'docker.io/library/mariadb:10.11.19'
DATABASES = ('admongas_portal', 'bd_admongas_v2_preprod')


def run(args, **kwargs):
    return subprocess.run(args, check=True, text=True, capture_output=True, **kwargs)


def load_installer():
    spec = importlib.util.spec_from_file_location('production_api_02_install', PACKAGE / 'install.py')
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


def main():
    require(run(['podman', 'info', '--format', '{{.Host.Security.Rootless}}']).stdout.strip() == 'true', 'rootless Podman required')
    cid = run(['podman', 'run', '--rm', '-d', '--pull=never', '--network=none',
               '-e', 'MARIADB_ALLOW_EMPTY_ROOT_PASSWORD=yes', IMAGE,
               '--skip-networking', '--port=0']).stdout.strip()
    try:
        ready = False
        for _ in range(100):
            try:
                logs = run(['podman', 'logs', cid]).stdout
                if 'MariaDB init process done' in logs:
                    version = sql(cid, None, 'SELECT VERSION(),@@skip_networking,@@port;')
                    ready = version.startswith('10.11.19-MariaDB') and version.endswith('\t1\t0\n')
                    if ready:
                        break
            except (RuntimeError, subprocess.CalledProcessError):
                pass
            time.sleep(0.3)
        require(ready, 'isolated MariaDB 10.11.19 did not become ready')
        installer = load_installer()
        expected_tables = sum(int(row.split('\t')[2]) for row in (PACKAGE / 'FINAL.tsv').read_text().splitlines()
                              if row.split('\t')[0] == 'TABLES')
        require(expected_tables == 66, 'PRODUCTION_API_02 frozen FINAL signature does not describe 66 tables')
        for db in DATABASES:
            sql(cid, None, f'CREATE DATABASE `{db}` COLLATE utf8mb3_general_ci;')
            for fixture in ('tests/erp.sql', 'tests/history.sql'):
                sql(cid, db, (PACKAGE / fixture).read_text())
            batch = installer.plan('BASE')
            client = ['podman', 'exec', '-i', cid, *installer.OPTIONS, '-uroot', db]
            with redirect_stdout(io.StringIO()):
                installer.session(client, lambda session_sql, plan=batch:
                                  installer.apply(session_sql, 'BASE', plan))
            sql(cid, db, (PACKAGE / 'tests/portal.sql').read_text())
            batch = installer.plan('REMOTE')
            with redirect_stdout(io.StringIO()):
                installer.session(client, lambda session_sql, plan=batch:
                                  installer.apply(session_sql, 'REMOTE', plan))
            installer.verify(lambda statement, selected=db: sql(cid, selected, statement), 'FINAL')

        for db, value in zip(DATABASES, ('PRODUCTION_FIXTURE', 'PREPROD_FIXTURE')):
            sql(cid, db, 'CREATE TABLE journey_isolation_probe (id INT PRIMARY KEY, value VARCHAR(32) NOT NULL);')
            sql(cid, db, f"INSERT INTO journey_isolation_probe VALUES (1,'{value}');")
        observed = [sql(cid, db, 'SELECT value FROM journey_isolation_probe WHERE id=1;').strip() for db in DATABASES]
        require(observed == ['PRODUCTION_FIXTURE', 'PREPROD_FIXTURE'], 'logical databases crossed')
        for db in DATABASES:
            sql(cid, db, 'DROP TABLE journey_isolation_probe;')
            installer.verify(lambda statement, selected=db: sql(cid, selected, statement), 'FINAL')
        print('PASS MariaDB 10.11.19 rootless/no-network')
        print('PASS synthetic admongas_portal and bd_admongas_v2_preprod each have 66 required V2 tables')
        print('PASS independent write/read sentinels; clean final signatures restored')
    except Exception:
        logs = subprocess.run(['podman', 'logs', cid], capture_output=True, text=True, check=False)
        print('ISOLATED_MARIADB_CONTAINER_LOG_TAIL_BEGIN', file=sys.stderr)
        print((logs.stdout + logs.stderr)[-4000:], file=sys.stderr)
        print('ISOLATED_MARIADB_CONTAINER_LOG_TAIL_END', file=sys.stderr)
        raise
    finally:
        subprocess.run(['podman', 'rm', '-f', '-v', cid], check=False, capture_output=True, text=True)


def sql(cid, db, statement):
    command = ['podman', 'exec', '-i', cid, 'mariadb', '--no-defaults', '--protocol=socket',
               '--skip-reconnect', '--default-character-set=utf8mb4', '-uroot', '-BN']
    if db is not None:
        command.append(db)
    result = subprocess.run(command, input=statement, capture_output=True, text=True, timeout=90)
    if result.returncode:
        raise RuntimeError('synthetic SQL fixture failed: ' + result.stderr[-1000:])
    return result.stdout


def require(condition, detail):
    if not condition:
        raise RuntimeError(detail)


if __name__ == '__main__':
    main()
