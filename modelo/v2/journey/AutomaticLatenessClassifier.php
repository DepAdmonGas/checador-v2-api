<?php
declare(strict_types=1);

namespace modelo\v2\journey;

use mysqli;
use RuntimeException;
use Throwable;

require_once __DIR__.'/JourneyMariaDbLock.php';
require_once __DIR__.'/JourneyV11OperationalContext.php';

/** Reads only persisted J1/J2 and the M11 policy effective on the work date. */
final class AutomaticLatenessClassifier
{
    public function __construct(private mysqli $db) {}

    /** Canonical display projection; it never changes the persisted state. */
    public static function provisionalIndicator(string $state, ?int $policyId, ?int $punchId, ?int $delta, ?int $tolerance): ?string
    {
        if ($state !== 'PROVISIONAL' || ($policyId??0)<1 || ($punchId??0)<1 || $delta===null || $tolerance===null) return null;
        return $delta>$tolerance?'POSIBLE_RETARDO':'SIN_POSIBLE_RETARDO';
    }

    /** Temporary entry status only; Level 2 confidence remains an independent result. */
    public static function temporalEntryStatus(bool $scheduled, bool $j1Unambiguous, bool $entryRecognized,
        ?string $scheduledStartUtc, ?string $asOfUtc, ?int $toleranceMinutes, ?int $possibleAbsenceMinutes): string
    {
        if (!$scheduled) return 'NO_APLICA';
        if (!$j1Unambiguous || $scheduledStartUtc === null || $asOfUtc === null || $toleranceMinutes === null
            || $toleranceMinutes < 0 || $toleranceMinutes > 120
            || ($possibleAbsenceMinutes !== null && $possibleAbsenceMinutes <= $toleranceMinutes)) return 'INDETERMINADO';
        if ($entryRecognized) return 'ENTRADA_RECONOCIDA';
        $utc = new \DateTimeZone('UTC');
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $scheduledStartUtc, $utc);
        $asOf = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $asOfUtc, $utc);
        if (!$start || !$asOf || $start->format('Y-m-d H:i:s') !== $scheduledStartUtc
            || $asOf->format('Y-m-d H:i:s') !== $asOfUtc) return 'INDETERMINADO';
        $elapsed = $asOf->getTimestamp() - $start->getTimestamp();
        if ($elapsed <= $toleranceMinutes * 60) return 'ENTRADA_PENDIENTE';
        if ($possibleAbsenceMinutes === null) return 'INDETERMINADO';
        if ($elapsed < $possibleAbsenceMinutes * 60) return 'ENTRADA_VENCIDA';
        return 'POSIBLE_FALTA';
    }

    private function provisionalIndicatorForEvaluation(int $evaluationId): ?string
    {
        $stmt=$this->db->prepare('SELECT e.estado_retardo_automatico,e.id_politica_m11,e.id_marcacion_entrada,e.tolerancia_retardo_segundos,s.delta_llegada_segundos FROM op_rh_v2_evaluaciones_administrativas e LEFT JOIN op_rh_v2_calculos_segmentos s ON s.id=e.id_calculo_segmento_entrada WHERE e.id=?');
        $stmt->bind_param('i',$evaluationId);$stmt->execute();$row=$stmt->get_result()->fetch_assoc();$stmt->close();
        if(!$row)return null;
        return self::provisionalIndicator($row['estado_retardo_automatico']??'',isset($row['id_politica_m11'])?(int)$row['id_politica_m11']:null,isset($row['id_marcacion_entrada'])?(int)$row['id_marcacion_entrada']:null,$row['delta_llegada_segundos']!==null?(int)$row['delta_llegada_segundos']:null,$row['tolerancia_retardo_segundos']!==null?(int)$row['tolerancia_retardo_segundos']:null);
    }

    public function classify(int $calculationId): array
    {
        if ($calculationId < 1) throw new RuntimeException('LATENESS_CALCULATION_INVALID');
        $stmt = $this->db->prepare('SELECT c.id, c.id_personal, c.id_estacion, c.fecha_jornada_local,
                c.id_pareo_jornada, c.id_jornada_programada, c.estado_calculo,
                j.tipo_jornada, j.scheduled_start_utc, j.id_personal AS shift_worker,
                j.id_estacion AS shift_workplace, j.fecha_jornada_local AS shift_date,
                p.id_jornada_programada AS pairing_shift, p.id_personal AS pairing_worker,
                p.id_estacion AS pairing_workplace, p.fecha_jornada_local AS pairing_date,
                p.estado_pareo, p.estado_completitud_l2
            FROM op_rh_v2_calculos_jornada c
            JOIN op_rh_v2_jornadas_programadas j ON j.id=c.id_jornada_programada
            JOIN op_rh_v2_pareos_jornada p ON p.id=c.id_pareo_jornada WHERE c.id=?');
        $stmt->bind_param('i', $calculationId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row || (int)$row['id_personal'] !== (int)$row['shift_worker']
            || (int)$row['id_personal'] !== (int)$row['pairing_worker']
            || (int)$row['id_estacion'] !== (int)$row['shift_workplace']
            || (int)$row['id_estacion'] !== (int)$row['pairing_workplace']
            || (string)$row['fecha_jornada_local'] !== (string)$row['shift_date']
            || (string)$row['fecha_jornada_local'] !== (string)$row['pairing_date']
            || (int)$row['id_jornada_programada'] !== (int)$row['pairing_shift']) {
            throw new RuntimeException('LATENESS_PROVENANCE_INVALID');
        }
        $result = ['estado_retardo_automatico'=>'INDETERMINADO','id_politica_m11'=>null,
            'tolerancia_retardo_segundos'=>null,'id_calculo_segmento_entrada'=>null,
            'id_marcacion_entrada'=>null,'estado_entrada_temporal'=>'INDETERMINADO',
            'umbral_posible_falta_segundos'=>null];
        if ($row['tipo_jornada'] !== 'SCHEDULED' || $row['scheduled_start_utc'] === null) {
            $result['estado_entrada_temporal']='NO_APLICA';
            return $result;
        }

        $station = (int)$row['id_estacion']; $date = (string)$row['fecha_jornada_local'];
        $stmt = $this->db->prepare('SELECT id,retardo_tolerance_minutes,possible_absence_threshold_minutes FROM op_rh_v2_attendance_policy_versions
            WHERE workplace_id=? AND effective_from_local_date<=? ORDER BY effective_from_local_date DESC,policy_version DESC LIMIT 1');
        $stmt->bind_param('is', $station, $date); $stmt->execute();
        $policy = $stmt->get_result()->fetch_assoc(); $stmt->close();
        if (!$policy || (int)$policy['retardo_tolerance_minutes'] < 0 || (int)$policy['retardo_tolerance_minutes'] > 120) return $result;
        $result['id_politica_m11'] = (int)$policy['id'];
        $result['tolerancia_retardo_segundos'] = (int)$policy['retardo_tolerance_minutes'] * 60;
        $possibleAbsence = $policy['possible_absence_threshold_minutes'] === null ? null : (int)$policy['possible_absence_threshold_minutes'];
        if ($possibleAbsence !== null) $result['umbral_posible_falta_segundos'] = $possibleAbsence * 60;

        $stmt = $this->db->prepare("SELECT cs.id,cs.delta_llegada_segundos,ps.id_marcacion_entrada,ps.estado_segmento,
                m.id_personal_resuelto,m.ocurrido_at_utc
            FROM op_rh_v2_calculos_segmentos cs
            JOIN op_rh_v2_pareos_segmentos ps ON ps.id=cs.id_pareo_segmento
            LEFT JOIN op_rh_v2_marcaciones_crudas m ON m.id=ps.id_marcacion_entrada
            WHERE cs.id_calculo_jornada=? AND ps.id_pareo_jornada=?
            ORDER BY cs.ordinal_segmento ASC LIMIT 1");
        $pairId = (int)$row['id_pareo_jornada'];
        $stmt->bind_param('ii', $calculationId, $pairId); $stmt->execute();
        $segment = $stmt->get_result()->fetch_assoc(); $stmt->close();
        $recognized = $segment && $segment['id_marcacion_entrada'] !== null
            && $segment['ocurrido_at_utc'] !== null
            && (int)$segment['id_personal_resuelto'] === (int)$row['id_personal']
            && in_array($segment['estado_segmento'], ['EXACT_PAIR','PARTIAL_MISSING_OUT'], true);
        $j1Unambiguous = in_array($row['estado_pareo'],
            ['EXACT_PAIR','PARTIAL_MISSING_IN','PARTIAL_MISSING_OUT','PENDING_SYNC_COMPLETION','UNMATCHED_NO_PUNCHES'], true);
        $result['estado_entrada_temporal'] = self::temporalEntryStatus(
            true, $j1Unambiguous, (bool)$recognized,
            (string)$row['scheduled_start_utc'],
            (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'),
            (int)$policy['retardo_tolerance_minutes'], $possibleAbsence
        );
        if (!$segment || $segment['delta_llegada_segundos'] === null
            || $segment['id_marcacion_entrada'] === null || $segment['ocurrido_at_utc'] === null
            || (int)$segment['id_personal_resuelto'] !== (int)$row['id_personal']
            || !in_array($segment['estado_segmento'], ['EXACT_PAIR','PARTIAL_MISSING_OUT'], true)
            || !in_array($row['estado_pareo'], ['EXACT_PAIR','PARTIAL_MISSING_IN','PARTIAL_MISSING_OUT','PENDING_SYNC_COMPLETION'], true)
            || !in_array($row['estado_calculo'], ['CALCULATED','PARTIAL_DATA','PENDING_SYNC'], true)) return $result;
        $result['id_calculo_segmento_entrada'] = (int)$segment['id'];
        $result['id_marcacion_entrada'] = (int)$segment['id_marcacion_entrada'];
        if ($row['estado_completitud_l2'] !== 'VERIFIED' && !\JourneyV11OperationalContext::linkedPositiveEvidence($this->db, $pairId)) {
            $result['estado_retardo_automatico'] = 'PROVISIONAL';
        } else {
            $result['estado_retardo_automatico'] = (int)$segment['delta_llegada_segundos'] > $result['tolerancia_retardo_segundos'] ? 'RETARDO' : 'SIN_RETARDO';
        }
        return $result;
    }

    /** Persist an automatic result without performing an administrative decision. */
    public function persistUnderWorkerLock(int $calculationId, int $worker, int $workplace, string $date): array
    {
        if (PHP_SAPI !== 'cli') throw new RuntimeException('LATENESS_CLI_REQUIRED');
        (new \JourneyMariaDbLock($this->db))->assertOwned($worker, $workplace, $date);
        $this->db->begin_transaction();
        try {
            $stmt=$this->db->prepare('SELECT id_jornada_programada FROM op_rh_v2_calculos_jornada WHERE id=? AND id_personal=? AND id_estacion=? AND fecha_jornada_local=? FOR UPDATE');
            $stmt->bind_param('iiis',$calculationId,$worker,$workplace,$date); $stmt->execute();
            $calculation=$stmt->get_result()->fetch_assoc(); $stmt->close();
            if (!$calculation) throw new RuntimeException('LATENESS_SCOPE_INVALID');
            $shiftId=(int)$calculation['id_jornada_programada'];
            $stmt=$this->db->prepare('SELECT id FROM op_rh_v2_pareos_jornada WHERE id_jornada_programada=? ORDER BY revision_numero DESC LIMIT 1');
            $stmt->bind_param('i',$shiftId); $stmt->execute(); $latestPair=$stmt->get_result()->fetch_assoc(); $stmt->close();
            if (!$latestPair) throw new RuntimeException('LATENESS_PAIRING_UNAVAILABLE');
            $pairId=(int)$latestPair['id'];
            $stmt=$this->db->prepare('SELECT id FROM op_rh_v2_calculos_jornada WHERE id_pareo_jornada=? ORDER BY revision_numero DESC LIMIT 1');
            $stmt->bind_param('i',$pairId); $stmt->execute(); $latestCalculation=$stmt->get_result()->fetch_assoc(); $stmt->close();
            if (!$latestCalculation || (int)$latestCalculation['id']!==$calculationId) throw new RuntimeException('LATENESS_CALCULATION_NOT_CURRENT');
            $lateness=$this->classify($calculationId);
            $stmt=$this->db->prepare('SELECT id,estado_evaluacion,estado_revision_humana FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada=? ORDER BY revision_numero DESC LIMIT 1 FOR UPDATE');
            $stmt->bind_param('i',$shiftId); $stmt->execute(); $latest=$stmt->get_result()->fetch_assoc(); $stmt->close();
            if ($latest && $latest['estado_evaluacion']==='FALTA') {
                $this->db->commit();
                return ['status'=>'HUMAN_FALTA_PRESERVED','id_evaluacion'=>(int)$latest['id']];
            }
            if ($latest && in_array($latest['estado_revision_humana'], ['REVIEWED_APPROVED','REVIEWED_REJECTED'], true)) {
                $this->db->commit();
                return ['status'=>'HUMAN_REVIEW_PRESERVED','id_evaluacion'=>(int)$latest['id']];
            }
            $stmt=$this->db->prepare('SELECT id,revision_numero,estado_evaluacion,estado_revision_humana,version_algoritmo_admin,version_politica,estado_retardo_automatico,id_politica_m11,tolerancia_retardo_segundos,id_calculo_segmento_entrada,id_marcacion_entrada,estado_entrada_temporal,umbral_posible_falta_segundos FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada=? AND id_calculo_jornada=? ORDER BY revision_numero DESC LIMIT 1 FOR UPDATE');
            $stmt->bind_param('ii',$shiftId,$calculationId); $stmt->execute();
            $prior=$stmt->get_result()->fetch_assoc(); $stmt->close();
            if ($prior && (int)$prior['id'] !== (int)($latest['id']??0)) $prior=null;
            $priorId=(int)($prior['id'] ?? 0);
            $incidences=[]; $adjustments=[];
            if ($priorId > 0) {
                foreach (['op_rh_v2_evaluaciones_incidencias'=>'id_incidencia_aplicacion','op_rh_v2_evaluaciones_ajustes'=>'id_ajuste_administrativo'] as $table=>$column) {
                    $stmt=$this->db->prepare("SELECT $column AS id FROM $table WHERE id_evaluacion_administrativa=? ORDER BY $column");
                    $stmt->bind_param('i',$priorId); $stmt->execute(); $rows=$stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();
                    $ids=array_map(static fn($r)=>(int)$r['id'],$rows);
                    if ($table==='op_rh_v2_evaluaciones_incidencias') $incidences=$ids; else $adjustments=$ids;
                }
            }
            // Never carry forward an administrative interpretation if M06 or
            // adjustment inputs changed since that interpretation was recorded.
            $stmt=$this->db->prepare("SELECT app.id,m.alcance_incidencia,r.aprobado_por_usuario_id FROM op_rh_v2_incidencias_maestro m JOIN op_rh_v2_incidencias_revisiones r ON r.id_incidencia_maestro=m.id AND r.revision_numero=m.revision_actual LEFT JOIN op_rh_v2_incidencias_aplicaciones app ON app.id_incidencia_revision=r.id AND app.id_jornada_programada=? WHERE m.id_personal=? AND m.estado_actual='ACTIVE' AND r.estado_revision='ACTIVE' AND m.fecha_inicio_local<=? AND m.fecha_fin_local>=? AND (m.alcance_incidencia='WORKER' OR (m.alcance_incidencia='WORKPLACE' AND m.id_estacion=?) OR m.alcance_incidencia NOT IN ('WORKER','WORKPLACE')) ORDER BY app.id FOR UPDATE");
            $stmt->bind_param('iissi',$shiftId,$worker,$date,$date,$workplace); $stmt->execute(); $activeRows=$stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();
            $activeIncidences=[];
            foreach ($activeRows as $row) {
                if ($row['id']===null || (int)($row['aprobado_por_usuario_id']??0)<1 || !in_array($row['alcance_incidencia'],['WORKER','WORKPLACE'],true)) throw new RuntimeException('LATENESS_ADMIN_CONTEXT_STALE');
                $activeIncidences[]=(int)$row['id'];
            }
            sort($activeIncidences,SORT_NUMERIC); sort($incidences,SORT_NUMERIC);
            if ($activeIncidences!==$incidences) throw new RuntimeException('LATENESS_ADMIN_CONTEXT_STALE');
            $stmt=$this->db->prepare("SELECT id FROM op_rh_v2_ajustes_administrativos WHERE id_jornada_programada=? AND id_calculo_jornada=? AND estado_ajuste='ACTIVE' ORDER BY id FOR UPDATE");
            $stmt->bind_param('ii',$shiftId,$calculationId); $stmt->execute(); $activeAdjustments=array_map(static fn($r)=>(int)$r['id'],$stmt->get_result()->fetch_all(MYSQLI_ASSOC)); $stmt->close();
            if ($activeAdjustments!==$adjustments) throw new RuntimeException('LATENESS_ADMIN_CONTEXT_STALE');
            foreach ($incidences as $id) {
                $stmt=$this->db->prepare("SELECT app.id FROM op_rh_v2_incidencias_aplicaciones app JOIN op_rh_v2_incidencias_revisiones r ON r.id=app.id_incidencia_revision JOIN op_rh_v2_incidencias_maestro m ON m.id=r.id_incidencia_maestro WHERE app.id=? AND app.id_jornada_programada=? AND r.estado_revision='ACTIVE' AND r.aprobado_por_usuario_id IS NOT NULL AND r.revision_numero=m.revision_actual AND m.estado_actual='ACTIVE' AND m.id_personal=? AND m.fecha_inicio_local<=? AND m.fecha_fin_local>=? AND (m.alcance_incidencia='WORKER' OR (m.alcance_incidencia='WORKPLACE' AND m.id_estacion=?)) FOR UPDATE");
                $stmt->bind_param('iiissi',$id,$shiftId,$worker,$date,$date,$workplace); $stmt->execute(); $valid=$stmt->get_result()->fetch_assoc(); $stmt->close();
                if (!$valid) throw new RuntimeException('LATENESS_ADMIN_CONTEXT_STALE');
            }
            foreach ($adjustments as $id) {
                $stmt=$this->db->prepare("SELECT id FROM op_rh_v2_ajustes_administrativos WHERE id=? AND id_jornada_programada=? AND id_calculo_jornada=? AND estado_ajuste='ACTIVE' FOR UPDATE");
                $stmt->bind_param('iii',$id,$shiftId,$calculationId); $stmt->execute(); $valid=$stmt->get_result()->fetch_assoc(); $stmt->close();
                if (!$valid) throw new RuntimeException('LATENESS_ADMIN_CONTEXT_STALE');
            }
            if ($prior && (int)$prior['id']===(int)($latest['id']??0) && $prior['estado_retardo_automatico'] !== null) {
                $same=true;
                foreach ($lateness as $key=>$value) {
                    $previous=$prior[$key]===null?null:(is_int($value)?(int)$prior[$key]:$prior[$key]);
                    if ($previous!==$value) { $same=false; break; }
                }
                if ($same) { $indicator=$this->provisionalIndicatorForEvaluation($priorId);$this->db->commit(); return ['id_evaluacion'=>$priorId,'revision_numero'=>(int)$prior['revision_numero'],'is_existing'=>true,'indicacion_retardo_provisional'=>$indicator]+$lateness; }
            }
            $state=(string)($prior['estado_evaluacion'] ?? 'REVIEW_REQUIRED');
            $humanState=(string)($prior['estado_revision_humana'] ?? 'PENDING_REVIEW');
            $algorithm=(string)($prior['version_algoritmo_admin'] ?? 'v2.5-d');
            $policy=(string)($prior['version_politica'] ?? 'POLICY_V1.0_DEFAULT');
            $fingerprint=hash('sha256',json_encode(['m11-lateness-v1',$shiftId,$calculationId,(int)($latest['id']??0),$priorId,$state,$humanState,$algorithm,$policy,$incidences,$adjustments,$lateness],JSON_THROW_ON_ERROR));
            $stmt=$this->db->prepare('SELECT id,revision_numero FROM op_rh_v2_evaluaciones_administrativas WHERE fingerprint_ejecucion=?');
            $stmt->bind_param('s',$fingerprint); $stmt->execute(); $existing=$stmt->get_result()->fetch_assoc(); $stmt->close();
            if ($existing) { $indicator=$this->provisionalIndicatorForEvaluation((int)$existing['id']);$this->db->commit(); return ['id_evaluacion'=>(int)$existing['id'],'revision_numero'=>(int)$existing['revision_numero'],'is_existing'=>true,'indicacion_retardo_provisional'=>$indicator]+$lateness; }
            $stmt=$this->db->prepare('SELECT COALESCE(MAX(revision_numero),0)+1 n FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada=?');
            $stmt->bind_param('i',$shiftId); $stmt->execute(); $revision=(int)$stmt->get_result()->fetch_assoc()['n']; $stmt->close();
            $stmt=$this->db->prepare('INSERT INTO op_rh_v2_evaluaciones_administrativas (id_jornada_programada,id_calculo_jornada,id_personal,id_estacion,fecha_jornada_local,revision_numero,version_algoritmo_admin,version_politica,estado_evaluacion,estado_revision_humana,fingerprint_ejecucion,estado_retardo_automatico,id_politica_m11,tolerancia_retardo_segundos,id_calculo_segmento_entrada,id_marcacion_entrada,estado_entrada_temporal,umbral_posible_falta_segundos,creado_at_utc) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP())');
            $status=$lateness['estado_retardo_automatico']; $m11=$lateness['id_politica_m11']; $tolerance=$lateness['tolerancia_retardo_segundos']; $segment=$lateness['id_calculo_segmento_entrada']; $punch=$lateness['id_marcacion_entrada'];
            $temporal=$lateness['estado_entrada_temporal']; $absenceThreshold=$lateness['umbral_posible_falta_segundos'];
            $stmt->bind_param('iiiisissssssiiiisi',$shiftId,$calculationId,$worker,$workplace,$date,$revision,$algorithm,$policy,$state,$humanState,$fingerprint,$status,$m11,$tolerance,$segment,$punch,$temporal,$absenceThreshold);
            $stmt->execute(); $evaluationId=(int)$stmt->insert_id; $stmt->close();
            foreach (['op_rh_v2_evaluaciones_incidencias'=>['id_incidencia_aplicacion',$incidences],'op_rh_v2_evaluaciones_ajustes'=>['id_ajuste_administrativo',$adjustments]] as $table=>[$column,$ids]) {
                if (!$ids) continue;
                $stmt=$this->db->prepare("INSERT INTO $table (id_evaluacion_administrativa,$column) VALUES (?,?)");
                foreach ($ids as $id) { $stmt->bind_param('ii',$evaluationId,$id); $stmt->execute(); }
                $stmt->close();
            }
            $stmt=$this->db->prepare('SELECT estado_retardo_automatico,id_politica_m11,tolerancia_retardo_segundos,id_calculo_segmento_entrada,id_marcacion_entrada,estado_entrada_temporal,umbral_posible_falta_segundos FROM op_rh_v2_evaluaciones_administrativas WHERE id=?');
            $stmt->bind_param('i',$evaluationId); $stmt->execute(); $stored=$stmt->get_result()->fetch_assoc(); $stmt->close();
            foreach ($lateness as $key=>$value) if (($stored[$key]===null?null:(is_int($value)?(int)$stored[$key]:$stored[$key])) !== $value) throw new RuntimeException('LATENESS_READBACK_MISMATCH');
            $indicator=$this->provisionalIndicatorForEvaluation($evaluationId);
            $this->db->commit();
            return ['id_evaluacion'=>$evaluationId,'revision_numero'=>$revision,'is_existing'=>false,'indicacion_retardo_provisional'=>$indicator]+$lateness;
        } catch (Throwable $e) { $this->db->rollback(); throw $e; }
    }
}
