<?php
declare(strict_types=1);

/** True only for the existing, explicitly enabled disposable batch E2E profile. */
function journeyBatchE2eProfileRequested(): bool {
    return PHP_SAPI === 'cli'
        && getenv('CHECADOR_E2E_ISOLATED') === '1'
        && getenv('APP_ENV') === 'test'
        && getenv('DB_HOST') === 'localhost'
        && getenv('DB_NAME') === 'checador_batch_isolated_v1';
}

/** proc_open may omit an explicitly empty environment value from the child. */
function journeyBatchRestoreEmptyE2ePassword(): void {
    if (journeyBatchE2eProfileRequested() && getenv('DB_PASS') === false) {
        putenv('DB_PASS=');
    }
}

/** Checkpoint data belongs in a private state directory, separate from config. */
function journeyBatchCheckpointDirectory(array $config,string $configPath): string {
    $requested=$config['checkpoint_directory']??dirname($configPath);
    if (!is_string($requested)||!str_starts_with($requested,'/')||is_link($requested)) throw new RuntimeException('BATCH_STATE_DIRECTORY_DENIED');
    $real=realpath($requested); $stat=$real?lstat($real):false;
    if (!$real||$real!==$requested||!is_dir($real)||!$stat||$stat['uid']!==posix_geteuid()||($stat['mode']&0022)!==0) {
        throw new RuntimeException('BATCH_STATE_DIRECTORY_DENIED');
    }
    return $real;
}

/** Attest the actual connection with the same filesystem/process verifier used by other E2E paths. */
function journeyBatchE2eDatabaseAttested(mysqli $db): bool {
    if (!journeyBatchE2eProfileRequested() || stripos($db->host_info, 'socket') === false) return false;
    try {
        require_once __DIR__.'/ChecadorE2EIsolation.php';
        $result=$db->query('SELECT DATABASE() AS db, CURRENT_USER() AS principal, @@socket AS socket, '
            .'@@port AS port, @@skip_networking AS skip_networking, @@datadir AS datadir, @@pid_file AS pid_file');
        $identity=$result?$result->fetch_assoc():null;
        return is_array($identity)
            && ChecadorE2EIsolation::verify($identity,(string)($identity['socket']??''));
    } catch (Throwable $exception) {
        return false;
    }
}

/** Preserve materialized schedule authority when an assignment is no longer present. */
function journeyBatchTarget(mysqli $db,int $worker,int $station,string $date): string {
    $rows=journeyBatchRows($db,'SELECT tipo_jornada FROM op_rh_v2_jornadas_programadas WHERE id_personal=? AND id_estacion=? AND fecha_jornada_local=?','iis',[$worker,$station,$date]);
    if ($rows) return $rows[0]['tipo_jornada'];
    return (new ScheduleResolutionService($db))->resolveSchedule($worker,$station,$date)['estado_jornada']??'UNKNOWN';
}

/**
 * DAY_OFF is an explicit rest-day fact, not a scheduled shift to manufacture.
 * Return a terminal batch disposition only when no unaccounted physical event
 * or unfinished historical J1/J2 work remains. All reads use the historical
 * workplace timezone and the canonical physical-station resolver.
 */
