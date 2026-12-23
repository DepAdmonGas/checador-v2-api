#!/usr/bin/env python3
"""Preflight and individually recover the three approved M06 triggers."""
import argparse
from hashlib import sha256
import json
import os
from pathlib import Path
import re
import subprocess
import sys

ROOT = Path(__file__).resolve().parent
DATABASE = 'bd_admongas_v2_preprod'
EVIDENCE_SHA256 = 'd93684bdaaf5f6b77e314ccdba534b43c7e51a7200d5c0192f3870cc0b11c1f9'
MIGRATION37_SHA256 = '167e7efd477372bb950ddc2b15252c3fd46f3c1ffd35f27fe856f63c06237bcb'
TARGETS = {
    'trg_m06_resp_position_update_draft': ('op_rh_v2_m06_responsibility_rule_positions', 'UPDATE'),
    'trg_m06_resp_user_delete_draft': ('op_rh_v2_m06_responsibility_rule_users', 'DELETE'),
    'trg_m06_resp_user_update_draft': ('op_rh_v2_m06_responsibility_rule_users', 'UPDATE'),
}
FIELDS = ('TRIGGER_NAME', 'EVENT_OBJECT_TABLE', 'ACTION_TIMING', 'EVENT_MANIPULATION',
          'ACTION_ORDER', 'DEFINER', 'SQL_MODE', 'CHARACTER_SET_CLIENT', 'COLLATION_CONNECTION',
          'DATABASE_COLLATION', 'ACTION_STATEMENT')
BODY_SHA256 = {
    'trg_m06_resp_position_update_draft': '45ef6356fcd631f9b5ab6c35c37ace11b313c8a89299b6d096c11266adf98c1b',
    'trg_m06_resp_user_delete_draft': '0c8cd38dfb6657562d0fb0a5aac5f6e2a5e108d65ec763f122425e95b7aaebdc',
    'trg_m06_resp_user_update_draft': 'a86c99876484d7d24da57120434868b6115264198ffe62aee50475befa4a94c7',
}


def require(condition, message):
    if not condition:
        raise ValueError(message)


def composite_signature(entry):
    payload = json.dumps(entry, ensure_ascii=False, sort_keys=True).encode('utf-8')
    return sha256(payload).hexdigest()


def canonical_bodies():
    path = ROOT / 'reference' / 'M06_MIGRATION_37.sql'
    require(sha256(path.read_bytes()).hexdigest() == MIGRATION37_SHA256,
            'Hash de referencia de migración 37 divergente')
    text = path.read_text(encoding='utf-8')
    result = {}
    for name, (table, event) in TARGETS.items():
        pattern = (rf'CREATE TRIGGER {re.escape(name)}\nBEFORE {event} ON '
                   rf'{re.escape(table)}\nFOR EACH ROW\n(.*?)\$\$')
        found = re.findall(pattern, text, flags=re.S)
        require(len(found) == 1, f'Definición canónica ausente/duplicada: {name}')
        result[name] = found[0]
    return result


def original_bodies():
    result = {}
    for name, body in canonical_bodies().items():
        old, count = re.subn(r'\br\.id(?= IN|=OLD\.id_rule)', 'r.id_rule', body)
        require(count == 1, f'La migración 37 no tiene una corrección única en {name}')
        result[name] = old
    return result


def revised(entry):
    body, count = re.subn(r'\br\.id_rule\b', 'r.id', entry['ACTION_STATEMENT'])
    require(count == 1, f'Referencia incorrecta no única en {entry["TRIGGER_NAME"]}')
    result = dict(entry, ACTION_STATEMENT=body)
    require('r.id_rule' not in body, 'Quedó referencia de alias incorrecta')
    return result


