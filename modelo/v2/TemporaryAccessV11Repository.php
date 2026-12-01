<?php
declare(strict_types=1);

/** Caller owns the mysqli connection, transaction, device lock and authorization checks. */
final class TemporaryAccessV11Repository
{
    private mysqli $db;
    public function __construct(mysqli $db) { $this->db = $db; }

    private function requireTransaction(): void
    {
        $result = $this->db->query('SELECT @@in_transaction AS active');
        if (!$result || (int)($result->fetch_assoc()['active'] ?? 0) !== 1) throw new RuntimeException('TEMPORARY_V11_TRANSACTION_REQUIRED');
    }

    public function lockDevice(int $deviceId): ?array
    {
        $this->requireTransaction();
        $stmt = $this->db->prepare('SELECT id, id_estacion, estado FROM op_rh_v2_dispositivos WHERE id = ? FOR UPDATE');
        $stmt->bind_param('i', $deviceId); $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc(); $stmt->close();
        return $row ?: null;
    }

    public function lockAlert(int $deviceId, string $alertUuid): ?array
    {
        $this->requireTransaction();
        $stmt = $this->db->prepare('SELECT * FROM op_rh_v2_temporary_access_biometric_alerts WHERE id_dispositivo = ? AND alert_uuid = ? FOR UPDATE');
        $stmt->bind_param('is', $deviceId, $alertUuid); $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc(); $stmt->close();
        return $row ?: null;
    }

    /** Expire only an OPEN alert whose server-side deadline has passed. */
    public function expireAlertIfDue(int $deviceId, string $alertUuid): void
    {
        $this->requireTransaction();
        $stmt=$this->db->prepare("UPDATE op_rh_v2_temporary_access_biometric_alerts SET status='EXPIRED' WHERE id_dispositivo=? AND alert_uuid=? AND status='OPEN' AND expires_at_utc<=UTC_TIMESTAMP(6)");
        $stmt->bind_param('is',$deviceId,$alertUuid); $stmt->execute(); $stmt->close();
    }

    /** The caller holds the device lock and owns the transaction. */
    public function insertAlert(int $deviceId, int $stationId, int $credentialId, string $uuid, string $group, int $elapsed, string $mac, string $keyId, int $maximum): ?array
    {
        $this->requireTransaction();
        $stmt = $this->db->prepare("SELECT COUNT(*) AS n FROM op_rh_v2_temporary_access_device_rate_events WHERE id_dispositivo=? AND kind='ALERT' AND recorded_at_utc > UTC_TIMESTAMP(6) - INTERVAL 60 SECOND");
        $stmt->bind_param('i', $deviceId); $stmt->execute(); $count=(int)$stmt->get_result()->fetch_assoc()['n']; $stmt->close();
        if ($count >= $maximum) return null;
        $stmt=$this->db->prepare("INSERT INTO op_rh_v2_temporary_access_biometric_alerts (alert_uuid,attempt_group_uuid,id_dispositivo,id_estacion,id_credencial,failed_capture_count,elapsed_monotonic_ms,payload_hmac,payload_hmac_key_id,status,received_at_utc,expires_at_utc) VALUES (?,?,?,?,?,3,?,?,?,'OPEN',UTC_TIMESTAMP(6),DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 30 MINUTE))");
        $stmt->bind_param('ssiiiiss',$uuid,$group,$deviceId,$stationId,$credentialId,$elapsed,$mac,$keyId); $stmt->execute(); $stmt->close();
        $stmt=$this->db->prepare("INSERT INTO op_rh_v2_temporary_access_device_rate_events(id_dispositivo,operation_uuid,kind,recorded_at_utc) VALUES (?,?,'ALERT',UTC_TIMESTAMP(6))");
        $stmt->bind_param('is',$deviceId,$uuid); $stmt->execute(); $stmt->close();
        return $this->lockAlert($deviceId,$uuid);
    }

    /** Caller must lock the authenticated device first and keep the transaction open. */
    public function reserveChallenge(int $deviceId, string $operationUuid, int $maximum): ?int
    {
        $this->requireTransaction();
        if ($deviceId < 1 || $maximum < 1 || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/D', $operationUuid) !== 1) {
            throw new InvalidArgumentException('TEMPORARY_V11_INVALID_CHALLENGE');
        }
        $stmt = $this->db->prepare("SELECT TIMESTAMPDIFF(SECOND, recorded_at_utc, UTC_TIMESTAMP(6)) AS age, TIMESTAMPDIFF(SECOND, '1970-01-01 00:00:00', recorded_at_utc) AS issued FROM op_rh_v2_temporary_access_device_rate_events WHERE id_dispositivo=? AND operation_uuid=? AND kind='CHALLENGE' LIMIT 1");
        $stmt->bind_param('is', $deviceId, $operationUuid); $stmt->execute(); $prior = $stmt->get_result()->fetch_assoc(); $stmt->close();
        if ($prior) {
            $age = (int)$prior['age'];
            if ($age < 0 || $age >= 30) throw new RuntimeException('TEMPORARY_CHALLENGE_EXPIRED');
            return (int)$prior['issued'];
        }
        $stmt = $this->db->prepare("SELECT COUNT(*) AS total FROM op_rh_v2_temporary_access_device_rate_events WHERE id_dispositivo=? AND kind='CHALLENGE' AND recorded_at_utc > UTC_TIMESTAMP(6) - INTERVAL 60 SECOND");
        $stmt->bind_param('i', $deviceId); $stmt->execute();
        $count = (int)$stmt->get_result()->fetch_assoc()['total']; $stmt->close();
        if ($count >= $maximum) return null;
        $stmt = $this->db->prepare("INSERT INTO op_rh_v2_temporary_access_device_rate_events (id_dispositivo, operation_uuid, kind, recorded_at_utc) VALUES (?,?,'CHALLENGE',UTC_TIMESTAMP(6))");
        $stmt->bind_param('is', $deviceId, $operationUuid); $stmt->execute(); $stmt->close();
        $stmt = $this->db->prepare("SELECT TIMESTAMPDIFF(SECOND, '1970-01-01 00:00:00', recorded_at_utc) AS issued FROM op_rh_v2_temporary_access_device_rate_events WHERE id_dispositivo=? AND operation_uuid=? AND kind='CHALLENGE'");
        $stmt->bind_param('is', $deviceId, $operationUuid); $stmt->execute(); $issued = (int)$stmt->get_result()->fetch_assoc()['issued']; $stmt->close();
        return $issued;
    }

    /** Transition only an unexpired OPEN alert; callers must hold the device and alert locks. */
    public function resolveAlert(int $deviceId, string $alertUuid, string $state, int $actor, ?string $requestUuid): bool
    {
        $this->requireTransaction();
        if (!in_array($state, ['LINKED_AUTHORIZED','REJECTED','CANCELLED'], true) || $actor < 1
            || (($state === 'LINKED_AUTHORIZED') !== ($requestUuid !== null))) throw new InvalidArgumentException('TEMPORARY_V11_INVALID_TRANSITION');
        $stmt = $this->db->prepare("UPDATE op_rh_v2_temporary_access_biometric_alerts SET status=?, linked_request_uuid=?, resolved_by_user_id=?, resolved_at_utc=UTC_TIMESTAMP(6) WHERE id_dispositivo=? AND alert_uuid=? AND status='OPEN' AND expires_at_utc>UTC_TIMESTAMP(6)");
        $stmt->bind_param('ssiis', $state, $requestUuid, $actor, $deviceId, $alertUuid); $stmt->execute();
        $updated = $stmt->affected_rows === 1; $stmt->close(); return $updated;
    }
}
