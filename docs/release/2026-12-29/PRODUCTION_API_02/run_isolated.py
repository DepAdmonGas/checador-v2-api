#!/usr/bin/env python3
"""No host DB options. Only a new rootless container, socket and synthetic inputs."""
from pathlib import Path
import csv
import subprocess as sp
import time
import hashlib
import sys
sys.dont_write_bytecode = True
import install
import m06_preprod_repair as patch
import tempfile
import device_pin_checks

root = Path(__file__).resolve().parent
image = 'docker.io/library/mariadb:10.11.19'


def require(ok, detail):
    if not ok:
        raise RuntimeError(detail)


def pod(*args):
    return sp.check_output(['podman', *args], text=True).strip()


def sql(statement, error=None, db='fixture'):
    result = sp.run(['podman', 'exec', '-i', cid, 'mariadb', '--no-defaults',
                     '--protocol=socket', '--skip-reconnect', '--default-character-set=utf8mb4',
                     '-uroot', '-BN', *([db] if db else [])],
                    input=statement, capture_output=True, text=True, timeout=60)
    if error:
        require(result.returncode and error in result.stderr, (error, result.stderr[-800:]))
    else:
        require(result.returncode == 0, result.stderr[-1200:])
    return result.stdout


def read(name):
    return (root / name).read_text()


def snapshot():
    return sql(''.join(f'SHOW CREATE TABLE {t}; SELECT * FROM {t} ORDER BY id;\n' for t in erp))


def rejected(action, reason):
    try:
        action()
    except ValueError as exc:
        require(reason in str(exc), str(exc))
        return
    raise RuntimeError('Expected rejection ' + reason)


def phase(name):
    batch = install.plan(name)
    install.session(['podman', 'exec', '-i', cid, *install.OPTIONS, '-uroot', 'fixture'],
                    lambda query: install.apply(query, name, batch))