def validate_document(document):
    require(type(document) is dict and set(document) == set(TARGETS),
            'Conjunto de triggers de evidencia inesperado')
    old_bodies = original_bodies()
    corrected_bodies = canonical_bodies()
    for name, record in document.items():
        require(type(record) is dict and set(record) == {'metadata', 'sha256'},
                f'Campos de evidencia inesperados en {name}')
        entry = record['metadata']
        require(type(entry) is dict and set(entry) == set(FIELDS),
                f'Campos de metadata inesperados en {name}')
        table, event = TARGETS[name]
        require(entry['TRIGGER_NAME'] == name and entry['EVENT_OBJECT_TABLE'] == table
                and entry['ACTION_TIMING'] == 'BEFORE' and entry['EVENT_MANIPULATION'] == event,
                f'Evento o tabla inesperados en {name}')
        require(entry['ACTION_ORDER'] == 1, f'ACTION_ORDER inesperado en {name}')
        definer = entry['DEFINER']
        require(isinstance(definer, str) and definer.count('@') == 1
                and all(part and not any(c.isspace() or c == '`' for c in part)
                        for part in definer.split('@')),
                f'DEFINER malformado en {name}')
        require(isinstance(entry['SQL_MODE'], str)
                and re.fullmatch(r'[A-Z0-9_,]*', entry['SQL_MODE']) is not None,
                f'SQL_MODE malformado en {name}')
        for field in ('CHARACTER_SET_CLIENT', 'COLLATION_CONNECTION', 'DATABASE_COLLATION'):
            require(isinstance(entry[field], str)
                    and re.fullmatch(r'[a-zA-Z0-9_]+', entry[field]) is not None,
                    f'{field} malformado en {name}')
        body = entry['ACTION_STATEMENT']
        require(body == old_bodies[name], f'Cuerpo original no coincide con migración 37: {name}')
        require(sha256(body.encode('utf-8')).hexdigest() == BODY_SHA256[name],
                f'SHA2(ACTION_STATEMENT,256) divergente en {name}')
        require(record['sha256'] == composite_signature(entry),
                f'Firma compuesta divergente en {name}')
        fixed = revised(entry)['ACTION_STATEMENT']
        require(fixed == corrected_bodies[name], f'La corrección no coincide con migración 37: {name}')
        require(body.count('r.id_rule') == 1, f'Número de referencias incorrectas inesperado en {name}')
        require('OLD.id_rule' in body, f'OLD.id_rule no preservado en {name}')
        if event == 'UPDATE':
            require('NEW.id_rule' in body, f'NEW.id_rule no preservado en {name}')
    return {name: record['metadata'] for name, record in document.items()}


def load_evidence(path=None):
    path = Path(path) if path else ROOT / 'M06_PREPROD_EVIDENCE.json'
    raw = path.read_bytes()
    require(sha256(raw).hexdigest() == EVIDENCE_SHA256, 'SHA-256 de M06_PREPROD_EVIDENCE.json incorrecto')
    return validate_document(json.loads(raw.decode('utf-8')))


def state(sql):
    names = ','.join("'" + name + "'" for name in TARGETS)
    result = sql(f"""SELECT HEX(JSON_ARRAY({','.join(FIELDS)}))
        FROM information_schema.TRIGGERS
        WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME IN ({names})
        ORDER BY BINARY TRIGGER_NAME;""")
    rows = [json.loads(bytes.fromhex(line).decode('utf-8')) for line in result.splitlines()]
    return {row[0]: dict(zip(FIELDS, row)) for row in rows}


def assert_destination(identity, hostname, server_id, account):
    expected = (DATABASE, hostname, str(server_id), account)
    require(tuple(identity) == expected, 'Base, hostname, server_id o cuenta efectiva incorrectos')


def assert_version(version):
    require(version.startswith('10.11.19-MariaDB'), 'Versión MariaDB distinta de 10.11.19')