function journeyBatchDayOffDisposition(mysqli $db,int $worker,int $station,string $date): array {
    require_once __DIR__.'/../modelo/v2/shift/WorkplaceTimezoneAuthorityService.php';
    require_once __DIR__.'/../modelo/v2/WorkplacePhysicalStationResolver.php';

    $shifts=journeyBatchRows($db,
        'SELECT id,tipo_jornada,timezone_local FROM op_rh_v2_jornadas_programadas WHERE id_personal=? AND id_estacion=? AND fecha_jornada_local=? ORDER BY id DESC LIMIT 2',
        'iis',[$worker,$station,$date]);
    if (count($shifts)>1) throw new RuntimeException('BATCH_DAY_OFF_SHIFT_AMBIGUOUS');
    $shift=$shifts[0]??null;
    if ($shift!==null && ($shift['tipo_jornada']??null)!=='DAY_OFF') throw new RuntimeException('BATCH_DAY_OFF_TARGET_CHANGED');

    $timezone=$shift!==null?(string)($shift['timezone_local']??''):(new WorkplaceTimezoneAuthorityService($db))->resolve($station,$date);
    $authority=new WorkplaceTimezoneAuthorityService($db);
    if (!$authority->isCanonicalIana($timezone)) throw new RuntimeException('BATCH_DAY_OFF_TIMEZONE_UNRESOLVED');
    $localStart=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$date.' 00:00:00',new DateTimeZone($timezone));
    if (!$localStart||$localStart->format('Y-m-d H:i:s')!==$date.' 00:00:00') throw new RuntimeException('BATCH_DAY_OFF_TIMEZONE_UNRESOLVED');
    $localEnd=$localStart->modify('+1 day');
    $utc=new DateTimeZone('UTC');
    $from=$localStart->setTimezone($utc)->format('Y-m-d H:i:s');
    $to=$localEnd->setTimezone($utc)->format('Y-m-d H:i:s');
    $physical=WorkplacePhysicalStationResolver::resolve($db,$station);
    if ($physical===null) throw new RuntimeException('BATCH_DAY_OFF_STATION_UNRESOLVED');

    // Station-null events are included as ambiguous evidence rather than
    // allowing a no-work skip when their physical origin cannot be resolved.
    $punches=journeyBatchRows($db,
        "SELECT m.id,m.id_estacion_resuelta,
                CASE WHEN EXISTS (SELECT 1 FROM op_rh_v2_pareos_marcaciones_asociadas a WHERE a.id_marcacion_cruda=m.id)
                       OR EXISTS (SELECT 1 FROM op_rh_v2_pareos_segmentos s WHERE s.id_marcacion_entrada=m.id OR s.id_marcacion_salida=m.id)
                     THEN 1 ELSE 0 END AS already_associated,
                CASE WHEN EXISTS (
                       SELECT 1 FROM op_rh_v2_pareos_marcaciones_asociadas a
                       JOIN op_rh_v2_pareos_jornada p ON p.id=a.id_pareo_jornada
                       JOIN op_rh_v2_jornadas_programadas j ON j.id=p.id_jornada_programada
                       WHERE a.id_marcacion_cruda=m.id AND j.tipo_jornada='SCHEDULED'
                     ) OR EXISTS (
                       SELECT 1 FROM op_rh_v2_pareos_segmentos s
                       JOIN op_rh_v2_pareos_jornada p ON p.id=s.id_pareo_jornada
                       JOIN op_rh_v2_jornadas_programadas j ON j.id=p.id_jornada_programada
                       WHERE (s.id_marcacion_entrada=m.id OR s.id_marcacion_salida=m.id) AND j.tipo_jornada='SCHEDULED'
                     ) THEN 1 ELSE 0 END AS scheduled_association
         FROM op_rh_v2_marcaciones_crudas m
         WHERE m.id_personal_resuelto=? AND m.ocurrido_at_utc>=? AND m.ocurrido_at_utc<?
           AND (m.id_estacion_resuelta=? OR m.id_estacion_resuelta IS NULL)
         ORDER BY m.ocurrido_at_utc,m.id",
        'issi',[$worker,$from,$to,$physical]);
    $unknownTime=journeyBatchRows($db,
        'SELECT COUNT(*) AS total FROM op_rh_v2_marcaciones_crudas WHERE id_personal_resuelto=? AND ocurrido_at_utc IS NULL AND (id_estacion_resuelta=? OR id_estacion_resuelta IS NULL)',
        'ii',[$worker,$physical]);
    $unresolvedTime=(int)($unknownTime[0]['total']??0);
    $unassociated=0; $scheduledAssociated=0;
    foreach ($punches as $punch) {
        if ((int)$punch['already_associated']!==1) $unassociated++;
        if ((int)$punch['scheduled_association']===1) $scheduledAssociated++;
    }

    $latestPair=null; $pairCount=0; $calculationCount=0;
    if ($shift!==null) {
        $counts=journeyBatchRows($db,
            'SELECT COUNT(*) AS pair_count FROM op_rh_v2_pareos_jornada WHERE id_jornada_programada=?',
            'i',[(int)$shift['id']]);
        $pairCount=(int)($counts[0]['pair_count']??0);
        $calcCounts=journeyBatchRows($db,
            'SELECT COUNT(*) AS calculation_count FROM op_rh_v2_calculos_jornada WHERE id_jornada_programada=?',
            'i',[(int)$shift['id']]);
        $calculationCount=(int)($calcCounts[0]['calculation_count']??0);
        $latest=journeyBatchRows($db,
            'SELECT p.id,p.revision_numero,EXISTS(SELECT 1 FROM op_rh_v2_calculos_jornada c WHERE c.id_pareo_jornada=p.id) AS has_j2 FROM op_rh_v2_pareos_jornada p WHERE p.id_jornada_programada=? ORDER BY p.revision_numero DESC,p.id DESC LIMIT 1',
            'i',[(int)$shift['id']]);
        $latestPair=$latest[0]??null;
    }

    $detail=[
        'timezone'=>$timezone,'local_date'=>$date,'from_utc_inclusive'=>$from,'to_utc_exclusive'=>$to,
        'physical_station'=>$physical,'raw_punch_count'=>count($punches),'unassociated_punch_count'=>$unassociated,
        'already_associated_to_scheduled_shift_count'=>$scheduledAssociated,
        'unresolved_timestamp_count'=>$unresolvedTime,'shift_id'=>$shift===null?null:(int)$shift['id'],
        'j1_revision_count'=>$pairCount,'j2_calculation_count'=>$calculationCount,
        'latest_j1_id'=>$latestPair===null?null:(int)$latestPair['id'],
        'latest_j1_revision'=>$latestPair===null?null:(int)$latestPair['revision_numero'],
        'latest_j1_has_j2'=>$latestPair===null?null:(bool)$latestPair['has_j2'],
        'pending_administrative_review'=>$unresolvedTime>0||count($punches)>$scheduledAssociated
    ];

    $base=['schedule_status'=>'DAY_OFF','operation'=>'SKIP','persistence_authorized'=>false,'read_only'=>true,'day_off'=>$detail];
    if ($unresolvedTime>0) return $base+['status'=>'BLOCKED','reason'=>'DAY_OFF_PUNCH_TIME_UNRESOLVED'];
    if ($unassociated>0) return $base+['status'=>'BLOCKED','reason'=>'DAY_OFF_PUNCHES_PENDING_REVIEW'];
    if ($latestPair!==null && !(bool)$latestPair['has_j2']) return $base+['status'=>'BLOCKED','reason'=>'DAY_OFF_HISTORICAL_J2_MISSING'];
    if ($latestPair!==null) return $base+['status'=>'UP_TO_DATE','reason'=>'DAY_OFF_HISTORICAL_RESULTS_PRESERVED'];
    if ($shift!==null) return $base+['status'=>'SKIPPED','reason'=>'DAY_OFF_MATERIALIZATION_PRESERVED'];
    if ($punches && $scheduledAssociated===count($punches)) return $base+['status'=>'SKIPPED','reason'=>'DAY_OFF_PUNCHES_ALREADY_ASSOCIATED'];
    if ($punches) return $base+['status'=>'BLOCKED','reason'=>'DAY_OFF_PUNCHES_PENDING_REVIEW'];
    return $base+['status'=>'SKIPPED','reason'=>'DAY_OFF_NO_WORK_PENDING'];
}

function journeyBatchRows(mysqli $db,string $sql,string $types,array $params): array {
    $stmt=$db->prepare($sql);
    if (!$stmt) throw new RuntimeException('BATCH_READ_FAILED');
    try {
        $stmt->bind_param($types,...$params);
        if (!$stmt->execute() || !($result=$stmt->get_result())) throw new RuntimeException('BATCH_READ_FAILED');
        return $result->fetch_all(MYSQLI_ASSOC);
    } finally { $stmt->close(); }
}