def behavior():
    prefix = 'op_rh_v2_'
    require(sql('SELECT COUNT(*) FROM op_rh_v2_permission_grants;') == '0\n', 'unsolicited grants')
    identity = "INSERT INTO op_rh_v2_portal_worker_identity(id_usuario,id_personal,valido_desde_utc) VALUES"
    authorization = """INSERT INTO op_rh_v2_portal_remote_attendance_authorizations
        (identity_id,workplace_id,estado,permission_key,valido_desde_utc) VALUES"""
    for pair in ['99,1', '1,99']:
        sql(identity + f"({pair},'2026-01-01');", 'ERROR 1452')
        sql(authorization + f"({pair},'ACTIVE','fixture','2026-01-01');", 'ERROR 1452')
    sql(read('tests/remote_rows.sql'))
    for pair in ['1,2', '2,1']:
        sql(identity + f"({pair},'2026-01-01');", 'ERROR 1062')
    sql(authorization + "(1,99,'ACTIVE','fixture','2026-01-01');", 'ERROR 1452')
    capture = """INSERT INTO op_rh_v2_portal_capture_operations
        (operation_uuid,id_usuario,id_personal,identity_id,telegram_binding_id,workplace_id,estado,
         operation_key_hash,request_fingerprint,created_at_utc,expires_at_utc)
         VALUES ('x',{},1,1,'EXPIRED','x','x','2026-01-01','{}');"""
    for ids in ['99,1,1', '1,99,1', '1,1,99']:
        sql(capture.format(ids, '2026-01-02'), 'ERROR 1452')
    sql(capture.format('1,1,1', '2025-01-01'), 'ERROR 4025')
    match = """SELECT COUNT(*) FROM op_rh_v2_portal_capture_operations o
        JOIN op_rh_v2_portal_worker_identity i ON i.id=o.identity_id
         AND i.id_usuario=o.id_usuario AND i.id_personal=o.id_personal AND i.estado='ACTIVE'
        JOIN op_rh_v2_portal_remote_attendance_authorizations a ON a.identity_id=i.id
         AND a.workplace_id=o.workplace_id AND a.estado='ACTIVE'
         AND a.permission_key='checador.asistencia.remota.administrar'
         AND a.valido_desde_utc<=o.created_at_utc
         AND (a.valido_hasta_utc IS NULL OR a.valido_hasta_utc>o.created_at_utc)"""
    require(sql(match + ';') == '1\n' and sql(match + ' WHERE i.id_usuario=2;') == '0\n', 'identity scope')
    tables = ['marcaciones_crudas','marcaciones_intentos_auditoria','pareos_jornada','calculos_jornada',
              'evaluaciones_administrativas','portal_capture_operations',
              'portal_capture_challenges','portal_capture_confirm_requests','portal_capture_audit',
              'attendance_source_policy_versions','source_completeness_evaluations']
    for suffix in tables:
        table = prefix + suffix
        before = sql(f'SELECT * FROM {table};')
        require(before, table)
        sql(f'UPDATE {table} SET id=id+10;', '1644 (45000)')
        sql(f'DELETE FROM {table};', '1644 (45000)')
        require(sql(f'SELECT * FROM {table};') == before, table)
    control = prefix + 'm06_responsibility_workplace_control'
    create = f"INSERT INTO {control}(id_localidad,ultima_version_numero,creado_at_utc,actualizado_at_utc) VALUES"
    sql(create + "(1,2,NOW(),NOW());", '1644 (45000)')
    sql(create + "(1,0,NOW(),NOW());")
    sql(f"UPDATE {control} SET ultima_version_numero=2;", '1644 (45000)')
    sql(f"DELETE FROM {control};", '1644 (45000)')
    sql(read('tests/m06_rows.sql'))
    m = prefix + 'm06_responsibility_'
    # Draft selections allow edits. Each must resolve the actual rules PK at execution.
    for table, key in [('rule_positions','id_rule'), ('rule_users','id_rule'), ('rules','id')]:
        sql(f'UPDATE {m}{table} SET {key}={key} WHERE {key}=1;')
    for suffix, row in [('rule_positions','2,1'), ('rule_users','3,1')]:
        sql(f'INSERT INTO {m}{suffix} VALUES({row});', '1644 (45000)')
    sql(f"UPDATE {m}versions SET estado='PUBLISHED',publicado_por_usuario_id=1,publicado_at_utc=NOW();",
        'M06 publication requires all five general rules')
    sql(f"""INSERT INTO {m}versions(id_localidad,version_numero,efectiva_desde_utc,
        creado_por_usuario_id,motivo,idempotency_key_hash,payload_sha256,creado_at_utc)
        VALUES(1,3,NOW(),1,'bad sequence','bad','bad',NOW());""", '1644 (45000)')
    for table, key in [('responsibility_publication_evidence','id'), ('authorization_evidence','id'),
                       ('authorization_evidence_revisions','id_evidence')]:
        sql(f'UPDATE {prefix}m06_{table} SET {key}={key};', '1644 (45000)')
        sql(f'DELETE FROM {prefix}m06_{table};', '1644 (45000)')
    # Successful draft removals and restricted parent delete are rolled back.
    sql(f"""START TRANSACTION;
        DELETE FROM {m}rule_users;
        DELETE FROM {m}rule_positions;
        DELETE FROM {m}rules;
        ROLLBACK;""")
    sql(f'DELETE FROM {m}versions;', 'ERROR 1451')
    require(sql('SELECT COUNT(*) FROM op_rh_v2_permission_grants WHERE granted OR active;') == '0\n', 'grant')

    sql(read('tests/m06_published.sql'))
    require(sql(f"SELECT estado FROM {m}versions WHERE id=2;") == 'PUBLISHED\n',
            'M06 canonical publication')
    for table in ['rule_positions', 'rule_users']:
        name = m + table
        published = sql(f"SELECT * FROM {name} WHERE id_rule=4;")
        sql(f"UPDATE {name} SET id_rule=4 WHERE id_rule=4;", '1644 (45000)')
        sql(f"UPDATE {name} SET id_rule=4 WHERE id_rule=1;", '1644 (45000)')
        sql(f"UPDATE {name} SET id_rule=1 WHERE id_rule=4;", '1644 (45000)')
        sql(f"DELETE FROM {name} WHERE id_rule=4;", '1644 (45000)')
        require(sql(f"SELECT * FROM {name} WHERE id_rule=4;") == published,
                'published selection unchanged')
    sql(f"DELETE FROM {m}versions WHERE id=2;", '1644 (45000)')
    print('Historical protections, remote keys, checks and M06 draft/published cases verified')