def assert_schema(sql, expected):
    pk = sql("""SELECT COLUMN_NAME,COLUMN_KEY FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_v2_m06_responsibility_rules'
          AND COLUMN_NAME IN ('id','id_rule') ORDER BY COLUMN_NAME;""")
    require(pk == 'id\tPRI\n', 'PK padre de reglas M06 no es exclusivamente id')
    collation = sql('SELECT @@collation_database;').strip()
    require(collation == next(iter(expected.values()))['DATABASE_COLLATION'],
            'Collation de base divergente')
    for name, (table, event) in TARGETS.items():
        other = sql(f"""SELECT COUNT(*) FROM information_schema.TRIGGERS
            WHERE TRIGGER_SCHEMA=DATABASE() AND EVENT_OBJECT_TABLE='{table}'
              AND ACTION_TIMING='BEFORE' AND EVENT_MANIPULATION='{event}'
              AND TRIGGER_NAME<>'{name}';""")
        require(other == '0\n', f'Trigger competidor para {table} BEFORE {event}')


def classify(actual, original):
    if actual is None:
        return 'ABSENT'
    if actual == original:
        return 'ORIGINAL'
    if actual == revised(original):
        return 'CORRECTED'
    return 'DIVERGENT'


def classifications(sql, originals):
    current = state(sql)
    return {name: classify(current.get(name), entry) for name, entry in originals.items()}


def ident(value):
    return '`' + value.replace('`', '``') + '`'


def ddl(entry):
    user, host = entry['DEFINER'].rsplit('@', 1)
    charset, collation, mode = (entry['CHARACTER_SET_CLIENT'], entry['COLLATION_CONNECTION'],
                                entry['SQL_MODE'])
    require(re.fullmatch(r'[a-zA-Z0-9_]+', charset) is not None, 'Charset no admitido')
    require(re.fullmatch(r'[a-zA-Z0-9_]+', collation) is not None, 'Collation no admitida')
    require(re.fullmatch(r'[A-Z0-9_,]*', mode) is not None, 'SQL_MODE no admitido')
    require(entry['ACTION_STATEMENT'].isascii() and '$$' not in entry['ACTION_STATEMENT'],
            'Cuerpo de trigger no reproducible')
    return (
        f"SET SESSION sql_mode='{mode}';\n"
        f"SET SESSION collation_connection='{collation}';\n"
        f"SET SESSION character_set_client='{charset}';\n"
        "DELIMITER $$\n"
        f"CREATE OR REPLACE DEFINER={ident(user)}@{ident(host)} TRIGGER {ident(entry['TRIGGER_NAME'])}\n"
        f"BEFORE {entry['EVENT_MANIPULATION']} ON {ident(entry['EVENT_OBJECT_TABLE'])} FOR EACH ROW\n"
        f"{entry['ACTION_STATEMENT']}$$\nDELIMITER ;"
    )


def write_capture(sql, originals, identity, version, path):
    path = Path(path)
    require(path.is_absolute(), 'La ruta de captura debe ser absoluta')
    require(not path.exists(), 'La ruta de captura ya existe')
    require(path.parent.is_dir() and path.parent.stat().st_mode & 0o077 == 0,
            'El directorio de captura debe existir y tener permisos privados')
    payload = {
        'format': 'M06_PREPROD_CAPTURE_V1',
        'database': DATABASE,
        'identity': list(identity),
        'version': version,
        'triggers': {
            name: {'metadata': entry, 'composite_sha256': composite_signature(entry),
                   'show_create': sql(f'SHOW CREATE TRIGGER {ident(name)};')}
            for name, entry in originals.items()
        },
    }
    fd = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
    with os.fdopen(fd, 'w', encoding='utf-8') as out:
        json.dump(payload, out, ensure_ascii=False, indent=2)
        out.write('\n')
        out.flush()
        os.fsync(out.fileno())


