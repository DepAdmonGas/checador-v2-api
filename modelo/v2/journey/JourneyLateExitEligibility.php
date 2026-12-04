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

    /** Return current, same-station source events after the ordinary J1 edge. */
    public static function lateEvents(mysqli $db, int $worker, int $station, string $regularEndUtc): array
    {
        $stmt = $db->prepare("SELECT id,event_uuid,id_dispositivo,id_estacion_resuelta,id_personal_resuelto,ocurrido_at_utc,
                    processing_status,validation_flags
                FROM op_rh_v2_marcaciones_crudas
                WHERE id_personal_resuelto=? AND ocurrido_at_utc>? AND ocurrido_at_utc<=UTC_TIMESTAMP()
                ORDER BY ocurrido_at_utc,id LIMIT 2");
        if (!$stmt) throw new RuntimeException('LATE_EXIT_PUNCH_READ_FAILED');
        try {
            $stmt->bind_param('is', $worker, $regularEndUtc);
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
}
