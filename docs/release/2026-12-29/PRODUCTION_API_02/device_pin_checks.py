"""Comportamiento SQL con identificadores y valores sintéticos."""
from collections import Counter


def run(sql, require):
    checks = Counter()

    def accept(statement):
        sql(statement)
        checks['accepted'] += 1

    def reject(statement, error):
        sql(statement, error)
        checks[error] += 1

    accept("""INSERT INTO op_rh_v2_dispositivo_credenciales
        (id,id_dispositivo,credential_key,secret_hash,valido_desde,creado_at)
        VALUES(1,1,'fixture','synthetic','2026-01-01','2026-01-01');""")
    token = """INSERT INTO op_rh_v2_device_link_tokens
        (token_sha256,id_dispositivo,id_estacion,emitido_por_usuario_id,emitido_at_utc,expira_at_utc)
        VALUES(REPEAT('a',64),1,1,1,'2026-01-01','2026-01-02');"""
    accept(token)
    reject(token, '1062 (23000)')

    grant = """INSERT INTO op_rh_v2_device_biometric_grants
        (id_dispositivo,id_estacion,id_credencial,autorizado_por_usuario_id,valido_desde_utc)
        VALUES(1,1,1,1,'2026-01-01');"""
    accept(grant)
    reject(grant, '1062 (23000)')
    accept("UPDATE op_rh_v2_device_biometric_grants SET revocado_at_utc='2026-01-02';")
    accept(grant)

    def pin(n):
        return f"""INSERT INTO op_rh_v2_admin_pin
            (id,authorization_uuid,device_id,credential_id,station_id,locality_id,actor_user_id,
             pin_hash,state,issued_at_utc,expires_at_utc)
            VALUES({n},'fixture-{n}',1,1,1,1,1,'synthetic','PENDING','2026-01-01','2026-01-02');"""

    accept(pin(1))
    reject(pin(2), '1062 (23000)')
    accept("UPDATE op_rh_v2_admin_pin SET state='CONSUMED',consumed_at_utc='2026-01-01' WHERE id=1;")
    accept(pin(2))

    def session(pin_id):
        return f"""INSERT INTO op_rh_v2_admin_session
            (session_uuid,pin_id,device_id,credential_id,station_id,locality_id,actor_user_id,
             session_hash,state,created_at_utc,expires_at_utc,last_activity_at_utc)
            VALUES('fixture-{pin_id}',{pin_id},1,1,1,1,1,LPAD({pin_id},64,'0'),'ACTIVE',
                   '2026-01-01','2026-01-02','2026-01-01');"""

    accept(session(1))
    reject(session(2), '1062 (23000)')
    reject('DELETE FROM op_rh_v2_admin_pin WHERE id=1;', '1451 (23000)')
    accept("UPDATE op_rh_v2_admin_session SET state='ENDED',ended_at_utc='2026-01-01' WHERE pin_id=1;")
    reject(session(99), '1452 (23000)')
    accept(session(2))
    limit = """INSERT INTO op_rh_v2_admin_pin_limit(device_id,window_started_at_utc)
        VALUES(1,'2026-01-01 00:00:00.123456');"""
    accept(limit)
    reject(limit, '1062 (23000)')
    require(sql('SELECT failed_attempts,MICROSECOND(window_started_at_utc) FROM op_rh_v2_admin_pin_limit;')
            == '0\t123456\n', 'admin PIN rate limit default and precision')
    checks['default_precision'] += 1

    def operation(n, *, device=1, station=1, credential=1, worker=1, actor=1,
                  rev=2, payload='{}', fingerprint='a' * 64, uuid=None):
        uuid = uuid if uuid is not None else f'00000000-0000-4000-8000-{n:012d}'
        return f"""INSERT INTO op_rh_v2_device_operation_requests
           (id_dispositivo,id_estacion,id_credencial,request_id,operation_kind,fingerprint_key_id,
            request_fingerprint,id_personal,actor_user_id,biometric_revision,response_status,
            response_json,created_at_utc)
           VALUES({device},{station},{credential},'{uuid}','BIOMETRIC_REPLACE','fixture',
                  '{fingerprint}',{worker},{actor},{rev},200,'{payload}','2026-01-01');"""

    accept(operation(1, rev=1))
    reject(operation(1), '1062 (23000)')
    reject(operation(2, rev=1), '1062 (23000)')
    accept(operation(2))
    for kwargs in [{'rev': 0}, {'rev': 3, 'payload': 'invalid'},
                   {'rev': 3, 'fingerprint': 'invalid'}, {'rev': 3, 'uuid': 'invalid'}]:
        reject(operation(3, **kwargs), '4025 (23000)')
    for key in ['device', 'station', 'credential', 'worker', 'actor']:
        reject(operation(3, rev=3, **{key: 99}), '1452 (23000)')
    require(sql('SELECT biometric_revision FROM op_rh_v2_device_operation_requests ORDER BY biometric_revision;')
            == '1\n2\n', 'synthetic revisions retained')
    checks['revision_readback'] += 1
    return checks
