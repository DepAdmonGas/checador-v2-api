<?php
declare(strict_types=1);

require_once __DIR__ . '/shift/ShiftWorkerMembershipService.php';
require_once __DIR__ . '/shift/WorkplaceTimezoneAuthorityService.php';

/** API-owned, append-only writer for REMOTE-SOURCE-P01 source expectations. */
final class RemoteSourcePolicyAdminService
{
    private mysqli $db;
    public function __construct(mysqli $db) { $this->db = $db; }

    public function read(int $workerId, int $workplaceId, string $effectiveDate): array
    {
        self::assertScopeInput($workerId, $workplaceId, $effectiveDate);
        $this->assertWorkerAndMembership($workerId, $workplaceId, $effectiveDate, false);
        $hasState = $this->hasPolicyState();
        $columns = 'id,policy_ref,id_personal,workplace_id,policy_version,effective_from_local_date,source_mode,approved_by_user_id,approval_ref,reason,created_at_utc';
        if ($hasState) $columns .= ',policy_state';
        $stmt = $this->db->prepare("SELECT {$columns} FROM op_rh_v2_attendance_source_policy_versions WHERE id_personal=? AND workplace_id=? ORDER BY effective_from_local_date DESC,policy_version DESC LIMIT 100");
        if (!$stmt) throw new RuntimeException('SOURCE_POLICY_READ_UNAVAILABLE');
        $stmt->bind_param('ii', $workerId, $workplaceId);
        if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('SOURCE_POLICY_READ_UNAVAILABLE'); }
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        $effective = null;
        foreach ($rows as $row) {
            if ((string)$row['effective_from_local_date'] <= $effectiveDate) { $effective = $row; break; }
        }
        $effectiveState = $effective === null ? null : (string)($effective['policy_state'] ?? 'ACTIVE');
        $effectiveMode = $effective !== null && $effectiveState === 'ACTIVE'
            ? (string)$effective['source_mode'] : null;
        return [
            'worker_id'=>$workerId, 'workplace_id'=>$workplaceId, 'effective_date'=>$effectiveDate,
            'status'=>$effective === null ? 'NO_EFFECTIVE_POLICY' : ($effectiveState === 'REVOKED' ? 'REVOKED' : 'ACTIVE'),
            'effective_policy'=>$effective === null ? null : self::projectPolicyRow($effective),
            'effective_source_mode'=>$effectiveMode,
            'history'=>array_map(self::projectPolicyRow(...), array_reverse($rows)),
            'history_limit'=>100, 'history_may_be_truncated'=>count($rows) === 100,
        ];
    }

    /** @param array{action:string,source_mode?:string,effective_from_local_date:string,approval_ref:string,reason:string} $input */
    public function createVersion(int $actorId, int $workerId, int $workplaceId, array $input, string $idempotencyKey): array
    {
        $action = (string)($input['action'] ?? '');
        $mode = $input['source_mode'] ?? null;
        $date = (string)($input['effective_from_local_date'] ?? '');
        $approvalRef = trim((string)($input['approval_ref'] ?? ''));
        $reason = trim((string)($input['reason'] ?? ''));
        if ($actorId < 1 || !in_array($action, ['SET_MODE','REVOKE'], true)
            || ($action === 'SET_MODE' && !in_array($mode, ['BIOMETRIC_ONLY','REMOTE_ONLY','MIXED'], true))
            || ($action === 'REVOKE' && $mode !== null)
            || !preg_match('/\A[A-Za-z0-9._:-]{1,64}\z/D', $idempotencyKey)
            || !preg_match('/\A[A-Za-z0-9._:\/-]{8,80}\z/D', $approvalRef)
            || mb_strlen($reason, 'UTF-8') < 5 || mb_strlen($reason, 'UTF-8') > 500) {
            throw new DomainException('INVALID_SOURCE_POLICY_INPUT');
        }
        self::assertScopeInput($workerId, $workplaceId, $date);
        $hasState = $this->hasPolicyState();
        if ($action === 'REVOKE' && !$hasState) throw new DomainException('SOURCE_POLICY_REVOCATION_SCHEMA_REQUIRED');
        $policyRef = hash('sha256', "REMOTE-SOURCE-POLICY-IDEMPOTENCY/V1\0" . $actorId . "\0" . $idempotencyKey);
        if (!$this->db->begin_transaction()) throw new RuntimeException('SOURCE_POLICY_TRANSACTION_UNAVAILABLE');
        try {
            $worker = $this->db->prepare('SELECT id FROM op_rh_personal WHERE id=? AND estado=1 FOR UPDATE');
            if (!$worker) throw new RuntimeException('SOURCE_POLICY_WORKER_READ_UNAVAILABLE');
            $worker->bind_param('i', $workerId);
            if (!$worker->execute() || !$worker->get_result()->fetch_assoc()) throw new DomainException('WORKER_UNAVAILABLE');
            $worker->close();
            $this->assertWorkerAndMembership($workerId, $workplaceId, $date, true);

            $existing = $this->byReference($policyRef, $hasState, true);
            if ($existing !== null) {
                if (!$this->matchesRequest($existing, $actorId, $workerId, $workplaceId, $date, $action, $mode, $approvalRef, $reason)) {
                    throw new DomainException('IDEMPOTENCY_CONFLICT');
                }
                if (!$this->db->commit()) throw new RuntimeException('SOURCE_POLICY_COMMIT_FAILED');
                return ['policy'=>self::projectPolicyRow($existing), 'idempotent_replay'=>true];
            }

            $timezone = (new WorkplaceTimezoneAuthorityService($this->db))->resolve($workplaceId, $date);
            $now = $this->databaseNow();
            $todayLocal = (new DateTimeImmutable($now, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone($timezone))->format('Y-m-d');
            if ($date <= $todayLocal) throw new DomainException('POLICY_MUST_BE_PROSPECTIVE');

            $latest = $this->latest($workerId, $workplaceId, $hasState, true);
            if ($latest !== null && $date <= (string)$latest['effective_from_local_date']) {
                throw new DomainException('POLICY_VERSION_DATE_CONFLICT');
            }
            if ($action === 'REVOKE' && ($latest === null || ($latest['policy_state'] ?? 'ACTIVE') !== 'ACTIVE')) {
                throw new DomainException('SOURCE_POLICY_NOT_ACTIVE');
            }
            $sourceMode = $action === 'REVOKE' ? (string)$latest['source_mode'] : (string)$mode;

            $self = $this->db->prepare("SELECT id FROM op_rh_v2_portal_worker_identity WHERE id_usuario=? AND id_personal=? AND estado='ACTIVE' LIMIT 1");
            if (!$self) throw new RuntimeException('SOURCE_POLICY_IDENTITY_READ_UNAVAILABLE');
            $self->bind_param('ii', $actorId, $workerId);
            if (!$self->execute()) { $self->close(); throw new RuntimeException('SOURCE_POLICY_IDENTITY_READ_UNAVAILABLE'); }
            $isSelf = $self->get_result()->fetch_assoc() !== null;
            $self->close();
            if ($isSelf) throw new DomainException('SELF_ASSIGNMENT_DENIED');

            $version = $latest === null ? 1 : ((int)$latest['policy_version'] + 1);
            if ($hasState) {
                $state = $action === 'REVOKE' ? 'REVOKED' : 'ACTIVE';
                $insert = $this->db->prepare('INSERT INTO op_rh_v2_attendance_source_policy_versions (policy_ref,id_personal,workplace_id,policy_version,effective_from_local_date,source_mode,policy_state,approved_by_user_id,approval_ref,reason,created_at_utc) VALUES (?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP(6))');
                if (!$insert) throw new RuntimeException('SOURCE_POLICY_WRITE_UNAVAILABLE');
                $insert->bind_param('siiisssiss', $policyRef, $workerId, $workplaceId, $version, $date, $sourceMode, $state, $actorId, $approvalRef, $reason);
            } else {
                $insert = $this->db->prepare('INSERT INTO op_rh_v2_attendance_source_policy_versions (policy_ref,id_personal,workplace_id,policy_version,effective_from_local_date,source_mode,approved_by_user_id,approval_ref,reason,created_at_utc) VALUES (?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP(6))');
                if (!$insert) throw new RuntimeException('SOURCE_POLICY_WRITE_UNAVAILABLE');
                $insert->bind_param('siiississ', $policyRef, $workerId, $workplaceId, $version, $date, $sourceMode, $actorId, $approvalRef, $reason);
            }
            if (!$insert->execute()) {
                $errno = (int)$insert->errno;
                $insert->close();
                if ($errno === 1062) throw new DomainException('POLICY_VERSION_DATE_CONFLICT');
                throw new RuntimeException('SOURCE_POLICY_WRITE_UNAVAILABLE');
            }
            $id = (int)$this->db->insert_id;
            $insert->close();
            $created = $this->byId($id, $hasState);
            if ($created === null || !$this->matchesRequest($created, $actorId, $workerId, $workplaceId, $date, $action, $mode, $approvalRef, $reason)
                || (int)$created['policy_version'] !== $version || (string)$created['policy_ref'] !== $policyRef) {
                throw new RuntimeException('SOURCE_POLICY_READBACK_MISMATCH');
            }
            if (!$this->db->commit()) throw new RuntimeException('SOURCE_POLICY_COMMIT_FAILED');
            return ['policy'=>self::projectPolicyRow($created), 'idempotent_replay'=>false];
        } catch (Throwable $exception) {
            $this->db->rollback();
            throw $exception;
        }
    }

    private function assertWorkerAndMembership(int $workerId, int $workplaceId, string $date, bool $lock): void
    {
        $stmt = $this->db->prepare('SELECT id FROM op_rh_personal WHERE id=? AND estado=1' . ($lock ? ' FOR UPDATE' : ''));
        if (!$stmt) throw new RuntimeException('SOURCE_POLICY_WORKER_READ_UNAVAILABLE');
        $stmt->bind_param('i', $workerId);
        if (!$stmt->execute() || !$stmt->get_result()->fetch_assoc()) { $stmt->close(); throw new DomainException('WORKER_UNAVAILABLE'); }
        $stmt->close();
        try { (new ShiftWorkerMembershipService($this->db))->assertLocalDateMembership($workerId, $workplaceId, $date); }
        catch (Throwable) { throw new DomainException('WORKER_MEMBERSHIP_UNVERIFIED'); }
    }

    private function latest(int $workerId, int $workplaceId, bool $hasState, bool $forUpdate): ?array
    {
        $columns = 'id,policy_ref,id_personal,workplace_id,policy_version,effective_from_local_date,source_mode,approved_by_user_id,approval_ref,reason,created_at_utc' . ($hasState ? ',policy_state' : '');
        $stmt = $this->db->prepare("SELECT {$columns} FROM op_rh_v2_attendance_source_policy_versions WHERE id_personal=? AND workplace_id=? ORDER BY effective_from_local_date DESC,policy_version DESC LIMIT 1" . ($forUpdate ? ' FOR UPDATE' : ''));
        if (!$stmt) throw new RuntimeException('SOURCE_POLICY_READ_UNAVAILABLE');
        $stmt->bind_param('ii', $workerId, $workplaceId);
        if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('SOURCE_POLICY_READ_UNAVAILABLE'); }
        $row = $stmt->get_result()->fetch_assoc() ?: null;
        $stmt->close();
        return $row;
    }

    private function byReference(string $ref, bool $hasState, bool $forUpdate): ?array
    {
        $columns = 'id,policy_ref,id_personal,workplace_id,policy_version,effective_from_local_date,source_mode,approved_by_user_id,approval_ref,reason,created_at_utc' . ($hasState ? ',policy_state' : '');
        $stmt = $this->db->prepare("SELECT {$columns} FROM op_rh_v2_attendance_source_policy_versions WHERE policy_ref=? LIMIT 1" . ($forUpdate ? ' FOR UPDATE' : ''));
        if (!$stmt) throw new RuntimeException('SOURCE_POLICY_READ_UNAVAILABLE');
        $stmt->bind_param('s', $ref); $stmt->execute(); $row = $stmt->get_result()->fetch_assoc() ?: null; $stmt->close(); return $row;
    }

    private function byId(int $id, bool $hasState): ?array
    {
        $columns = 'id,policy_ref,id_personal,workplace_id,policy_version,effective_from_local_date,source_mode,approved_by_user_id,approval_ref,reason,created_at_utc' . ($hasState ? ',policy_state' : '');
        $stmt = $this->db->prepare("SELECT {$columns} FROM op_rh_v2_attendance_source_policy_versions WHERE id=? LIMIT 1");
        if (!$stmt) throw new RuntimeException('SOURCE_POLICY_READBACK_UNAVAILABLE');
        $stmt->bind_param('i', $id); $stmt->execute(); $row = $stmt->get_result()->fetch_assoc() ?: null; $stmt->close(); return $row;
    }

    private function matchesRequest(array $row, int $actor, int $worker, int $workplace, string $date, string $action, mixed $mode, string $approvalRef, string $reason): bool
    {
        return (int)$row['approved_by_user_id'] === $actor && (int)$row['id_personal'] === $worker
            && (int)$row['workplace_id'] === $workplace && (string)$row['effective_from_local_date'] === $date
            && (string)$row['source_mode'] === (string)($mode ?? $row['source_mode'])
            && (($row['policy_state'] ?? 'ACTIVE') === ($action === 'REVOKE' ? 'REVOKED' : 'ACTIVE'))
            && (string)$row['approval_ref'] === $approvalRef && (string)$row['reason'] === $reason;
    }

    /** Stable, minimized JSON projection shared by GET history and POST policy responses. */
    private static function projectPolicyRow(array $row): array
    {
        return [
            // BIGINT UNSIGNED is serialized as a decimal string to avoid JSON/JS precision loss.
            'id'=>(string)$row['id'],
            'policy_ref'=>(string)$row['policy_ref'],
            'id_personal'=>(int)$row['id_personal'],
            'workplace_id'=>(int)$row['workplace_id'],
            'policy_version'=>(int)$row['policy_version'],
            'effective_from_local_date'=>(string)$row['effective_from_local_date'],
            'source_mode'=>(string)$row['source_mode'],
            // The base schema predates revocation. Its rows are ACTIVE by definition.
            'policy_state'=>(string)($row['policy_state'] ?? 'ACTIVE'),
            'approved_by_user_id'=>(int)$row['approved_by_user_id'],
            'approval_ref'=>(string)$row['approval_ref'],
            'reason'=>(string)$row['reason'],
            'created_at_utc'=>(string)$row['created_at_utc'],
        ];
    }

    private function hasPolicyState(): bool
    {
        $result = $this->db->query("SELECT COUNT(*) AS n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_v2_attendance_source_policy_versions' AND COLUMN_NAME='policy_state'");
        if (!$result instanceof mysqli_result) throw new RuntimeException('SOURCE_POLICY_SCHEMA_READ_FAILED');
        return (int)($result->fetch_assoc()['n'] ?? 0) === 1;
    }

    private function databaseNow(): string
    {
        $result = $this->db->query('SELECT UTC_TIMESTAMP(6) AS now_utc');
        if (!$result instanceof mysqli_result) throw new RuntimeException('SOURCE_POLICY_CLOCK_UNAVAILABLE');
        return (string)$result->fetch_assoc()['now_utc'];
    }

    private static function assertScopeInput(int $workerId, int $workplaceId, string $date): void
    {
        if ($workerId < 1 || $workplaceId < 1 || !preg_match('/\A\d{4}-\d{2}-\d{2}\z/D', $date)) throw new DomainException('INVALID_SOURCE_POLICY_INPUT');
        [$year,$month,$day] = array_map('intval', explode('-', $date));
        if (!checkdate($month,$day,$year)) throw new DomainException('INVALID_SOURCE_POLICY_INPUT');
    }
}