def load_capture(path, originals, identity):
    path = Path(path)
    require(not path.is_symlink(), 'La captura no puede ser enlace simbólico')
    st = path.stat()
    require(path.is_file() and st.st_uid == os.geteuid() and st.st_mode & 0o077 == 0,
            'Captura ausente, ajena o con permisos inseguros')
    data = json.loads(path.read_text(encoding='utf-8'))
    require(data.get('format') == 'M06_PREPROD_CAPTURE_V1' and data.get('database') == DATABASE,
            'Captura de otro formato o base')
    require(tuple(data.get('identity', ())) == tuple(identity), 'La identidad del destino cambió desde la captura')
    records = data.get('triggers', {})
    require(set(records) == set(TARGETS), 'Captura incompleta')
    for name, entry in originals.items():
        record = records[name]
        require(record.get('metadata') == entry, f'Metadata original de captura divergente en {name}')
        require(record.get('composite_sha256') == composite_signature(entry),
                f'Firma de captura divergente en {name}')
        require(isinstance(record.get('show_create'), str) and record['show_create'],
                f'SHOW CREATE ausente de captura en {name}')
    return data


def acquire_lock(sql):
    require(sql("SELECT GET_LOCK('checador_m06_preprod_repair_final',0);") == '1\n',
            'Otra instancia de reparación mantiene el bloqueo asesor')


def initial_repair(sql, originals, capture_path, identity, version):
    current = classifications(sql, originals)
    require(set(current.values()) == {'ORIGINAL'},
            f'La reparación inicial requiere los tres originales intactos: {current}')
    assert_schema(sql, originals)
    acquire_lock(sql)
    write_capture(sql, originals, identity, version, capture_path)
    require(set(classifications(sql, originals).values()) == {'ORIGINAL'},
            'Cambió un trigger entre captura y DDL')
    return apply_pending(sql, originals, allow_absent=False)


def apply_pending(sql, originals, allow_absent):
    fixed = {name: revised(entry) for name, entry in originals.items()}
    current = state(sql)
    for name, entry in originals.items():
        status = classify(current.get(name), entry)
        if status == 'CORRECTED':
            continue
        require(status == 'ORIGINAL' or (allow_absent and status == 'ABSENT'),
                f'Estado divergente; no se reemplaza {name}: {status}')
        table, event = TARGETS[name]
        competitor = sql(f"""SELECT COUNT(*) FROM information_schema.TRIGGERS
            WHERE TRIGGER_SCHEMA=DATABASE() AND EVENT_OBJECT_TABLE='{table}'
              AND ACTION_TIMING='BEFORE' AND EVENT_MANIPULATION='{event}'
              AND TRIGGER_NAME<>'{name}';""")
        require(competitor == '0\n', f'Trigger competidor para {table} BEFORE {event}')
        sql(ddl(fixed[name]))
        require(state(sql).get(name) == fixed[name], f'Postflight individual divergente en {name}')
        print('CORRECTED', name, composite_signature(fixed[name]), flush=True)
        current = state(sql)
    require(all(current.get(name) == fixed[name] for name in TARGETS), 'Postflight M06 incompleto')
    return 'REPAIRED'


def recover(sql, originals, capture_path, identity, version):
    captured = load_capture(capture_path, originals, identity)
    require(captured.get('version') == version, 'La versión MariaDB cambió desde la captura')
    assert_schema(sql, originals)
    current_status = classifications(sql, originals)
    require(all(status in ('ORIGINAL', 'CORRECTED', 'ABSENT') for status in current_status.values()),
            f'Hay triggers divergentes; recuperación detenida: {current_status}')
    if all(status == 'CORRECTED' for status in current_status.values()):
        return 'ALREADY_COMPLETE'
    acquire_lock(sql)
    current_status = classifications(sql, originals)
    require(all(status in ('ORIGINAL', 'CORRECTED', 'ABSENT') for status in current_status.values()),
            f'El estado cambió durante la recuperación: {current_status}')
    return apply_pending(sql, originals, allow_absent=True)


OPTIONS = ['mariadb', '--no-defaults', '--protocol=socket', '--skip-reconnect',
           '--unbuffered', '--batch', '--skip-column-names', '--default-character-set=utf8mb4']


