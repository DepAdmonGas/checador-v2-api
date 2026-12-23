#!/usr/bin/env python3
"""Rootless, network-isolated MariaDB tests for the independent M06 repair."""
from collections import Counter
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import time

sys.dont_write_bytecode = True
import repair_m06 as repair

IMAGE = 'docker.io/library/mariadb:10.11.19'
DB = repair.DATABASE
cid = None


def require(condition, message):
    if not condition:
        raise RuntimeError(message)


def pod(*args):
    return subprocess.check_output(['podman', *args], text=True).strip()


def client_command(database=None):
    command = ['podman', 'exec', '-i', cid, 'mariadb', '--no-defaults', '--protocol=socket',
               '--skip-reconnect', '--unbuffered', '--default-character-set=utf8mb4', '-uroot', '-BN']
    if database:
        command.append(database)
    return command


def one_shot(statement, expected_error=None, database=DB):
    result = subprocess.run(client_command(database), input=statement, capture_output=True,
                            text=True, timeout=30)
    output = result.stdout + result.stderr
    if expected_error:
        require(result.returncode != 0 and expected_error in output,
                f'Expected {expected_error}; got {output[-800:]}')
        return output
    require(result.returncode == 0, output[-1000:])
    return result.stdout


def sql_session(action):
    with subprocess.Popen(client_command(DB), stdin=subprocess.PIPE, stdout=subprocess.PIPE,
                          stderr=subprocess.PIPE, text=True, encoding='utf-8') as client:
        def sql(statement):
            client.stdin.write(statement + "\nSELECT 'END_M06_TEST';\n")
            client.stdin.flush()
            lines = []
            for line in client.stdout:
                if line == 'END_M06_TEST\n':
                    return ''.join(lines)
                lines.append(line)
            raise RuntimeError('MariaDB fixture session ended unexpectedly')
        try:
            action(sql)
        finally:
            client.stdin.close()
        code = client.wait(timeout=10)
        stderr = client.stderr.read()
        require(code == 0, stderr[-1200:])


def snapshot_rows(sql):
    return ''.join(sql(f'SELECT * FROM `{table}` ORDER BY 1;') for table in (
        'op_rh_v2_m06_responsibility_versions',
        'op_rh_v2_m06_responsibility_rules',
        'op_rh_v2_m06_responsibility_rule_positions',
        'op_rh_v2_m06_responsibility_rule_users',
        'op_rh_v2_m06_responsibility_publication_evidence'))


def expect_reject(action, phrase, checks):
    try:
        action()
    except (ValueError, OSError) as exc:
        require(phrase in str(exc), str(exc))
        checks['negative_pass'] += 1
        return
    raise RuntimeError('Expected rejection: ' + phrase)


