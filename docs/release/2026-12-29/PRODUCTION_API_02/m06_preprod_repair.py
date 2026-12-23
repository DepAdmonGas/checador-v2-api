#!/usr/bin/env python3
"""Reparación independiente. Requiere evidencia estructural versionada."""
import argparse
from hashlib import sha256
import json
import os
from pathlib import Path
import re
import sys

import install

DATABASE = 'bd_admongas_v2_preprod'
TARGETS = {
    'trg_m06_resp_position_update_draft': ('op_rh_v2_m06_responsibility_rule_positions', 'UPDATE'),
    'trg_m06_resp_user_delete_draft': ('op_rh_v2_m06_responsibility_rule_users', 'DELETE'),
    'trg_m06_resp_user_update_draft': ('op_rh_v2_m06_responsibility_rule_users', 'UPDATE'),
}
FIELDS = ('TRIGGER_NAME', 'EVENT_OBJECT_TABLE', 'ACTION_TIMING', 'EVENT_MANIPULATION',
          'ACTION_ORDER', 'DEFINER', 'SQL_MODE', 'CHARACTER_SET_CLIENT', 'COLLATION_CONNECTION',
          'DATABASE_COLLATION', 'ACTION_STATEMENT')


def state(sql):
    names = ','.join(f"'{name}'" for name in TARGETS)
    result = sql(f"""SELECT HEX(JSON_ARRAY({','.join(FIELDS)}))
        FROM information_schema.TRIGGERS
        WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME IN ({names})
        ORDER BY BINARY TRIGGER_NAME;""")
    rows = [json.loads(bytes.fromhex(line).decode('utf-8')) for line in result.splitlines()]
    return {row[0]: dict(zip(FIELDS, row)) for row in rows}


def revised(entry):
    body, count = re.subn(r'\br\.id_rule\b', 'r.id', entry['ACTION_STATEMENT'])
    if count != 1:
        raise ValueError(f"Referencia canónica inesperada en {entry['TRIGGER_NAME']}")
    return dict(entry, ACTION_STATEMENT=body)


def signature(entry):
    return sha256(json.dumps(entry, ensure_ascii=False, sort_keys=True).encode('utf-8')).hexdigest()


def expected_bodies():
    file = next((install.ROOT / 'migrations').glob('37_*'))
    result = {}
    for name, (table, event) in TARGETS.items():
        pattern = f'CREATE TRIGGER {name}\\nBEFORE {event} ON {table}\\nFOR EACH ROW\\n(.*?)\\$\\$'
        current = re.search(pattern, file.read_text(encoding='utf-8'), re.S)[1]
        prior, count = re.subn(r'\br\.id(?= IN|=OLD\.id_rule)', 'r.id_rule', current)
        if count != 1:
            raise ValueError(name)
        result[name] = prior
    return result


def check(sql, expected):
    if set(expected) != set(TARGETS) or state(sql) != expected:
        raise ValueError('Firma original M06 divergente')
    pk = sql("""SELECT COLUMN_NAME,COLUMN_KEY FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_v2_m06_responsibility_rules'
        AND COLUMN_NAME IN ('id','id_rule') ORDER BY COLUMN_NAME;""")
    if pk != 'id\tPRI\n':
        raise ValueError('PK de reglas M06 inesperada')
    bodies = expected_bodies()
    db_collation = sql('SELECT @@collation_database;').strip()
    for name, (table, event) in TARGETS.items():
        entry = expected[name]
        if (entry['ACTION_STATEMENT'] != bodies[name] or entry['ACTION_ORDER'] != 1
                or entry['ACTION_TIMING'] != 'BEFORE' or entry['EVENT_OBJECT_TABLE'] != table
                or entry['EVENT_MANIPULATION'] != event or entry['DATABASE_COLLATION'] != db_collation):
            raise ValueError(f'Contexto o cuerpo inesperado en {name}')
        count = sql(f"""SELECT COUNT(*) FROM information_schema.TRIGGERS
            WHERE TRIGGER_SCHEMA=DATABASE() AND EVENT_OBJECT_TABLE='{table}'
            AND ACTION_TIMING='BEFORE' AND EVENT_MANIPULATION='{event}';""")
        if count != '1\n':
            raise ValueError(f'Orden ambiguo en {name}')


def ident(value):
    return '`' + value.replace('`', '``') + '`'