def session(args, action):
    command = OPTIONS + ['--socket=' + args.socket, '--user=' + args.account.split('@', 1)[0], DATABASE]
    with subprocess.Popen(command, stdin=subprocess.PIPE, stdout=subprocess.PIPE,
                          text=True, encoding='utf-8') as client:
        def sql(statement):
            client.stdin.write(statement + "\nSELECT 'END_M06';\n")
            client.stdin.flush()
            lines = []
            for line in client.stdout:
                if line == 'END_M06\n':
                    return ''.join(lines)
                lines.append(line)
            raise RuntimeError('Conexión interrumpida o error SQL; detener y revisar estado')
        try:
            action(sql)
        finally:
            client.stdin.close()
        if client.wait():
            raise RuntimeError('El cliente MariaDB terminó con error')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--hostname', required=True)
    parser.add_argument('--server-id', required=True)
    parser.add_argument('--socket', required=True)
    parser.add_argument('--account', required=True, help='Cuenta efectiva usuario@host')
    mode = parser.add_mutually_exclusive_group()
    mode.add_argument('--apply', type=Path, metavar='CAPTURE_JSON')
    mode.add_argument('--recover-from', type=Path, metavar='CAPTURE_JSON')
    args = parser.parse_args()
    if not os.path.isabs(args.socket) or 'MYSQL_PWD' in os.environ:
        parser.error('Se requiere socket absoluto y autenticación local sin MYSQL_PWD')
    if '@' not in args.account or not args.account.split('@', 1)[0]:
        parser.error('La cuenta debe ser usuario@host')
    originals = load_evidence()

    def run(sql):
        identity = tuple(sql('SELECT DATABASE(),@@hostname,@@server_id,CURRENT_USER();').rstrip('\n').split('\t'))
        assert_destination(identity, args.hostname, args.server_id, args.account)
        version = sql('SELECT VERSION();').strip()
        assert_version(version)
        assert_schema(sql, originals)
        statuses = classifications(sql, originals)
        if args.recover_from:
            captured = load_capture(args.recover_from, originals, identity)
            require(captured.get('version') == version, 'La versión MariaDB cambió desde la captura')
            if all(status == 'CORRECTED' for status in statuses.values()):
                print('M06_ALREADY_COMPLETE; no DDL issued')
                return
            require(all(status in ('ORIGINAL', 'CORRECTED', 'ABSENT') for status in statuses.values()),
                    f'Hay triggers divergentes; recuperación detenida: {statuses}')
            phrase = f'RECUPERAR M06 EN {DATABASE} {args.hostname} {args.server_id}'
            require(sys.stdin.isatty() and input(f'Escriba «{phrase}»\n') == phrase,
                    'Sin confirmación interactiva exacta')
            result = recover(sql, originals, args.recover_from, identity, version)
            print('M06_RECOVERY=' + result)
            return
        if args.apply:
            require(args.apply.is_absolute(), 'La ruta de captura debe ser absoluta')
            if all(status == 'CORRECTED' for status in statuses.values()):
                print('M06_ALREADY_COMPLETE; no DDL issued')
                return
            require(set(statuses.values()) == {'ORIGINAL'},
                    f'La aplicación inicial requiere tres triggers originales: {statuses}')
            phrase = f'REPARAR M06 EN {DATABASE} {args.hostname} {args.server_id}'
            require(sys.stdin.isatty() and input(f'Escriba «{phrase}»\n') == phrase,
                    'Sin confirmación interactiva exacta')
            result = initial_repair(sql, originals, args.apply, identity, version)
            print('M06_REPAIR=' + result)
            return
        require(all(status in ('ORIGINAL', 'CORRECTED', 'ABSENT') for status in statuses.values()),
                f'Preflight detectó una definición divergente: {statuses}')
        state_label = ('ORIGINALS_READY' if set(statuses.values()) == {'ORIGINAL'} else
                       'ALREADY_COMPLETE' if set(statuses.values()) == {'CORRECTED'} else 'PARTIAL_REQUIRES_CAPTURE')
        print('M06_PREFLIGHT=' + state_label, 'version=' + version,
              'statuses=' + json.dumps(statuses, sort_keys=True))

    session(args, run)


if __name__ == '__main__':
    main()