def isolated_cases(sql, version):
    checks = Counter()
    evidence = repair.load_evidence()
    print('EVIDENCE_SHA256=PASS', repair.EVIDENCE_SHA256)
    for name, entry in evidence.items():
        print('ORIGINAL_BODY_HASH', name, repair.BODY_SHA256[name])
        print('COMPOSITE_SIGNATURE', name, repair.composite_signature(entry))
        fixed = repair.revised(entry)
        require(all(fixed[key] == entry[key] for key in repair.FIELDS if key != 'ACTION_STATEMENT'),
                'Trigger context changed in correction')
    checks['evidence'] += 1

    document = json.loads((repair.ROOT / 'M06_PREPROD_EVIDENCE.json').read_text(encoding='utf-8'))
    tampered = json.loads(json.dumps(document))
    tampered['trg_m06_resp_position_update_draft']['sha256'] = '0' * 64
    expect_reject(lambda: repair.validate_document(tampered), 'Firma compuesta divergente', checks)
    tampered = json.loads(json.dumps(document))
    tampered['trg_m06_resp_user_update_draft']['metadata']['ACTION_STATEMENT'] += '\n-- drift'
    expect_reject(lambda: repair.validate_document(tampered), 'Cuerpo original no coincide', checks)
    expect_reject(lambda: repair.assert_destination((
        'admongas_portal', 'fixture', '1', 'root@localhost'), 'fixture', '1', 'root@localhost'),
        'Base, hostname', checks)
    expect_reject(lambda: repair.assert_version('10.11.18-MariaDB-fixture'), 'Versión MariaDB', checks)

    originals = {name: dict(entry, DEFINER='root@localhost') for name, entry in evidence.items()}
    for entry in originals.values():
        sql(repair.ddl(entry))
    live = repair.state(sql)
    require(live == originals, 'Synthetic original trigger definitions differ')
    checks['original_definitions'] += 1

    failed = 0
    for statement in (
        'UPDATE op_rh_v2_m06_responsibility_rule_positions SET id_rule=id_rule WHERE id=1;',
        'UPDATE op_rh_v2_m06_responsibility_rule_users SET id_rule=id_rule WHERE id=1;',
        'DELETE FROM op_rh_v2_m06_responsibility_rule_users WHERE id=1;',
    ):
        one_shot(statement, '1054 (42S22)')
        failed += 1
    checks['original_1054'] += failed

    identity = (DB, 'mariadb-fixture', '1', 'root@localhost')
    capture_dir = Path(tempfile.mkdtemp(prefix='m06-capture-'))
    capture = capture_dir / 'originals.json'
    rows_before = snapshot_rows(sql)
    other_before = sql('SHOW CREATE TRIGGER trg_m06_fixture_other_protection;')
    tampered_evidence = capture_dir / 'tampered-evidence.json'
    tampered_evidence.write_bytes((repair.ROOT / 'M06_PREPROD_EVIDENCE.json').read_bytes() + b'\n')
    expect_reject(lambda: repair.load_evidence(tampered_evidence),
                  'SHA-256 de M06_PREPROD_EVIDENCE.json incorrecto', checks)
    repair.write_capture(sql, originals, identity, version, capture)
    require(capture.stat().st_mode & 0o777 == 0o600, 'Capture mode is not 0600')
    capture_doc = json.loads(capture.read_text(encoding='utf-8'))
    require(all(capture_doc['triggers'][name]['show_create'] for name in repair.TARGETS),
            'Capture omitted SHOW CREATE')
    checks['secure_capture'] += 1

    bad_capture = capture_dir / 'tampered.json'
    bad_data = json.loads(json.dumps(capture_doc))
    bad_data['triggers']['trg_m06_resp_position_update_draft']['composite_sha256'] = '0' * 64
    bad_capture.write_text(json.dumps(bad_data), encoding='utf-8')
    os.chmod(bad_capture, 0o600)
    expect_reject(lambda: repair.load_capture(bad_capture, originals, identity),
                  'Firma de captura divergente', checks)

    first = 'trg_m06_resp_position_update_draft'
    missing = 'trg_m06_resp_user_delete_draft'
    sql(repair.ddl(repair.revised(originals[first])))
    sql(f'DROP TRIGGER `{missing}`;')
    statuses = repair.classifications(sql, originals)
    require(statuses == {first: 'CORRECTED', missing: 'ABSENT',
                         'trg_m06_resp_user_update_draft': 'ORIGINAL'}, statuses)
    checks['partial_state_classified'] += 1
    require(repair.recover(sql, originals, capture, identity, version) == 'REPAIRED',
            'Partial recovery did not complete')
    require(set(repair.classifications(sql, originals).values()) == {'CORRECTED'},
            'Partial recovery left an uncorrected trigger')
    require(snapshot_rows(sql) == rows_before, 'M06 DDL changed synthetic table rows')
    require(sql('SHOW CREATE TRIGGER trg_m06_fixture_other_protection;') == other_before,
            'An unrelated trigger changed')
    checks['partial_recovery'] += 1
    require(repair.recover(sql, originals, capture, identity, version) == 'ALREADY_COMPLETE',
            'Complete reexecution was not idempotently recognized')
    checks['controlled_reexecution'] += 1

    sql("CREATE TRIGGER trg_m06_test_competitor BEFORE UPDATE ON "
        "op_rh_v2_m06_responsibility_rule_positions FOR EACH ROW SET @m06_competitor=1;")
    expect_reject(lambda: repair.assert_schema(sql, originals), 'Trigger competidor', checks)
    sql('DROP TRIGGER trg_m06_test_competitor;')

    sql('UPDATE op_rh_v2_m06_responsibility_rule_positions SET id_rule=id_rule WHERE id=1;')
    sql('UPDATE op_rh_v2_m06_responsibility_rule_users SET id_rule=id_rule WHERE id=1;')
    sql('DELETE FROM op_rh_v2_m06_responsibility_rule_users WHERE id=1;')
    checks['draft_operations'] += 3
    for statement in (
        'UPDATE op_rh_v2_m06_responsibility_rule_positions SET id_rule=2 WHERE id=1;',
        'UPDATE op_rh_v2_m06_responsibility_rule_positions SET id_rule=1 WHERE id=2;',
        'UPDATE op_rh_v2_m06_responsibility_rule_positions SET id_rule=2 WHERE id=2;',
        'UPDATE op_rh_v2_m06_responsibility_rule_users SET id_rule=1 WHERE id=2;',
        'DELETE FROM op_rh_v2_m06_responsibility_rule_users WHERE id=2;',
    ):
        one_shot(statement, '1644 (45000)')
        checks['published_denials'] += 1
    one_shot('UPDATE op_rh_v2_m06_responsibility_publication_evidence '
             'SET note=note WHERE id=1;', '1644 (45000)')
    checks['other_protection'] += 1

    corrected = repair.revised(originals[first])
    parts = corrected['ACTION_STATEMENT'].rsplit('\nEND', 1)
    require(len(parts) == 2, 'Could not prepare synthetic divergent trigger')
    divergent = dict(corrected, ACTION_STATEMENT=parts[0] + '\n  SET @m06_divergent=1;\nEND' + parts[1])
    sql(repair.ddl(divergent))
    require(repair.classifications(sql, originals)[first] == 'DIVERGENT',
            'Divergent trigger was not distinguished')
    before_reject = repair.state(sql)
    expect_reject(lambda: repair.recover(sql, originals, capture, identity, version),
                  'Hay triggers divergentes', checks)
    require(repair.state(sql) == before_reject, 'Divergence rejection changed trigger state')
    checks['divergence_untouched'] += 1
    return checks


