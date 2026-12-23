#!/usr/bin/env python3
"""Instalación manual por etapa, con una sola conexión local. Sin opción de reanudar."""
import argparse
import csv
import hashlib
import os
from pathlib import Path
import subprocess
import sys

ROOT = Path(__file__).resolve().parent
DATABASE = 'admongas_portal'


def read(name):
    return (ROOT / name).read_text(encoding='utf-8')


def plan(phase):
    subprocess.run(['sha256sum', '--strict', '--quiet', '--check', 'SHA256SUMS'],
                   cwd=ROOT, check=True)
    rows = list(csv.DictReader(read('MIGRATION_MANIFEST.tsv').splitlines(), delimiter='\t'))
    files = [r for r in rows if r['stage'] == phase]
    expected = list(range(1, 14)) + list(range(15, 42)) if phase == 'BASE' else [42, 43]
    if phase not in ('BASE', 'REMOTE') or len(files) != len(expected):
        raise ValueError('Fase o longitud incorrecta')
    batch = []
    for i, row in zip(expected, files):
        path = row['file']
        data = read(path)
        if not path.startswith(f'migrations/{i:02}_') or hashlib.sha256(data.encode()).hexdigest() != row['sha256']:
            raise ValueError(path)
        batch.append((path, data))
    return batch


def verify(sql, stage):
    result = sql(read('POSTFLIGHT_READ_ONLY.sql'))
    expected_path = ROOT / (stage + '.tsv')
    if result != expected_path.read_text(encoding='utf-8'):
        delta = set(result.splitlines()) ^ set(expected_path.read_text(encoding='utf-8').splitlines())
        raise ValueError('Diferencia estructural ' + stage + '\n' + '\n'.join(sorted(delta)[:15]))


def guard(sql, phase):
    if phase == 'REMOTE':
        verify(sql, 'BASE')
    problems = sql(read(('REMOTE_' if phase == 'REMOTE' else '') + 'PREFLIGHT_READ_ONLY.sql'))
    if problems:
        raise ValueError('Preflight bloqueado\n' + problems)


def apply(sql, phase, batch):
    guard(sql, phase)
    for name, body in batch:
        print('Inicio', name, flush=True)
        if sql(body):
            raise ValueError('Salida SQL inesperada')
        print('Completa', name, flush=True)
    verify(sql, 'BASE' if phase == 'BASE' else 'FINAL')
    if sql('SELECT m06_required_trigger_count();') != '21\n':
        raise ValueError('Sonda M06')


def session(command, action):
    # El marcador debe llegar por la misma conexión. En error el cliente batch termina.
    with subprocess.Popen(command, stdin=subprocess.PIPE, stdout=subprocess.PIPE,
                          text=True, encoding='utf-8') as client:
        def sql(body):
            client.stdin.write(body + "\nSELECT 'END_API_02';\n")
            client.stdin.flush()
            lines = []
            for line in client.stdout:
                if line == 'END_API_02\n':
                    return ''.join(lines)
                lines.append(line)
            raise RuntimeError('Conexión interrumpida o error SQL')
        try:
            action(sql)
        finally:
            client.stdin.close()
        if client.wait():
            raise RuntimeError('Error del cliente')


OPTIONS = ['mariadb', '--no-defaults', '--protocol=socket', '--skip-reconnect',
           '--unbuffered', '--batch', '--skip-column-names', '--default-character-set=utf8mb4']


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('phase', choices=['BASE', 'REMOTE'])
    for key in ['hostname', 'server-id', 'socket', 'account']:
        parser.add_argument('--' + key, required=True)
    parser.add_argument('--apply', action='store_true', help='Requiere autorización y confirmación interactiva')
    args = parser.parse_args()
    if not os.path.isabs(args.socket) or 'MYSQL_PWD' in os.environ:
        parser.error('Usar socket absoluto y autenticación local sin MYSQL_PWD')
    batch = plan(args.phase)

    def execute(sql):
        identity = sql('SELECT DATABASE(),@@hostname,@@server_id,CURRENT_USER();').rstrip('\n')
        if identity != '\t'.join([DATABASE, args.hostname, args.server_id, args.account]):
            raise ValueError('Identidad de destino o cuenta incorrecta')
        if args.apply and sql("SELECT GET_LOCK('checador_prod_api_01',0);") != '1\n':
            raise ValueError('Instalación concurrente')
        guard(sql, args.phase)
        if args.phase == 'REMOTE':
            owner = sql(read('PORTAL3_OWNER_READ_ONLY.sql'))
            if owner:
                raise ValueError(owner)
        if not args.apply:
            print('Preflight estructural completo. Sin DDL.')
            return
        phrase = f'INSTALAR SOLO {args.phase} EN {DATABASE} {args.hostname} {args.server_id}'
        print('Requiere aprobación externa, escritores detenidos y validación de Portal3.')
        print('Las seis tablas canónicas están incluidas. Los gates deben permanecer cerrados.')
        if not sys.stdin.isatty() or input(f'Escriba «{phrase}»\n') != phrase:
            raise ValueError('Sin confirmación')
        apply(sql, args.phase, batch)
        print('Estructura validada. Mantener gates cerrados.')

    session(OPTIONS + ['--socket=' + args.socket, '--user=' + args.account.split('@')[0], DATABASE], execute)


if __name__ == '__main__':
    main()