def repair_behavior():
    working = patch.state(sql)
    bodies = patch.expected_bodies()
    originals = {
        name: dict(entry, ACTION_STATEMENT=bodies[name])
        for name, entry in working.items()
    }
    for entry in originals.values():
        sql(patch.ddl(entry))
    positions = 'op_rh_v2_m06_responsibility_rule_positions'
    users = 'op_rh_v2_m06_responsibility_rule_users'
    probes = [
        f'UPDATE {positions} SET id_rule=1 WHERE id_rule=1;',
        f'UPDATE {users} SET id_rule=1 WHERE id_rule=1;',
        f'DELETE FROM {users} WHERE id_rule=1;',
    ]
    for probe in probes:
        sql(probe, '1054 (42S22)')
    rejected(lambda: patch.check(sql, working), 'Firma original')
    first = next(iter(originals))
    sql(patch.ddl(working[first]))
    rejected(lambda: patch.check(sql, originals), 'Firma original')
    sql(patch.ddl(originals[first]))
    with tempfile.TemporaryDirectory(prefix='m06-fixture-') as capture_dir:
        capture = Path(capture_dir) / 'm06.before.json'
        install.session(['podman', 'exec', '-i', cid, *install.OPTIONS, '-uroot', 'fixture'],
                        lambda query: patch.repair(query, originals, capture))
        import json
        recorded = json.loads(capture.read_text())
        require(all(recorded[name]['metadata'] == entry
                    and recorded[name]['sha256'] == patch.signature(entry)
                    and 'r.id_rule' in recorded[name]['show_create']
                    for name, entry in originals.items()), 'original definitions captured')
    require(patch.state(sql) == working, 'exact repaired trigger state')
    sql('START TRANSACTION;\n' + '\n'.join(probes) + '\nROLLBACK;')
    for table in [positions, users]:
        sql(f'UPDATE {table} SET id_rule=4 WHERE id_rule=1;', '1644 (45000)')
        sql(f'UPDATE {table} SET id_rule=1 WHERE id_rule=4;', '1644 (45000)')
    sql(f'DELETE FROM {users} WHERE id_rule=4;', '1644 (45000)')
    rejected(lambda: patch.check(sql, originals), 'Firma original')
    print('M06 synthetic repair, capture, postflight and second run guard verified')


def signatures(stage):
    result = sql(read('POSTFLIGHT_READ_ONLY.sql'))
    expected_path = root / (stage + '.tsv')
    require(expected_path.is_file() and result == expected_path.read_text(),
            f'Frozen structural signature mismatch: {stage}')
    from collections import Counter
    counts = Counter()
    table_names = []
    for line in result.splitlines():
        category, obj, size, digest = line.split('\t')
        counts[category] += int(size)
        if category == 'TABLES':
            table_names.append(obj)
    names = ','.join(f"'{name}'" for name in table_names)
    counts['GENERATED_COLUMNS'] = int(sql(f"""SELECT COUNT(*) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ({names})
        AND EXTRA LIKE '%GENERATED%';"""))
    required = ({'COLUMNS': 636, 'STATISTICS': 416, 'KEY_COLUMN_USAGE': 289,
                 'REFERENTIAL_CONSTRAINTS': 87, 'TABLES': 59,
                 'CHECK_CONSTRAINTS': 34, 'TRIGGERS': 31,
                 'GENERATED_COLUMNS': 6, 'ROUTINES': 1} if stage == 'BASE' else
                {'COLUMNS': 723, 'STATISTICS': 480, 'KEY_COLUMN_USAGE': 335,
                 'REFERENTIAL_CONSTRAINTS': 106, 'TABLES': 66,
                 'CHECK_CONSTRAINTS': 48, 'TRIGGERS': 43,
                 'GENERATED_COLUMNS': 8, 'ROUTINES': 1})
    require(dict(counts) == required, f'Unexpected {stage} object counts: {counts}')
    print(stage, counts, flush=True)


