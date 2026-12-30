<?php

declare(strict_types=1);

require_once __DIR__ . '/WorkplacePhysicalStationResolver.php';

final class EsmegasDeviceBootstrap
{
    private const STATION = 6;

    public function __construct(private mysqli $db) {}

    public function run(array $request, bool $apply): array
    {
        if (PHP_SAPI !== 'cli') throw new LogicException('CLI_REQUIRED');
        $identity = $this->db->query('SELECT @@hostname AS host, @@server_id AS server_id, DATABASE() AS db, CURRENT_USER() AS principal')->fetch_assoc();
        if (!$identity || !$identity['db'] || implode('/', $identity) !== $request['target']) {
            throw new DomainException('DATABASE_IDENTITY_MISMATCH');
        }

        // Serialize this CLI across simultaneous requests, including different UUIDs.
        $lock = 'esmegas-bootstrap:' . substr(hash('sha256', $identity['db']), 0, 40);
        if ($apply && (int) $this->one('SELECT GET_LOCK(?, 5) AS ok', 's', $lock)['ok'] !== 1) {
            throw new DomainException('BOOTSTRAP_BUSY');
        }

        try {
            $this->db->query($apply ? 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED' : 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $this->db->begin_transaction($apply ? 0 : MYSQLI_TRANS_START_READ_ONLY);
            try {
                $result = $this->provision($request, (string) $identity['principal'], $apply);
                if ($apply) $this->db->commit(); else $this->db->rollback();
                return $result;
            } catch (Throwable $e) {
                $this->db->rollback();
                throw $e;
            }
        } finally {
            if ($apply) $this->one('SELECT RELEASE_LOCK(?) AS released', 's', $lock);
        }
    }

    private function provision(array $r, string $principal, bool $apply): array
    {
        $this->requireTransactionalSchema();
        $lock = $apply ? ' FOR UPDATE' : '';
        $stationId = self::STATION;
        $uuid = $r['uuid'];
        // Follow the link service's device -> station order when the device exists.
        $device = $this->one('SELECT id, uuid_dispositivo, id_estacion, nombre, timezone, estado, creado_at
            FROM op_rh_v2_dispositivos WHERE uuid_dispositivo=?' . $lock, 's', $uuid);
        if ($device && (int) $device['id_estacion'] !== $stationId) {
            throw new DomainException('UUID_ASSIGNED_TO_OTHER_STATION');
        }
        if ($device && $device['uuid_dispositivo'] !== $uuid) {
            throw new DomainException('UUID_COLLISION');
        }
        $station = $this->one('SELECT nombre, estatus FROM tb_estaciones WHERE id=?' . $lock, 'i', $stationId);
        $workplace = WorkplacePhysicalStationResolver::resolveCanonicalLocality($this->db, $stationId);
        if (!$station || strcasecmp(trim($station['nombre']), 'Esmegas') !== 0
            || (int) $station['estatus'] !== 0 || $workplace !== $r['workplace']) {
            throw new DomainException('ESMEGAS_STATION_MAPPING_MISMATCH');
        }
        if (!$this->one('SELECT id FROM tb_usuarios WHERE id=? AND estatus=0' . $lock, 'i', $r['actor'])) {
            throw new DomainException('ACTIVE_ACTOR_REQUIRED');
        }
        $inventory = $this->query('SELECT id FROM op_rh_v2_dispositivos WHERE id_estacion=? LIMIT 2', 'i', $stationId);
        $audit = $this->one('SELECT * FROM op_rh_v2_device_bootstrap_audit WHERE change_ref=?' . $lock, 's', $r['change']);
        if ($device) {
            if (count($inventory) !== 1 || (int) $inventory[0]['id'] !== (int) $device['id']) {
                throw new DomainException('STATION_INVENTORY_CONFLICT');
            }
            return $this->verify($device, $audit, $r, $workplace, 'ALREADY_PROVISIONED', $lock);
        }
        if ($inventory) throw new DomainException('STATION_INVENTORY_CONFLICT');
        if ($audit) throw new DomainException('CHANGE_ALREADY_USED');
        if (!$apply) {
            return ['status'=>'WOULD_CREATE','device_uuid'=>$uuid,'station_id'=>$stationId,'workplace_id'=>$workplace];
        }

        $now = $this->db->query('SELECT UTC_TIMESTAMP() AS utc')->fetch_assoc()['utc'];
        $this->query('INSERT INTO op_rh_v2_dispositivos (uuid_dispositivo,id_estacion,nombre,timezone,estado,creado_at)
            VALUES (?,?,?,?,1,?)', 'sisss', $uuid, $stationId, $r['name'], $r['timezone'], $now);
        $id = $this->lastInsertId;
        // Initial interval only. The general assignment helper closes existing intervals.
        $this->query('INSERT INTO op_rh_v2_dispositivo_estacion_historial
            (id_dispositivo,id_estacion,valido_desde_utc,valido_hasta_utc,creado_at_utc) VALUES (?,?,?,NULL,?)',
            'iiss', $id, $stationId, $now, $now);
        $this->query('INSERT INTO op_rh_v2_device_bootstrap_audit
            (id_dispositivo,device_uuid,station_id,workplace_id,actor_user_id,sql_principal,change_ref,reason,created_at_utc)
            VALUES (?,?,?,?,?,?,?,?,?)', 'isiiissss', $id, $uuid, $stationId, $workplace, $r['actor'],
            $principal, $r['change'], $r['reason'], $now);

        $device = $this->one('SELECT id, uuid_dispositivo, id_estacion, nombre, timezone, estado, creado_at
            FROM op_rh_v2_dispositivos WHERE id=?', 'i', $id);
        $audit = $this->one('SELECT * FROM op_rh_v2_device_bootstrap_audit WHERE id_dispositivo=?', 'i', $id);
        if (!$device || ($audit['created_at_utc'] ?? null) !== $now || ($audit['sql_principal'] ?? null) !== $principal) {
            throw new DomainException('BOOTSTRAP_READBACK_FAILED');
        }
        return $this->verify($device, $audit, $r, $workplace, 'CREATED', $lock);
    }

    private function verify(array $device, ?array $audit, array $r, int $workplace, string $status, string $lock): array
    {
        $id = (int) $device['id'];
        $history = $this->query('SELECT id_estacion,valido_desde_utc,valido_hasta_utc,creado_at_utc
            FROM op_rh_v2_dispositivo_estacion_historial WHERE id_dispositivo=? LIMIT 2' . $lock, 'i', $id);
        $utc = $audit['created_at_utc'] ?? null;
        if (!$audit || (int) $audit['id_dispositivo'] !== $id || $audit['device_uuid'] !== $r['uuid']
            || (int) $audit['station_id'] !== self::STATION || (int) $audit['workplace_id'] !== $workplace
            || (int) $audit['actor_user_id'] !== $r['actor'] || $audit['change_ref'] !== $r['change']
            || $audit['reason'] !== $r['reason'] || !$utc || $device['creado_at'] !== $utc
            || $device['uuid_dispositivo'] !== $r['uuid'] || (int) $device['id_estacion'] !== self::STATION
            || $device['nombre'] !== $r['name'] || $device['timezone'] !== $r['timezone'] || (int) $device['estado'] !== 1
            || count($history) !== 1 || (int) $history[0]['id_estacion'] !== self::STATION
            || $history[0]['valido_desde_utc'] !== $utc || $history[0]['creado_at_utc'] !== $utc
            || $history[0]['valido_hasta_utc'] !== null) {
            throw new DomainException('BOOTSTRAP_STATE_CONFLICT');
        }
        return ['status'=>$status,'device_id'=>$id,'device_uuid'=>$r['uuid'],
            'station_id'=>self::STATION,'workplace_id'=>$workplace,'created_at_utc'=>$utc,'change_ref'=>$r['change']];
    }

    private function requireTransactionalSchema(): void
    {
        $tables = $this->db->query("SELECT COUNT(*) AS n FROM information_schema.tables
            WHERE table_schema=DATABASE() AND engine='InnoDB' AND table_name IN
            ('tb_estaciones','op_rh_localidades','tb_usuarios','op_rh_v2_dispositivos',
             'op_rh_v2_dispositivo_estacion_historial','op_rh_v2_device_bootstrap_audit')")->fetch_assoc();
        $uuidIndex = $this->db->query("SELECT index_name FROM information_schema.statistics
            WHERE table_schema=DATABASE() AND table_name='op_rh_v2_dispositivos' AND non_unique=0
            GROUP BY index_name HAVING COUNT(*)=1 AND MAX(column_name)='uuid_dispositivo'
            AND COUNT(sub_part)=0 LIMIT 1")->fetch_assoc();
        if ((int) $tables['n'] !== 6 || !$uuidIndex) throw new DomainException('BOOTSTRAP_SCHEMA_INCOMPATIBLE');
    }

    private function one(string $sql, string $types, mixed ...$params): ?array
    {
        return $this->query($sql, $types, ...$params)[0] ?? null;
    }

    private function query(string $sql, string $types, mixed ...$params): array
    {
        $stmt = $this->db->prepare($sql);
        try {
            $stmt->bind_param($types, ...$params);
            $stmt->execute();
            $result = $stmt->get_result();
            if (!$result) {
                $this->lastInsertId = (int) $stmt->insert_id;
                return [];
            }
            return $result->fetch_all(MYSQLI_ASSOC);
        } finally {
            $stmt->close();
        }
    }

    private int $lastInsertId = 0;
}