function journeyProcessorDryRun(mysqli $db,int $worker,int $station,string $date,?array $coverageAuthorizationContext=null): array {
    // A V1.1 dry-run uses the same plan as the gated J1 writer. No materialization.
    require_once __DIR__ . '/../modelo/v2/journey/JourneyV11OperationalContext.php';
    $context = new JourneyV11OperationalContext($db);
    if (!$db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ') || !$db->query('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY')) throw new RuntimeException('J1_SNAPSHOT_UNAVAILABLE');
    try {
        $target=journeyBatchTarget($db,$worker,$station,$date);
        if (WorkplaceCoverageFeatureGate::isEnabled()) {
            if ($coverageAuthorizationContext === null) throw new RuntimeException('COVERAGE_AUTH_CONTEXT_REQUIRED');
            $effective=(new WorkplaceCoverageService($db))->resolveWorkerEffective($worker,$date,$coverageAuthorizationContext);
            $effectiveStation=(int)($effective['effective_workplace_id']??$effective['id_estacion']??0);
            if (($effective['estado_jornada']??'UNKNOWN')==='UNKNOWN' || $effectiveStation<1) throw new RuntimeException('J1_EFFECTIVE_WORKPLACE_UNAVAILABLE');
            if ($effectiveStation!==$station) return ['mode'=>'dry-run','operation'=>'SKIP','reason'=>'NOT_EFFECTIVE_WORKPLACE','requested_workplace'=>$station,'effective_workplace'=>$effectiveStation,'persistence_authorized'=>false,'read_only'=>true];
        }
        // A confirmed rest day is not a V1.1 scheduled-shift candidate. Skip it
        // only after proving there are no unaccounted punches or pending J1/J2
        // results; physical evidence and immutable history remain untouched.
        if ($target==='DAY_OFF') {
            $disposition=journeyBatchDayOffDisposition($db,$worker,$station,$date);
            return ['mode'=>'dry-run']+$disposition;
        }
        if ($context->policy($station,$date)!==null) {
            if ($target!=='SCHEDULED') return ['mode'=>'dry-run','operation'=>'READ_ONLY','schedule_status'=>$target,'persistence_authorized'=>false,'level2'=>journeyBatchLevel2ReadOnly($db,$worker,$station,$date),'reason'=>'J1_V11_NON_SCHEDULED_NOT_VERIFIED'];
            $plan=(new JourneyV11OperationalContext($db,$coverageAuthorizationContext))->preparePairingEvaluation($worker,$station,$date);
            $plan['active_revision_conflict_ids']=array_values(array_unique(array_map(static fn($r)=>(int)$r['punch_id'],$plan['active_revision_conflicts'])));
            unset($plan['active_revision_conflicts']);
            return ['mode'=>'dry-run','operation'=>'READ_ONLY','schedule_status'=>'SCHEDULED','persistence_authorized'=>false,'level2'=>['window_level2_status'=>$plan['level2_status']??'UNKNOWN','source'=>'EXISTING_READ_ONLY_EVIDENCE'],'plan'=>$plan];
        }
        // Historical V1.0 retains its previous diagnostic only. Do not assert
        // fingerprint or closure parity with the historical writer.
        $shift=journeyBatchRows($db,'SELECT id FROM op_rh_v2_jornadas_programadas WHERE id_personal=? AND id_estacion=? AND fecha_jornada_local=? LIMIT 1','iis',[$worker,$station,$date])[0]??null;
        $reason='SCHEDULE_NOT_EVALUABLE';
        if (in_array($target,['SCHEDULED','DAY_OFF'],true)) {
            if (!$shift) $reason='SHIFT_NOT_MATERIALIZED';
            else {
                $p1=journeyBatchRows($db,'SELECT p.id, EXISTS(SELECT 1 FROM op_rh_v2_calculos_jornada c WHERE c.id_pareo_jornada=p.id) AS has_p2 FROM op_rh_v2_pareos_jornada p WHERE p.id_jornada_programada=? ORDER BY p.revision_numero DESC LIMIT 1','i',[(int)$shift['id']])[0]??null;
                $reason=!$p1?'P1_MISSING':((int)$p1['has_p2']===0?'P2_MISSING':'INPUT_CHANGES_NOT_VERIFIED');
            }
        }
        return ['mode'=>'dry-run','worker'=>$worker,'station'=>$station,'date'=>$date,'schedule_status'=>$target,'reason'=>$reason,'operation'=>'NOT_EXECUTED','persistence_authorized'=>false,'level2'=>journeyBatchLevel2ReadOnly($db,$worker,$station,$date)];
    } finally { $db->rollback(); }
}

/** Resolve one journey's immutable UTC boundaries and physical station. */
function journeyBatchLevel2Scope(mysqli $db,int $worker,int $workplace,string $date): array {
    require_once __DIR__.'/../modelo/v2/WorkplacePhysicalStationResolver.php';
    require_once __DIR__.'/../modelo/v2/journey/JourneyLateExitEligibility.php';
    $shift=journeyBatchRows($db,'SELECT id,tipo_jornada,scheduled_start_utc,scheduled_end_utc,payload_segmentos_json FROM op_rh_v2_jornadas_programadas WHERE id_personal=? AND id_estacion=? AND fecha_jornada_local=? ORDER BY id DESC LIMIT 1','iis',[$worker,$workplace,$date])[0]??null;
    if ($shift!==null) {
        if (($shift['tipo_jornada']??null)!=='SCHEDULED') return ['status'=>'UNKNOWN','reason'=>'NO_SCHEDULED_WINDOW'];
        $from=(string)($shift['scheduled_start_utc']??''); $to=(string)($shift['scheduled_end_utc']??'');
        $segments=json_decode((string)($shift['payload_segmentos_json']??''),true);
        if (!is_array($segments)||!$segments) throw new RuntimeException('BATCH_LEVEL2_WINDOW_UNKNOWN');
        $segmentWindow=JourneyBatchProcessor::level2Window($segments);
        if ($from!==$segmentWindow['from_utc']||$to!==$segmentWindow['to_utc']) throw new RuntimeException('BATCH_LEVEL2_WINDOW_UNKNOWN');
        $window=JourneyBatchProcessor::level2EvidenceWindow($segments);
        $from=$window['from_utc']; $to=$window['to_utc'];
        $latePhysical=WorkplacePhysicalStationResolver::resolve($db,$workplace);
        if ($latePhysical===null) throw new RuntimeException('BATCH_LEVEL2_STATION_UNRESOLVED');
        $open=JourneyLateExitEligibility::openSegment($db,$worker,$workplace,(int)$latePhysical,$date);
        $persistedLateExit=$open===null?JourneyLateExitEligibility::persistedLateExit($db,$worker,$workplace,(int)$latePhysical,$date):null;
        if (($persistedLateExit['conflict']??false)===true) throw new RuntimeException('BATCH_LATE_EXIT_EVIDENCE_CONFLICT');
        if ($open!==null) {
            $late=JourneyLateExitEligibility::lateEvents($db,$worker,(int)$latePhysical,$to,(int)$open['shift_id']);
            if ($late['conflict']) throw new RuntimeException('BATCH_LATE_EXIT_EVIDENCE_CONFLICT');
            if ($late['upper_utc']!==null) $to=$late['upper_utc'];
        } elseif ($persistedLateExit!==null && $persistedLateExit['upper_utc']!==null) {
            $to=(string)$persistedLateExit['upper_utc'];
        }
    } else {
        $resolved=(new ScheduleResolutionService($db))->resolveSchedule($worker,$workplace,$date);
        if (($resolved['estado_jornada']??'UNKNOWN')!=='SCHEDULED') return ['status'=>'UNKNOWN','reason'=>'NO_SCHEDULED_WINDOW'];
        $segments=$resolved['horario_local']['segmentos']??null;
        if (!is_array($segments)||!$segments) throw new RuntimeException('BATCH_LEVEL2_WINDOW_UNKNOWN');
        $scheduled=JourneyBatchProcessor::level2Window($segments);
        $resolvedWindow=$resolved['horario_utc']??null;
        if (!is_array($resolvedWindow)||($resolvedWindow['start_utc']??null)!==$scheduled['from_utc']||($resolvedWindow['end_utc']??null)!==$scheduled['to_utc']) throw new RuntimeException('BATCH_LEVEL2_WINDOW_UNKNOWN');
        $window=JourneyBatchProcessor::level2EvidenceWindow($segments);
        $from=$window['from_utc']; $to=$window['to_utc'];
    }
    $physical=WorkplacePhysicalStationResolver::resolve($db,$workplace);
    if ($physical===null) throw new RuntimeException('BATCH_LEVEL2_STATION_UNRESOLVED');
    return ['status'=>'RESOLVED','physical_station'=>$physical,'from_utc'=>$from,'to_utc'=>$to,'shift_id'=>$shift===null?null:(int)$shift['id']];
}

/** Strictly read-only Level 2 view for batch-dry-run. Missing evidence is UNKNOWN. */
function journeyBatchLevel2ReadOnly(mysqli $db,int $worker,int $workplace,string $date): array {
    $scope=journeyBatchLevel2Scope($db,$worker,$workplace,$date);
    if (($scope['status']??'')!=='RESOLVED') return ['window_level2_status'=>'UNKNOWN','reason'=>$scope['reason']??'WINDOW_UNKNOWN','persisted'=>false];
    require_once __DIR__.'/../modelo/v2/journey/JourneyV11OperationalContext.php';
    $row=(new JourneyV11OperationalContext($db))->level2Evidence((int)$scope['physical_station'],(string)$scope['from_utc'],(string)$scope['to_utc']);
    if ($row===null) return ['window_level2_status'=>'UNKNOWN','reason'=>'EVIDENCE_ABSENT','persisted'=>false,'physical_station'=>$scope['physical_station'],'from_utc'=>$scope['from_utc'],'to_utc'=>$scope['to_utc']];
    return ['window_level2_status'=>JourneyBatchProcessor::level2Status($row),'delivery_completeness'=>$row['delivery_completeness']??'UNKNOWN','operational_coverage'=>$row['operational_coverage']??'UNKNOWN','time_window_attribution'=>$row['time_window_attribution']??'UNKNOWN','evaluation_ref'=>$row['evaluation_ref']??null,'physical_station'=>$scope['physical_station'],'from_utc'=>$scope['from_utc'],'to_utc'=>$scope['to_utc'],'persisted'=>true];
}

/**
 * Return the newest server receipt for frontier, generation or durable audit
 * evidence recorded after the evaluated technical window. Only devices and
 * generations already in the window's authoritative scope are considered.
 * The timestamp is a reevaluation trigger; Level 2 still validates the actual
 * evidence and decides whether it changes delivery/coverage.
 */
function journeyBatchPostWindowEvidenceReceived(mysqli $db,array $relevantGenerations,?array $latest,string $windowFromUtc,string $windowToUtc): ?string {
    if ($latest===null||!is_string($latest['evaluated_at_utc']??null)) return null;
    $evaluatedAt=(string)$latest['evaluated_at_utc'];
    $canonical=json_decode((string)($latest['canonical_evidence_json']??''),true);
    $priorFrontiers=is_array($canonical)?($canonical['capture_frontiers']??[]):[];
    $received=[];
    foreach (($relevantGenerations['generations']??[]) as $generation) {
        $device=(int)($generation['id_dispositivo']??0);
        $name=$generation['device_generation']??null;
        if ($device<1||!is_string($name)||$name==='') continue;
        $candidate=journeyBatchRows($db,"SELECT telemetry_sequence,server_received_at_utc,observado_at_utc,payload_json
            FROM op_rh_v2_dispositivo_telemetria
            WHERE id_dispositivo=? AND device_generation=? AND observado_at_utc>? AND server_received_at_utc>=?
              AND JSON_VALID(payload_json)=1
              AND JSON_EXTRACT(payload_json,'$.captured_through_sequence') IS NOT NULL
            ORDER BY telemetry_sequence DESC LIMIT 1",'isss',[$device,$name,$windowToUtc,$evaluatedAt])[0]??null;
        if ($candidate!==null) {
            $payload=json_decode((string)$candidate['payload_json'],true);
            $prior=null;
            foreach ($priorFrontiers as $item) {
                if ((int)($item['device_id']??0)===$device && (string)($item['device_generation']??'')===$name) { $prior=$item; break; }
            }
            $oldSelected=is_array($prior['frontier']??null)?$prior['frontier']:null;
            $newSignature=json_encode([$payload['captured_through_sequence']??null,$payload['delivery_evidence']??null],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
            $oldSignature=$oldSelected===null?null:json_encode([$oldSelected['captured_through_sequence']??null,$oldSelected['delivery_evidence']??null],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
            // A heartbeat that restates the same already selected frontier and
            // ACK manifest adds no new delivery fact and must not fan out over
            // historical shifts. A first usable frontier or changed proof does.
            if ($oldSelected===null||$newSignature!==$oldSignature) $received[]=(string)$candidate['server_received_at_utc'];
        }
        $audit=journeyBatchRows($db,"SELECT MAX(recibido_at_utc) received_at
            FROM op_rh_v2_marcaciones_intentos_auditoria
            WHERE id_dispositivo=? AND recibido_at_utc>=? AND JSON_VALID(payload_json)=1
              AND JSON_UNQUOTE(JSON_EXTRACT(payload_json,'$.device_generation'))=?",'iss',[$device,$evaluatedAt,$name])[0]['received_at']??null;
        if (is_string($audit)&&$audit!=='') $received[]=$audit;
        $newGeneration=journeyBatchRows($db,'SELECT MAX(registrado_at_utc) received_at FROM op_rh_v2_dispositivo_generaciones WHERE id_dispositivo=? AND registrado_at_utc>? AND registrado_at_utc>=?','iss',[$device,$windowToUtc,$evaluatedAt])[0]['received_at']??null;
        if (is_string($newGeneration)&&$newGeneration!=='') $received[]=$newGeneration;

        $latePunches=journeyBatchRows($db,"SELECT m.source_timestamp_raw,m.effective_timezone,m.ocurrido_at_utc,m.recibido_at_utc
            FROM op_rh_v2_marcaciones_nivel2_metadata n JOIN op_rh_v2_marcaciones_crudas m ON m.id=n.id_raw_punch
            WHERE n.id_dispositivo=? AND n.device_generation=? AND n.es_governado_nivel2=1 AND m.recibido_at_utc>=?",'iss',[$device,$name,$evaluatedAt]);
        foreach ($latePunches as $punch) {
            $source=null; $occurred=(string)($punch['ocurrido_at_utc']??'');
            try {
                $zone=trim((string)($punch['effective_timezone']??''));
                if ($zone==='') throw new RuntimeException('UNRESOLVED_SOURCE_TIME');
                $source=(new DateTimeImmutable((string)$punch['source_timestamp_raw'],new DateTimeZone($zone)))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            } catch (Throwable $e) { $source=null; }
            $sourceRelevant=$source!==null&&$source>=$windowFromUtc&&$source<=$windowToUtc;
            $occurredRelevant=$occurred>=$windowFromUtc&&$occurred<=$windowToUtc;
            if ($source===null||$sourceRelevant||$occurredRelevant) { $received[]=(string)$punch['recibido_at_utc']; }
        }
    }
    if ($received===[]) return null;
    sort($received,SORT_STRING);
    return $received[count($received)-1];
}

/** Called only inside the existing shared worker lock and the gated batch-execute path. */
function journeyBatchEvaluateLevel2(mysqli $db,int $worker,int $workplace,string $date): array {
    require_once __DIR__.'/../modelo/v2/journey/JourneyV11OperationalContext.php';
    // Do not retroactively run the V1.1 coverage path for a historical V1.0
    // journey. The existing V1.0 writer retains its own persisted-evidence rule.
    if ((new JourneyV11OperationalContext($db))->policy($workplace,$date)===null) {
        return ['algorithm_version'=>'V1.0','skipped'=>true,'reason'=>'HISTORICAL_POLICY'];
    }
    $scope=journeyBatchLevel2Scope($db,$worker,$workplace,$date);
    if (($scope['status']??'')!=='RESOLVED') throw new RuntimeException('BATCH_LEVEL2_WINDOW_UNKNOWN');
    $from=(string)$scope['from_utc']; $to=(string)$scope['to_utc']; $physical=(int)$scope['physical_station'];
    $utcNow=(new DateTimeImmutable('now',new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    if (!JourneyBatchProcessor::level2WindowClosed($to,$utcNow)) return ['window_level2_status'=>'UNKNOWN','reason'=>'WINDOW_OPEN','provisional'=>true,'persisted'=>false,'physical_station'=>$physical,'from_utc'=>$from,'to_utc'=>$to];
    require_once __DIR__.'/../modelo/v2/Level2ServerService.php';
    $service=new Level2ServerService(); $policyRef='POLICY_V1.0_DEFAULT';
    // A previously persisted wider window can satisfy the journey interval.
    $latest=journeyBatchRows($db,'SELECT id_estacion,window_from_utc,window_to_utc,coverage_policy_ref,relevant_device_generations_json,delivery_completeness,operational_coverage,time_window_attribution,window_level2_status,evaluation_ref,evaluated_at_utc,canonical_evidence_json FROM op_rh_v2_level2_window_evaluations WHERE id_estacion=? AND window_from_utc<=? AND window_to_utc>=? AND coverage_policy_ref=? ORDER BY id DESC LIMIT 1','isss',[$physical,$from,$to,$policyRef])[0]??null;
    $evidenceFrom=$latest?(string)$latest['window_from_utc']:$from; $evidenceTo=$latest?(string)$latest['window_to_utc']:$to;
    $generations=$service->obtenerGeneracionesYDispositivosRelevantes($db,$physical,$evidenceFrom,$evidenceTo);
    $maxTelemetry=journeyBatchRows($db,'SELECT MAX(t.server_received_at_utc) AS received_at FROM op_rh_v2_dispositivo_telemetria t JOIN op_rh_v2_dispositivo_estacion_historial h ON h.id_dispositivo=t.id_dispositivo WHERE h.id_estacion=? AND h.valido_desde_utc<=? AND (h.valido_hasta_utc IS NULL OR h.valido_hasta_utc>?) AND t.observado_at_utc>=? AND t.observado_at_utc<=?','issss',[$physical,$evidenceTo,$evidenceFrom,$evidenceFrom,$evidenceTo])[0]['received_at']??null;
    $maxPunch=journeyBatchRows($db,'SELECT MAX(m.recibido_at_utc) AS received_at FROM op_rh_v2_marcaciones_crudas m JOIN op_rh_v2_marcaciones_nivel2_metadata n ON n.id_raw_punch=m.id JOIN op_rh_v2_dispositivo_estacion_historial h ON h.id_dispositivo=n.id_dispositivo WHERE h.id_estacion=? AND h.valido_desde_utc<=? AND (h.valido_hasta_utc IS NULL OR h.valido_hasta_utc>?) AND m.ocurrido_at_utc>=? AND m.ocurrido_at_utc<=? AND n.es_governado_nivel2=1','issss',[$physical,$evidenceTo,$evidenceFrom,$evidenceFrom,$evidenceTo])[0]['received_at']??null;
    $maxMetadata=journeyBatchRows($db,'SELECT MAX(n.creado_at_utc) AS received_at FROM op_rh_v2_marcaciones_crudas m JOIN op_rh_v2_marcaciones_nivel2_metadata n ON n.id_raw_punch=m.id JOIN op_rh_v2_dispositivo_estacion_historial h ON h.id_dispositivo=n.id_dispositivo WHERE h.id_estacion=? AND h.valido_desde_utc<=? AND (h.valido_hasta_utc IS NULL OR h.valido_hasta_utc>?) AND m.ocurrido_at_utc>=? AND m.ocurrido_at_utc<=? AND n.es_governado_nivel2=1','issss',[$physical,$evidenceTo,$evidenceFrom,$evidenceFrom,$evidenceTo])[0]['received_at']??null;
    $postWindowEvidence=journeyBatchPostWindowEvidenceReceived($db,$generations,$latest,$evidenceFrom,$evidenceTo);
    $received=array_values(array_filter([$maxTelemetry,$maxPunch,$maxMetadata,$postWindowEvidence],static fn($v)=>is_string($v)&&$v!=='')); sort($received,SORT_STRING); $latestInput=$received?end($received):null;
    if (!JourneyBatchProcessor::shouldEvaluateLevel2($latest,$physical,$from,$to,$policyRef,$generations,$latestInput,$utcNow)) {
        return ['window_level2_status'=>JourneyBatchProcessor::level2Status($latest),'delivery_completeness'=>$latest['delivery_completeness'],'operational_coverage'=>$latest['operational_coverage'],'time_window_attribution'=>$latest['time_window_attribution'],'evaluation_ref'=>$latest['evaluation_ref'],'physical_station'=>$physical,'from_utc'=>$from,'to_utc'=>$to,'persisted'=>true,'reused'=>true];
    }
    $result=$service->evaluarVentanaNivel2($db,$physical,$from,$to,$policyRef);
    if (!is_array($result)||!in_array($result['window_level2_status']??null,['VERIFIED','UNKNOWN','INCOMPLETE'],true)) throw new RuntimeException('BATCH_LEVEL2_EVALUATION_FAILED');
    return $result+['physical_station'=>$physical,'from_utc'=>$from,'to_utc'=>$to,'persisted'=>isset($result['evaluation_ref']),'reused'=>false];
}

/** Scheduled and materialized identities are independent sources. No arbitrary raw-only journey is invented. */
function journeyBatchWorkers(mysqli $db,int $station,string $date,int $after,int $limit): array {
    $week=['LUNES','MARTES','MIERCOLES','JUEVES','VIERNES','SABADO','DOMINGO'];
    $day=$week[(int)(new DateTimeImmutable($date,new DateTimeZone('UTC')))->format('N')-1];
    $sql="SELECT id_personal FROM (
        SELECT id_personal FROM op_rh_v2_turnos_asignaciones
        WHERE id_estacion=? AND dia_semana=? AND valido_desde<=? AND (valido_hasta IS NULL OR valido_hasta>?)
          AND (es_activo=1 OR (es_activo=0 AND valido_hasta IS NOT NULL AND valido_hasta>valido_desde)) AND id_personal>?
        UNION
        SELECT id_personal FROM op_rh_v2_jornadas_programadas WHERE id_estacion=? AND fecha_jornada_local=? AND id_personal>?
    ) candidates ORDER BY id_personal LIMIT ?";
    return array_map(static fn($row)=>(int)$row['id_personal'],journeyBatchRows($db,$sql,'isssiisii',[$station,$day,$date,$date,$after,$station,$date,$after,$limit]));
}

function journeyBatchBounds(mysqli $db,array $stations,?string $from): array {
    $tz=new WorkplaceTimezoneAuthorityService($db); $bounds=[];
    $now=new DateTimeImmutable('now',new DateTimeZone('UTC'));
    foreach ($stations as $station) {
        // Determine the local date from effective authority, including a UTC date boundary.
        $matching=[];
        foreach ([-1,0,1] as $delta) {
            $date=$now->modify(sprintf('%+d days',$delta))->format('Y-m-d');
            try { $zone=$tz->resolve($station,$date); }
            catch (RuntimeException $e) { if ($e->getMessage()!=='WORKPLACE_TIMEZONE_UNRESOLVED') throw $e; continue; }
            if ($now->setTimezone(new DateTimeZone($zone))->format('Y-m-d')===$date) $matching[]=$date;
        }
        if (count($matching)!==1) throw new RuntimeException('BATCH_LOCAL_DATE_UNAVAILABLE');
        $to=$matching[0];
        $rows=journeyBatchRows($db,'SELECT MIN(d) AS first_date FROM (SELECT MIN(valido_desde) AS d FROM op_rh_v2_turnos_asignaciones WHERE id_estacion=? AND (es_activo=1 OR (es_activo=0 AND valido_hasta IS NOT NULL AND valido_hasta>valido_desde)) UNION ALL SELECT MIN(fecha_jornada_local) FROM op_rh_v2_jornadas_programadas WHERE id_estacion=?) dates','ii',[$station,$station]);
        $first=$rows[0]['first_date']??null;
        if ($first===null) continue;
        $start=max($first,JourneyBatchProcessor::FLOOR,$from??JourneyBatchProcessor::FLOOR);
        if ($start<=$to) $bounds[]=['station'=>$station,'from'=>$start,'to'=>$to];
    }
    return $bounds;
}


/** One candidate uses the same production path in the CLI and integration tests. */
function journeyBatchProcessScope(mysqli $db, array $scope, bool $execute, ?array $coverageAuthorizationContext, ?string $latenessFrom = null, bool $remoteSource = false): array {
    ['worker'=>$w,'station'=>$s,'date'=>$d]=$scope;
    if ($remoteSource) {
        require_once __DIR__.'/RemoteJourneyCliProcessor.php';
        $processor=new RemoteJourneyCliProcessor($db,$coverageAuthorizationContext);
        if (!$execute) {
            $preview=$processor->dryRun($w,$s,$d);
            if (($preview['schedule_status']??null)!=='SCHEDULED') {
                return ['status'=>'BLOCKED','reason'=>'SCHEDULE_NOT_EVALUABLE','schedule_status'=>$preview['schedule_status']??'UNKNOWN','read_only'=>true,'source'=>$preview['source']??null];
            }
            $j1=$preview['j1']??[]; $j2=$preview['j2']??[];
            if (($j1['status']??null)==='BLOCKED') {
                return ['status'=>'BLOCKED','reason'=>'J1_V12_EVALUATION_BLOCKED','blockers'=>$j1['reason_codes']??$j1['blockers']??[],'source'=>$preview['source']??null,'read_only'=>true];
            }
            $wouldWrite=(bool)($preview['materialization']['would_materialize']??false)
                || (bool)($preview['source']['evidence_would_be_new']??false)
                || (bool)($j1['would_persist']??false) || (bool)($j2['would_persist']??false);
            return ['status'=>$wouldWrite?'READY':'UP_TO_DATE','reason'=>$wouldWrite?'SOURCE_AWARE_WRITE_REQUIRED':'SOURCE_AWARE_UP_TO_DATE',
                'source'=>$preview['source']??null,'level2'=>$preview['level2']??null,'j1'=>$j1,'j2'=>$j2,'read_only'=>true];
        }
        $result=$processor->execute($w,$s,$d);
        if (($result['status']??null)==='BLOCKED') return $result;
        return $result+['status'=>'EXECUTED'];
    }
    if (!$execute) {
        $preview=journeyProcessorDryRun($db,$w,$s,$d,$coverageAuthorizationContext);
        if (($preview['schedule_status']??null)==='DAY_OFF') {
            return ['status'=>$preview['status'],'reason'=>$preview['reason'],'schedule_status'=>'DAY_OFF','day_off'=>$preview['day_off'],'read_only'=>true];
        }
        $decision=JourneyBatchProcessor::decision($preview);
        return $decision+['level2'=>JourneyBatchProcessor::level2Status($preview['level2']??$preview['plan']['level2_status']??null),'read_only'=>true];
    }
    // Avoid changing the scheduled execution path or adding an extra plan read
    // for ordinary shifts. Only explicit DAY_OFF candidates use this terminal
    // read-only classification before the shared writer is entered.
    if (journeyBatchTarget($db,$w,$s,$d)==='DAY_OFF') {
        $preview=journeyProcessorDryRun($db,$w,$s,$d,$coverageAuthorizationContext);
        if (($preview['schedule_status']??null)==='DAY_OFF') {
            return ['status'=>$preview['status'],'reason'=>$preview['reason'],'schedule_status'=>'DAY_OFF','day_off'=>$preview['day_off'],'read_only'=>true];
        }
    }
    require_once __DIR__.'/../modelo/v2/journey/JourneySharedExecutionService.php';
    // Level 2 evaluation and J1/J2 execute under the same existing
    // worker lock. The shared service revalidates its plan before writes.
    $level2=null; $lateness=null; $administrative=null;
    require_once __DIR__.'/../modelo/v2/journey/AdministrativeEvaluationService.php';
    $afterCalculation=static function(array $calculation) use ($db,$w,$s,$d,$latenessFrom,&$lateness,&$administrative): void {
        // Reconcile M06 only when its current authorized projection differs
        // from evaluation links. Ordinary shifts do not gain an extra admin
        // revision on every batch pass.
        $shiftId=(int)$calculation['id_jornada_programada'];
        $adminCheck=$db->prepare("SELECT
            EXISTS(SELECT 1 FROM op_rh_v2_incidencias_maestro m JOIN op_rh_v2_incidencias_revisiones r ON r.id_incidencia_maestro=m.id AND r.revision_numero=m.revision_actual WHERE m.id_personal=? AND m.estado_actual='ACTIVE' AND r.estado_revision='ACTIVE' AND r.aprobado_por_usuario_id IS NOT NULL AND m.fecha_inicio_local<=? AND m.fecha_fin_local>=? AND (m.alcance_incidencia='WORKER' OR (m.alcance_incidencia='WORKPLACE' AND m.id_estacion=?)))
            OR EXISTS(SELECT 1 FROM op_rh_v2_evaluaciones_incidencias ei JOIN op_rh_v2_evaluaciones_administrativas e ON e.id=ei.id_evaluacion_administrativa WHERE e.id_jornada_programada=? AND e.revision_numero=(SELECT MAX(e2.revision_numero) FROM op_rh_v2_evaluaciones_administrativas e2 WHERE e2.id_jornada_programada=?)) AS needed");
        $adminCheck->bind_param('issiii',$w,$d,$d,$s,$shiftId,$shiftId);$adminCheck->execute();
        $reconcile=(bool)$adminCheck->get_result()->fetch_assoc()['needed'];$adminCheck->close();
        if ($reconcile) {
            $administrative=(new \modelo\v2\journey\AdministrativeEvaluationService($db))->evaluateCalculationRevision((int)$calculation['id'],['batch_reconciliation'=>true,'enforce_p3g_human_falta_gate'=>true]);
            if (!empty($administrative['human_decision_preserved'])) { $lateness=['status'=>'HUMAN_DECISION_PRESERVED']; return; }
        }
        if ($latenessFrom !== null && $d >= $latenessFrom) {
            require_once __DIR__.'/../modelo/v2/journey/AutomaticLatenessClassifier.php';
            $lateness=(new \modelo\v2\journey\AutomaticLatenessClassifier($db))->persistUnderWorkerLock((int)$calculation['id'],$w,$s,$d);
        }
    };
    $result=(new JourneySharedExecutionService($db))->evaluate($w,$s,$d,true,
        static function(int $worker,int $workplace,string $date)use($db,&$level2):void {
            $level2=JourneyBatchProcessor::validateLevel2BeforeExecution(journeyBatchEvaluateLevel2($db,$worker,$workplace,$date));
        },$coverageAuthorizationContext,
        static function(int $worker,int $workplace,string $date)use($db,$coverageAuthorizationContext):void {
            JourneyBatchProcessor::requireExecutablePreview(journeyProcessorDryRun($db,$worker,$workplace,$date,$coverageAuthorizationContext));
        },$afterCalculation);
    return ['status'=>'EXECUTED','reason'=>'SHARED_JOURNEY_EXECUTION','j1_algorithm'=>$result['pairing']['algorithm_version']??$result['pairing']['algorithm']??null,'level2'=>($level2['skipped']??false)?null:JourneyBatchProcessor::level2Status($level2),'level2_reason'=>$level2['reason']??null,'level2_evaluation_ref'=>$level2['evaluation_ref']??null,'level2_reused'=>$level2['reused']??false,'provisional'=>($level2['provisional']??false)||(($result['pairing']['pairing_status']??null)==='PENDING_SYNC_COMPLETION'),'pairing_id'=>$result['pairing']['pairing_id'],'shift_id'=>$result['shift']['id'],'administrative_evaluation'=>$administrative,'automatic_lateness'=>$lateness];
}


/** Execute a batch page after the caller has authenticated the runtime and database. */
function journeyBatchRunCycle(mysqli $db, array $config, array $stations, ?string $from, bool $execute, bool $isPreprod, ?JourneyBatchCheckpoint $checkpoint, bool $remoteSource = false, bool $isProduction = false, ?array $productionExpectedIdentity = null): int {
    $latenessFrom=$config['automatic_lateness_from_local_date']??null;
    if ($latenessFrom!==null && !JourneyBatchProcessor::dateValid($latenessFrom)) throw new RuntimeException('INVALID_LATENESS_START_DATE');
    try {
        $state=$checkpoint?->load();
        if (!$db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ') || !$db->query('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY')) throw new RuntimeException('BATCH_SNAPSHOT_UNAVAILABLE');
        try {
            if ($state===null) $state=['cursor'=>JourneyBatchProcessor::start(journeyBatchBounds($db,$stations,$from)),'cycle'=>1,'blocked'=>0,'ready'=>0,'waiting'=>0];
            elseif (($state['cursor']??null)===null) $state=['cursor'=>JourneyBatchProcessor::start(journeyBatchBounds($db,$stations,$from)),'cycle'=>(int)$state['cycle']+1,'blocked'=>0,'ready'=>0,'waiting'=>0];
            // Checkpoint is local to this authorized scope. Validate every cursor row before SQL.
            $cursor=$state['cursor'];
            if (!is_array($cursor['bounds']??null)||!is_int($cursor['index']??null)||!is_int($cursor['worker']??null)||$cursor['worker']<0||($cursor['bounds']&&(!isset($cursor['bounds'][$cursor['index']])||!JourneyBatchProcessor::dateValid($cursor['date']??null)))) throw new RuntimeException('BATCH_STATE_INVALID');
            foreach ($cursor['bounds'] as $b) if (!in_array($b['station']??null,$stations,true)||!JourneyBatchProcessor::dateValid($b['from']??null)||!JourneyBatchProcessor::dateValid($b['to']??null)||$b['from']>$b['to']||($from!==null&&$b['from']<$from)) throw new RuntimeException('BATCH_STATE_INVALID');
            $page=JourneyBatchProcessor::page($cursor,fn($s,$d,$w,$n)=>journeyBatchWorkers($db,$s,$d,$w,$n));
        } finally { $db->rollback(); }
        $coverageAuthorizationContext=['principal_type'=>'SERVICE','service_id'=>(string)$config['service_id'],'system_uid'=>posix_geteuid(),'stations'=>$stations,'preprod_verified'=>$isPreprod,'production_verified'=>$isProduction,'production_expected_identity'=>$productionExpectedIdentity];
        $results=JourneyBatchProcessor::process($page['items'],fn($scope)=>journeyBatchProcessScope($db,$scope,$execute,$coverageAuthorizationContext,$latenessFrom,$remoteSource));
        $blocked=count(array_filter($results,static fn($r)=>in_array($r['status'],['BLOCKED','RETRY_NEXT_CYCLE'],true)));
        $retry=count(array_filter($results,static fn($r)=>$r['status']==='RETRY_NEXT_CYCLE'));
        $waiting=count(array_filter($results,static fn($r)=>$r['status']==='WAITING_WINDOW'));
        $state['cursor']=$page['next']; $state['blocked']=(int)$state['blocked']+$blocked;
        $state['ready']=(int)($state['ready']??0)+count(array_filter($results,static fn($r)=>$r['status']==='READY'));
        $state['waiting']=(int)($state['waiting']??0)+$waiting;
        // Save only after the page was attempted. Crash before save replays the page;
        // failed identities are revisited on the next recurring full reconciliation.
        if ($checkpoint!==null) $checkpoint->save($state);
        echo json_encode(['mode'=>$remoteSource?($execute?'remote-source-batch-execute':'remote-source-batch-dry-run'):($execute?'batch-execute':'batch-dry-run'),'service_id'=>$config['service_id'],'operation'=>$execute?'EXECUTION':'READ_ONLY','database_writes_enabled'=>$execute,'cycle'=>$state['cycle'],'scan_cycle_complete'=>$page['next']===null,'complete'=>$page['next']===null&&$state['blocked']===0&&$state['ready']===0&&$state['waiting']===0,'processed'=>count($results),'blocked_in_cycle'=>$state['blocked'],'ready_in_cycle'=>$state['ready'],'waiting_for_window_in_cycle'=>$state['waiting'],'retry_next_cycle'=>$retry,'local_checkpoint_saved'=>$checkpoint!==null,'next_cursor'=>$page['next']===null?null:array_intersect_key($page['next'],array_flip(['date','index','worker'])),'limitations'=>['PERIODIC_RECONCILIATION_NOT_IMMEDIATE_CHANGE_FEED','V1_0_AND_NON_SCHEDULED_AUTOMATIC_WRITES_NOT_VERIFIED'],'results'=>$results],JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR).PHP_EOL;
        return JourneyBatchProcessor::exitCode($results,$execute,(int)$state['blocked']);
    } finally { if ($checkpoint!==null) $checkpoint->close(); }
}

function journeyBatchMain(array $opts,int $argc,bool $remoteSource = false): int {
    if ($argc!==($remoteSource?4:3) || count($opts)!==($remoteSource?3:2) || !isset($opts['config']) || (isset($opts['batch-dry-run'])===isset($opts['batch-execute'])) || !function_exists('posix_geteuid')) throw new RuntimeException('INVALID_BATCH_OPTIONS');
    $execute=isset($opts['batch-execute']);
    $path=$opts['config']; $real=is_string($path)&&str_starts_with($path,'/')&&!is_link($path)?realpath($path):false;
    $repo=realpath(dirname(__DIR__)); $stat=$real?stat($real):false;
    if (!$stat || !is_file($real) || str_starts_with($real,$repo.'/') || ($stat['mode']&0077)!==0 || !in_array($stat['uid'],[0,posix_geteuid()],true)) throw new RuntimeException('INVALID_CONFIG_PERMISSIONS');
    $config=json_decode((string)file_get_contents($real),true,32,JSON_THROW_ON_ERROR);
    if (!is_array($config)) throw new RuntimeException('SERVICE_SCOPE_DENIED');
    require_once __DIR__.'/JourneyEnvironmentProfile.php';
    JourneyEnvironmentProfile::validate($config,posix_geteuid());
    $stations=$config['stations']; foreach ($stations as $station) if (!is_int($station)||$station<1) throw new RuntimeException('SERVICE_SCOPE_DENIED');
    $stations=array_values(array_unique($stations)); sort($stations,SORT_NUMERIC);
    $from=$config['batch_from_local_date']??null;
    if ($from!==null&&!JourneyBatchProcessor::dateValid($from)) throw new RuntimeException('INVALID_BATCH_START_DATE');
    $environment=(string)($config['environment']??'development');
    $isPreprod=$environment==='preprod';
    $isProduction=$environment==='production';
    $deploymentProfile=$isPreprod||$isProduction;
    // No deployment or write authorization implied by presence of the command.
    if ($execute && $remoteSource && (($config['execution_enabled']??false)!==true || ($config['batch_execution_enabled']??false)!==true
        || ($config['remote_source_execution_enabled']??false)!==true || ($config['remote_source_batch_execution_enabled']??false)!==true
        || $from===null || getenv('CHECADOR_JOURNEY_CLI_EXECUTION_ENABLED')!=='1' || getenv('CHECADOR_JOURNEY_BATCH_EXECUTION_ENABLED')!=='1'
        || getenv('CHECADOR_REMOTE_SOURCE_BATCH_EXECUTION_ENABLED')!=='1' || getenv('CHECADOR_REMOTE_SOURCE_EVIDENCE_ENABLED')!=='1'
        || getenv('CHECADOR_J1_V12_PERSISTENCE_ENABLED')!=='1' || getenv('CHECADOR_J2_SOURCE_AWARE_PERSISTENCE_ENABLED')!=='1')) throw new RuntimeException('REMOTE_SOURCE_BATCH_EXECUTION_DISABLED');
    if ($execute && !$remoteSource && (($config['execution_enabled']??false)!==true || ($config['batch_execution_enabled']??false)!==true || $from===null || getenv('CHECADOR_JOURNEY_CLI_EXECUTION_ENABLED')!=='1' || getenv('CHECADOR_J1_V11_PERSISTENCE_ENABLED')!=='1' || getenv('CHECADOR_JOURNEY_BATCH_EXECUTION_ENABLED')!=='1')) throw new RuntimeException('BATCH_EXECUTION_DISABLED');
    if($execute&&$isPreprod&&getenv('CHECADOR_JOURNEY_BATCH_PREPROD_EXECUTION_ENABLED')!=='1')throw new RuntimeException('PREPROD_BATCH_EXECUTION_DISABLED');
    if($execute&&$isProduction&&getenv('CHECADOR_JOURNEY_BATCH_PRODUCTION_EXECUTION_ENABLED')!=='1')throw new RuntimeException('PRODUCTION_BATCH_EXECUTION_DISABLED');
    if($execute&&$remoteSource&&$isPreprod&&getenv('CHECADOR_REMOTE_SOURCE_BATCH_PREPROD_ENABLED')!=='1')throw new RuntimeException('PREPROD_REMOTE_SOURCE_BATCH_DISABLED');
    if($execute&&$remoteSource&&$isProduction&&getenv('CHECADOR_REMOTE_SOURCE_BATCH_PRODUCTION_ENABLED')!=='1')throw new RuntimeException('PRODUCTION_REMOTE_SOURCE_BATCH_DISABLED');
    // Deployment targets are accepted only through their root-authorized,
    // socket-only profile; local remains pinned to bd_admongas or isolated E2E.
    $e2eRequested=journeyBatchE2eProfileRequested();
    if ($remoteSource && !$deploymentProfile && ($environment!=='development' || (!$e2eRequested && getenv('APP_ENV')!=='local'))) throw new RuntimeException('REMOTE_SOURCE_LOCAL_ONLY');
    if (!$deploymentProfile && (!in_array(getenv('DB_HOST'),['localhost','127.0.0.1','::1'],true)
        || (getenv('DB_NAME')!=='bd_admongas'&&!$e2eRequested))) throw new RuntimeException('DATABASE_SCOPE_DENIED');
    journeyBatchRestoreEmptyE2ePassword();
    require_once __DIR__.'/../modelo/BD.php';
    require_once __DIR__.'/../modelo/v2/shift/ScheduleResolutionService.php';
    require_once __DIR__.'/../modelo/v2/shift/WorkplaceTimezoneAuthorityService.php';
    $productionExpectedIdentity=null;
    if ($isPreprod) {
        [$db,$hostIdentity,$identity]=JourneyEnvironmentProfile::connectPreprod($config,$execute?'batch_write':'dry_run');
        $key=JourneyEnvironmentProfile::proposedPreprodCheckpointKey(['environment'=>'preprod','server_identity'=>$hostIdentity,'database'=>$identity['db'],'service_id'=>$config['service_id'],'sql_account'=>$identity['account'],'scope'=>json_encode(['stations'=>$stations,'from'=>$from,'mode'=>$execute?'execute':'dry-run','remote_source'=>$remoteSource],JSON_THROW_ON_ERROR)]);
    } elseif($isProduction) {
        [$db,$hostIdentity,$identity,$productionExpectedIdentity]=JourneyEnvironmentProfile::connectProduction($config,$execute?'batch_write':'dry_run');
        $key=hash('sha256',json_encode(['version'=>2,'environment'=>'production','server_identity'=>$hostIdentity,'database'=>$identity['db'],'service'=>$config['service_id'],'sql_account'=>$identity['account'],'stations'=>$stations,'from'=>$from,'mode'=>$execute?'execute':'dry-run','remote_source'=>$remoteSource],JSON_THROW_ON_ERROR));
    } else {
        $db=(new BD())->conectarBD();
        $identity=$db->query('SELECT DATABASE() AS db')->fetch_assoc();
        if (($identity['db']??null)!=='bd_admongas'&&!journeyBatchE2eDatabaseAttested($db)) throw new RuntimeException('DATABASE_SCOPE_DENIED');
        $key=hash('sha256',json_encode(['version'=>1,'config'=>$real,'service'=>$config['service_id'],'stations'=>$stations,'from'=>$from,'database'=>$identity['db'],'mode'=>$execute?'execute':'dry-run','remote_source'=>$remoteSource],JSON_THROW_ON_ERROR));
    }
    JourneyEnvironmentProfile::requireUtcSession($db);
    // Dry-run must not create or update local checkpoint/lock files. It is a
    // read-only snapshot and returns its next cursor for explicit inspection.
    $checkpoint=$execute?new JourneyBatchCheckpoint(journeyBatchCheckpointDirectory($config,$real),$key):null;
    try { return journeyBatchRunCycle($db,$config,$stations,$from,$execute,$isPreprod,$checkpoint,$remoteSource,$isProduction,$productionExpectedIdentity); }
    finally { $db->close(); }
}
