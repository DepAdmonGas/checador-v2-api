<?php
declare(strict_types=1);

/** Read-only proof of the narrowly authorized late-exit exception. */
final class JourneyLateExitEligibility
{
    /**
     * Return the sole open segment from the latest persisted J1 V1.1 revision.
     * A PENDING_SYNC_COMPLETION header is allowed only when its segment itself
     * is PARTIAL_MISSING_OUT; this never upgrades Level 2 evidence.
     */
    public static function openSegment(mysqli $db, int $worker, int $workplace, int $physicalStation, string $date): ?array
    {
        if ($worker < 1 || $workplace < 1 || $physicalStation < 1 || !preg_match('/\A\d{4}-\d{2}-\d{2}\z/D', $date)) return null;
        $sql = "SELECT p.id AS pairing_id,p.revision_numero,p.version_algoritmo,p.estado_pareo,p.estado_completitud_l2,
                       s.id AS shift_id,s.tipo_jornada,s.scheduled_start_utc,s.scheduled_end_utc,s.payload_segmentos_json,
                       ps.id AS pairing_segment_id,ps.ordinal_segmento,ps.id_marcacion_entrada,ps.id_marcacion_salida,
                       ps.estado_segmento,m.id AS punch_id,m.event_uuid,m.id_dispositivo,m.id_estacion_resuelta,
                       m.id_personal_resuelto,m.ocurrido_at_utc,m.processing_status,m.validation_flags
                FROM op_rh_v2_jornadas_programadas s
                JOIN op_rh_v2_pareos_jornada p ON p.id_jornada_programada=s.id
                JOIN op_rh_v2_pareos_segmentos ps ON ps.id_pareo_jornada=p.id
                LEFT JOIN op_rh_v2_marcaciones_crudas m ON m.id=ps.id_marcacion_entrada
                WHERE s.id_personal=? AND s.id_estacion=? AND s.fecha_jornada_local=? AND s.tipo_jornada='SCHEDULED'
                  AND p.revision_numero=(SELECT MAX(p2.revision_numero) FROM op_rh_v2_pareos_jornada p2 WHERE p2.id_jornada_programada=s.id)
                ORDER BY ps.ordinal_segmento";
        $stmt = $db->prepare($sql);
        if (!$stmt) throw new RuntimeException('LATE_EXIT_J1_READ_FAILED');
        try {
            $stmt->bind_param('iis', $worker, $workplace, $date);
            if (!$stmt->execute() || !($res = $stmt->get_result())) throw new RuntimeException('LATE_EXIT_J1_READ_FAILED');
            $rows = $res->fetch_all(MYSQLI_ASSOC);
        } finally { $stmt->close(); }
        if (!$rows) return null;
        $eligible = [];
        foreach ($rows as $row) {
            if (($row['version_algoritmo'] ?? '') !== 'v2.5-p1-v11'
                || !in_array($row['estado_pareo'] ?? '', ['PARTIAL_MISSING_OUT','PENDING_SYNC_COMPLETION'], true)
                || ($row['estado_segmento'] ?? '') !== 'PARTIAL_MISSING_OUT'
                || (int)($row['id_marcacion_entrada'] ?? 0) < 1
                || $row['id_marcacion_salida'] !== null
                || (int)($row['id_personal_resuelto'] ?? 0) !== $worker
                || (int)($row['id_estacion_resuelta'] ?? 0) !== $physicalStation
                || ($row['processing_status'] ?? '') !== 'RECEIVED'
                || !in_array((string)($row['validation_flags'] ?? ''), ['', '[]'], true)
                || !is_string($row['event_uuid'] ?? null) || $row['event_uuid'] === '') {
                continue;
            }
            $eligible[] = $row;
        }
        return count($eligible) === 1 ? $eligible[0] : null;
    }