def run():
    global erp
    for _ in range(100):
        if 'MariaDB init process done' in sp.run(['podman','logs',cid], stdout=sp.PIPE, stderr=sp.STDOUT, text=True).stdout:
            try:
                if sql('SELECT 1;', db=None) == '1\n':
                    break
            except RuntimeError:
                pass
        time.sleep(.3)
    else:
        raise RuntimeError('MariaDB startup timeout')
    require(pod('inspect', '--format', '{{.HostConfig.NetworkMode}}', cid) == 'none', 'network')
    server = sql('SELECT VERSION(),@@skip_networking,@@port;', db=None)
    print(server)
    require(server.startswith('10.11.19-MariaDB') and server.endswith('\t1\t0\n'), server)
    sql('CREATE DATABASE fixture COLLATE utf8mb3_general_ci;', db=None)
    sql(read('tests/erp.sql'))
    erp = sql('SHOW TABLES;').splitlines()
    before = snapshot()
    pre = read('PREFLIGHT_READ_ONLY.sql')
    remote = read('REMOTE_PREFLIGHT_READ_ONLY.sql')
    require('op_rh_personal_localidad_version' in sql(pre), 'missing history')
    sql(read('tests/history.sql'))
    require(not (issues := sql(pre)), issues)
    rejected(lambda: install.guard(sql, 'REMOTE'), 'Diferencia estructural BASE')
    sql('CREATE DATABASE partial COLLATE utf8mb3_general_ci;', db=None)
    sql(read('tests/erp.sql') + read('tests/history.sql') +
        'CREATE TABLE op_rh_v2_marcaciones_crudas (id VARCHAR(10));'
        "INSERT INTO op_rh_v2_marcaciones_crudas VALUES ('sentinel');", db='partial')
    rejected(lambda: install.guard(lambda q: sql(q, db='partial'), 'BASE'), 'existing op_rh_v2_marcaciones_crudas')
    require(sql('SELECT id FROM op_rh_v2_marcaciones_crudas;', db='partial') == 'sentinel\n', 'partial')
    sql('ALTER TABLE op_rh_puestos MODIFY id INT NOT NULL;', db='partial')
    require('op_rh_puestos.id' in sql(pre, db='partial'), 'M06 ERP key requires auto increment')
    phase('BASE')
    sql(read('tests/history_rows.sql'))
    raw = sql('SELECT * FROM op_rh_v2_marcaciones_crudas;')
    signatures('BASE')
    require('op_rh_v2_portal_worker_identity' in sql(remote), 'missing Portal3')
    sql(read('tests/portal.sql'))
    require(not (issues := sql(remote)), issues)
    require('Portal3 identity triggers' in sql(read('PORTAL3_OWNER_READ_ONLY.sql')), 'owner check')
    print('Portal3 synthetic subset cannot satisfy the manual owner gate, as expected.')
    phase('REMOTE')
    require(raw == sql('SELECT * FROM op_rh_v2_marcaciones_crudas;'), 'RAW altered')
    behavior()
    repair_behavior()
    rejected(lambda: install.guard(sql, 'BASE'), 'existing op_rh_v2_marcaciones_crudas')
    rejected(lambda: install.guard(sql, 'REMOTE'), 'BASE')
    require(raw == sql('SELECT * FROM op_rh_v2_marcaciones_crudas;'), 'rerun')
    print('Out of order, partial and replay rejected. ERP and RAW preserved.')
    signatures('FINAL')
    require(before == snapshot(), 'ERP')
    sql('ALTER TABLE op_rh_v2_read_snapshots ADD COLUMN fixture_drift INT NULL;')
    rejected(lambda: install.verify(sql, 'FINAL'), 'COLUMNS')
    print('Unexpected metadata rejected. Testing diagnostics and unconfirmed DDL separately.')
    for row in rows:
        if row['stage'] == 'DIAGNOSTIC':
            sql(read(row['file']))
    sql(read('tests/diagnostic_rows.sql'))
    header = 'op_rh_v2_comparaciones_encabezado'
    old = sql(f'SELECT * FROM {header};')
    require(old, 'diagnostic header')
    sql(f'UPDATE {header} SET id=id+10;', '1644 (45000)')
    sql(f'DELETE FROM {header};', '1644 (45000)')
    require(sql(f'SELECT * FROM {header};') == old, 'diagnostic header retained')
    collations = dict(l.split('\t') for l in sql('SELECT TABLE_NAME,TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE();').splitlines())
    for line in read('tests/inventory_collations.tsv').splitlines():
        name, col = line.split('\t')
        require(collations[name] == col, (name, col, collations[name]))
    print('All six canonical tables compiled in the installer. Four diagnostics stayed separate.')
    print('Device/PIN checks on canonical Plesk DDL:', device_pin_checks.run(sql, require))


if __name__ == '__main__':
    rows = list(csv.DictReader(read('MIGRATION_MANIFEST.tsv').splitlines(), delimiter='\t'))
    for row in rows:
        require(hashlib.sha256((root / row['file']).read_bytes()).hexdigest() == row['sha256'], row)
    require(pod('info', '--format', '{{.Host.Security.Rootless}}') == 'true', 'rootless required')
    cid = pod('run', '--rm', '-d', '--pull=never', '--network=none',
              '-e', 'MARIADB_ALLOW_EMPTY_ROOT_PASSWORD=yes', image, '--skip-networking', '--port=0')
    try:
        run()
    finally:
        pod('rm', '-f', '-v', cid)