def ddl(entry):
    user, host = entry['DEFINER'].rsplit('@', 1)
    charset = entry['CHARACTER_SET_CLIENT']
    collation = entry['COLLATION_CONNECTION']
    mode = entry['SQL_MODE']
    if (not re.fullmatch(r'[a-zA-Z0-9_]+', charset)
            or not re.fullmatch(r'[a-zA-Z0-9_]+', collation)
            or not re.fullmatch(r'[A-Z0-9_,]*', mode)
            or not entry['ACTION_STATEMENT'].isascii()
            or '$$' in entry['ACTION_STATEMENT']):
        raise ValueError('Contexto no reproducible')
    return (
        f"SET SESSION sql_mode='{mode}';\n"
        f"SET SESSION collation_connection='{collation}';\n"
        f"SET SESSION character_set_client='{charset}';\n"
        "DELIMITER $$\n"
        f"CREATE OR REPLACE DEFINER={ident(user)}@{ident(host)} TRIGGER {ident(entry['TRIGGER_NAME'])}\n"
        f"BEFORE {entry['EVENT_MANIPULATION']} ON {ident(entry['EVENT_OBJECT_TABLE'])} FOR EACH ROW\n"
        f"{entry['ACTION_STATEMENT']}$$\nDELIMITER ;"
    )


def repair(sql, expected, capture):
    check(sql, expected)
    replacements = {name: revised(entry) for name, entry in expected.items()}
    statements = {name: ddl(entry) for name, entry in replacements.items()}
    with os.fdopen(os.open(capture, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600), 'w', encoding='utf-8') as out:
        json.dump({name: {'metadata': entry, 'sha256': signature(entry),
                          'show_create': sql(f'SHOW CREATE TRIGGER {ident(name)};')}
                   for name, entry in expected.items()}, out, indent=2)
        out.flush()
        os.fsync(out.fileno())
    check(sql, expected)
    for name, statement in statements.items():
        print('Inicio', name, flush=True)
        sql(statement)
        if state(sql).get(name) != replacements[name]:
            raise ValueError(f'Postflight divergente en {name}')
        print('Completo', name, signature(replacements[name]), flush=True)
    if state(sql) != replacements:
        raise ValueError('Postflight integral M06 divergente')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    for key in ['hostname', 'server-id', 'socket', 'account']:
        parser.add_argument('--' + key, required=True)
    parser.add_argument('--apply', type=Path, metavar='CAPTURA_JSON')
    args = parser.parse_args()
    if not os.path.isabs(args.socket) or 'MYSQL_PWD' in os.environ:
        parser.error('Usar autenticación local por socket sin MYSQL_PWD')
    expected_file = install.ROOT / 'M06_PREPROD_EVIDENCE.json'
    if not expected_file.is_file():
        parser.error('Faltan las definiciones originales de Plesk y sus firmas')
    install.plan('BASE')
    expected = json.loads(expected_file.read_text(encoding='utf-8'))
    for name, record in expected.items():
        if record['metadata']['TRIGGER_NAME'] != name or signature(record['metadata']) != record['sha256']:
            raise ValueError('Firma de evidencia incorrecta')
    metadata = {name: record['metadata'] for name, record in expected.items()}

    def run(sql):
        if sql('SELECT DATABASE(),@@hostname,@@server_id,CURRENT_USER();').strip() != '\t'.join(
                [DATABASE, args.hostname, args.server_id, args.account]):
            raise ValueError('Destino distinto de la preproducción identificada')
        if not sql('SELECT VERSION();').startswith('10.11.19-MariaDB'):
            raise ValueError('Versión MariaDB inesperada')
        check(sql, metadata)
        if not args.apply:
            print('Preflight correcto')
            return
        if sql("SELECT GET_LOCK('checador_m06_preprod_repair',0);") != '1\n':
            raise ValueError('Reparación concurrente')
        phrase = f'REPARAR M06 EN {DATABASE} {args.hostname} {args.server_id}'
        if not sys.stdin.isatty() or input(f'Escriba «{phrase}»\n') != phrase:
            raise ValueError('Sin confirmación')
        repair(sql, metadata, args.apply)

    install.session(install.OPTIONS + ['--socket=' + args.socket, '--user=' + args.account.split('@')[0],
                                        DATABASE], run)


if __name__ == '__main__':
    main()