    /**
     * Return late-exit candidates after the ordinary J1 edge.
     *
     * Events already claimed by another effective J1 revision (or by the J1
     * revision referenced by the latest visible J2) belong to that persisted
     * journey and must not be reinterpreted as candidates for this open shift.
     * This keeps later, already-resolved workdays from poisoning a historical
     * preflight. Unclaimed events and claims within this same shift remain in
     * the candidate set, so real ambiguity is still rejected below.
     */
    public static function lateEvents(mysqli $db, int $worker, int $station, string $regularEndUtc, int $openShiftId): array
    {
        if ($worker < 1 || $station < 1 || $openShiftId < 1
            || !preg_match('/\\A\\d{4}-\\d{2}-\\d{2} \\d{2}:\\d{2}:\\d{2}\\z/D', $regularEndUtc)) {
            throw new InvalidArgumentException('LATE_EXIT_INVALID_SCOPE');
        }
        $activeClaim = "(
                    NOT EXISTS (SELECT 1 FROM op_rh_v2_pareos_jornada newer
                                WHERE newer.id_jornada_programada=p.id_jornada_programada
                                  AND newer.revision_numero>p.revision_numero)
                    OR EXISTS (SELECT 1 FROM op_rh_v2_calculos_jornada c
                               WHERE c.id_pareo_jornada=p.id
                                 AND NOT EXISTS (SELECT 1 FROM op_rh_v2_calculos_jornada c2
                                                 WHERE c2.id_jornada_programada=c.id_jornada_programada
                                                   AND c2.id>c.id))
                )";
        $stmt = $db->prepare("SELECT m.id,m.event_uuid,m.id_dispositivo,m.id_estacion_resuelta,m.id_personal_resuelto,m.ocurrido_at_utc,
                    processing_status,validation_flags
                FROM op_rh_v2_marcaciones_crudas m
                WHERE m.id_personal_resuelto=? AND m.ocurrido_at_utc>? AND m.ocurrido_at_utc<=UTC_TIMESTAMP()
                  AND NOT EXISTS (
                    SELECT 1 FROM op_rh_v2_pareos_segmentos ps
                    JOIN op_rh_v2_pareos_jornada p ON p.id=ps.id_pareo_jornada
                    WHERE (ps.id_marcacion_entrada=m.id OR ps.id_marcacion_salida=m.id)
                      AND p.id_jornada_programada<>? AND $activeClaim
                  )
                  AND NOT EXISTS (
                    SELECT 1 FROM op_rh_v2_pareos_marcaciones_asociadas a
                    JOIN op_rh_v2_pareos_jornada p ON p.id=a.id_pareo_jornada
                    WHERE a.id_marcacion_cruda=m.id
                      AND p.id_jornada_programada<>? AND $activeClaim
                  )
                ORDER BY m.ocurrido_at_utc,m.id LIMIT 2");
        if (!$stmt) throw new RuntimeException('LATE_EXIT_PUNCH_READ_FAILED');
        try {
            $stmt->bind_param('isii', $worker, $regularEndUtc, $openShiftId, $openShiftId);
            if (!$stmt->execute() || !($res=$stmt->get_result())) throw new RuntimeException('LATE_EXIT_PUNCH_READ_FAILED');
            $rows=$res->fetch_all(MYSQLI_ASSOC);
        } finally { $stmt->close(); }
        foreach ($rows as $row) {
            if ((int)($row['id_estacion_resuelta'] ?? 0) !== $station
                || ($row['processing_status'] ?? '') !== 'RECEIVED'
                || !in_array((string)($row['validation_flags'] ?? ''), ['', '[]'], true)) {
                return ['events'=>[], 'conflict'=>true, 'upper_utc'=>null];
            }
        }
        // A second distinct event beyond the ordinary boundary could be a
        // next-shift entry or another segment's punch. The exception is
        // intentionally single-event; duplicates remain immutable and require
        // the ordinary ambiguity/review path.
        if (count($rows) > 1) return ['events'=>[], 'conflict'=>true, 'upper_utc'=>null];
        return ['events'=>$rows, 'conflict'=>false,
            'upper_utc'=>$rows ? (string)$rows[count($rows)-1]['ocurrido_at_utc'] : null];
    }