def run():
    global cid
    rootless = pod('info', '--format', '{{.Host.Security.Rootless}}')
    require(rootless == 'true', 'Podman rootless is required')
    cid = pod('run', '--rm', '-d', '--pull=never', '--network=none',
              '-e', 'MARIADB_ALLOW_EMPTY_ROOT_PASSWORD=yes', IMAGE,
              '--skip-networking', '--port=0')
    try:
        for _ in range(120):
            logs = subprocess.run(['podman', 'logs', cid], stdout=subprocess.PIPE,
                                  stderr=subprocess.STDOUT, text=True).stdout
            if 'MariaDB init process done' in logs:
                break
            time.sleep(0.25)
        else:
            raise RuntimeError('MariaDB fixture startup timed out')
        version = one_shot('SELECT VERSION(),@@skip_networking,@@port;', database=None).strip()
        require(version.startswith('10.11.19-MariaDB') and version.endswith('\t1\t0'), version)
        one_shot('CREATE DATABASE bd_admongas_v2_preprod COLLATE utf8mb3_general_ci;', database=None)
        one_shot("""CREATE TABLE op_rh_v2_m06_responsibility_versions(
            id BIGINT UNSIGNED NOT NULL PRIMARY KEY, estado VARCHAR(16) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;
        CREATE TABLE op_rh_v2_m06_responsibility_rules(
            id BIGINT UNSIGNED NOT NULL PRIMARY KEY, id_version BIGINT UNSIGNED NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;
        CREATE TABLE op_rh_v2_m06_responsibility_rule_positions(
            id BIGINT UNSIGNED NOT NULL PRIMARY KEY, id_rule BIGINT UNSIGNED NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;
        CREATE TABLE op_rh_v2_m06_responsibility_rule_users(
            id BIGINT UNSIGNED NOT NULL PRIMARY KEY, id_rule BIGINT UNSIGNED NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;
        CREATE TABLE op_rh_v2_m06_responsibility_publication_evidence(
            id BIGINT UNSIGNED NOT NULL PRIMARY KEY, note VARCHAR(50) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;
        INSERT INTO op_rh_v2_m06_responsibility_versions VALUES(1,'DRAFT'),(2,'PUBLISHED');
        INSERT INTO op_rh_v2_m06_responsibility_rules VALUES(1,1),(2,2);
        INSERT INTO op_rh_v2_m06_responsibility_rule_positions VALUES(1,1),(2,2);
        INSERT INTO op_rh_v2_m06_responsibility_rule_users VALUES(1,1),(2,2);
        INSERT INTO op_rh_v2_m06_responsibility_publication_evidence VALUES(1,'synthetic');
        CREATE TRIGGER trg_m06_fixture_other_protection BEFORE UPDATE
        ON op_rh_v2_m06_responsibility_publication_evidence FOR EACH ROW
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture immutable';""")
        checks = Counter()
        def action(sql):
            checks.update(isolated_cases(sql, version.split('\t', 1)[0]))
        sql_session(action)
        print('ISOLATED_MARIADB=10.11.19 PASS network=none skip_networking=1')
        print('ORIGINAL_1054_REPRODUCED=3/3 PASS')
        print('DRAFT_ACCEPTED=3/3 PUBLISHED_DENIED=5/5')
        print('NEGATIVE_TESTS=', checks['negative_pass'] + checks['divergence_untouched'], 'PASS')
        print('PARTIAL_RECOVERY=PASS controlled_reexecution=PASS other_trigger=PASS')
        print('TOTAL_ASSERTIONS=', sum(checks.values()), 'PASS')
    finally:
        pod('rm', '-f', '-v', cid)


if __name__ == '__main__':
    run()