    /**
     * Preserve a late exit already linked by the latest canonical J1 revision.
     * Once that revision closes the segment, openSegment() correctly stops
     * offering it as a new candidate; the persisted association remains part
     * of the same J1 input on reevaluation and must stay in its window.
     */
    public static function persistedLateExit(mysqli $db, int $worker, int $workplace, int $physicalStation, string $date): array
    {
        if ($worker < 1 || $workplace < 1 || $physicalStation < 1
            || !preg_match('/\\A\\d{4}-\\d{2}-\\d{2}\\z/D', $date)) {
            throw new InvalidArgumentException('LATE_EXIT_INVALID_SCOPE');
        }
        $stmt=$db->prepare("SELECT p.id AS pairing_id,p.version_algoritmo,s.id AS shift_id,s.payload_segmentos_json,
                    ps.ordinal_segmento,ps.estado_segmento,ps.id_marcacion_entrada,ps.id_marcacion_salida,
                    mi.event_uuid entry_uuid,mi.id_personal_resuelto entry_worker,mi.id_estacion_resuelta entry_station,
                    mi.ocurrido_at_utc entry_at,mi.processing_status entry_status,mi.validation_flags entry_flags,
                    mo.id exit_id,mo.event_uuid exit_uuid,mo.id_dispositivo,mo.id_personal_resuelto exit_worker,
                    mo.id_estacion_resuelta exit_station,mo.ocurrido_at_utc exit_at,
                    mo.processing_status exit_status,mo.validation_flags exit_flags
                FROM op_rh_v2_jornadas_programadas s
                JOIN op_rh_v2_pareos_jornada p ON p.id_jornada_programada=s.id
                JOIN op_rh_v2_pareos_segmentos ps ON ps.id_pareo_jornada=p.id
                LEFT JOIN op_rh_v2_marcaciones_crudas mi ON mi.id=ps.id_marcacion_entrada
                LEFT JOIN op_rh_v2_marcaciones_crudas mo ON mo.id=ps.id_marcacion_salida
                WHERE s.id_personal=? AND s.id_estacion=? AND s.fecha_jornada_local=? AND s.tipo_jornada='SCHEDULED'
                  AND p.version_algoritmo='v2.5-p1-v11'
                  AND p.revision_numero=(SELECT MAX(p2.revision_numero) FROM op_rh_v2_pareos_jornada p2 WHERE p2.id_jornada_programada=s.id)
                ORDER BY ps.ordinal_segmento");
        if (!$stmt) throw new RuntimeException('LATE_EXIT_J1_READ_FAILED');
        try {
            $stmt->bind_param('iis',$worker,$workplace,$date);
            if (!$stmt->execute()||!($res=$stmt->get_result())) throw new RuntimeException('LATE_EXIT_J1_READ_FAILED');
            $rows=$res->fetch_all(MYSQLI_ASSOC);
        } finally { $stmt->close(); }
        if (!$rows) return ['events'=>[],'conflict'=>false,'upper_utc'=>null,'ordinal'=>null];

        $utc=new DateTimeZone('UTC'); $late=[];
        foreach ($rows as $row) {
            if (($row['estado_segmento']??null)!=='EXACT_PAIR' || (int)($row['id_marcacion_salida']??0)<1) continue;
            $payload=json_decode((string)($row['payload_segmentos_json']??''),true);
            if (!is_array($payload)) return ['events'=>[],'conflict'=>true,'upper_utc'=>null,'ordinal'=>null];
            $segment=null;
            foreach ($payload as $candidate) {
                if (is_array($candidate) && (int)($candidate['ordinal']??0)===(int)$row['ordinal_segmento']) {
                    if ($segment!==null) return ['events'=>[],'conflict'=>true,'upper_utc'=>null,'ordinal'=>null];
                    $segment=$candidate;
                }
            }
            $end=(string)($segment['scheduled_end_utc']??'');
            $endAt=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$end,$utc);
            if (!$endAt||$endAt->format('Y-m-d H:i:s')!==$end) return ['events'=>[],'conflict'=>true,'upper_utc'=>null,'ordinal'=>null];
            $ordinaryEnd=$endAt->modify('+4 hours')->format('Y-m-d H:i:s');
            if (($row['exit_at']??null)===null) return ['events'=>[],'conflict'=>true,'upper_utc'=>null,'ordinal'=>null];
            if ((string)$row['exit_at']<=$ordinaryEnd) continue;
            if (($row['entry_at']??null)===null || (string)$row['entry_at']>(string)$row['exit_at']
                || !is_string($row['entry_uuid']??null) || $row['entry_uuid']===''
                || !is_string($row['exit_uuid']??null) || $row['exit_uuid']===''
                || (int)($row['entry_worker']??0)!==$worker || (int)($row['exit_worker']??0)!==$worker
                || (int)($row['entry_station']??0)!==$physicalStation || (int)($row['exit_station']??0)!==$physicalStation
                || ($row['entry_status']??null)!=='RECEIVED' || ($row['exit_status']??null)!=='RECEIVED'
                || !in_array((string)($row['entry_flags']??''),['','[]'],true)
                || !in_array((string)($row['exit_flags']??''),['','[]'],true)) {
                return ['events'=>[],'conflict'=>true,'upper_utc'=>null,'ordinal'=>null];
            }
            $late[]=['ordinal'=>(int)$row['ordinal_segmento'],'event'=>[
                'id'=>(int)$row['exit_id'],'event_uuid'=>(string)$row['exit_uuid'],
                'id_dispositivo'=>(int)$row['id_dispositivo'],'id_estacion_resuelta'=>(int)$row['exit_station'],
                'id_personal_resuelto'=>(int)$row['exit_worker'],'ocurrido_at_utc'=>(string)$row['exit_at'],
                'processing_status'=>(string)$row['exit_status'],'validation_flags'=>(string)$row['exit_flags']
            ]];
        }
        if (count($late)>1) return ['events'=>[],'conflict'=>true,'upper_utc'=>null,'ordinal'=>null];
        if (!$late) return ['events'=>[],'conflict'=>false,'upper_utc'=>null,'ordinal'=>null];
        return ['events'=>[$late[0]['event']],'conflict'=>false,'upper_utc'=>$late[0]['event']['ocurrido_at_utc'],'ordinal'=>$late[0]['ordinal']];
    }
}
