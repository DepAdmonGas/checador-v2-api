<?php
include_once __DIR__ . "/../BD.php";
include_once __DIR__ . "/Portal3JwtAuthHelper.php";

class Level2ServerService {

    /**
     * Reconcile the immutable source timestamp with its stored UTC projection for
     * governed punches belonging to generations relevant to this window. Server
     * receipt time is deliberately not used as a substitute for occurrence time.
     */
    private function sourceTimestampWindowEvidence($conexion, array $generations, string $fromUtc, string $toUtc): array {
        $utc = new DateTimeZone('UTC');
        $fromTs = (new DateTimeImmutable($fromUtc, $utc))->getTimestamp();
        $toTs = (new DateTimeImmutable($toUtc, $utc))->getTimestamp();
        $records = [];
        $status = 'VERIFIED';
        $issueCount = 0;
        $evaluatedEventCount = 0;

        foreach ($generations as $generation) {
            $deviceId = (int)($generation['id_dispositivo'] ?? 0);
            $generationId = (string)($generation['device_generation'] ?? '');
            if ($deviceId < 1 || $generationId === '') continue;

            $stmt = $conexion->prepare('SELECT m.event_uuid, m.source_timestamp_raw, m.effective_timezone, m.ocurrido_at_utc
                FROM op_rh_v2_marcaciones_nivel2_metadata l2
                JOIN op_rh_v2_marcaciones_crudas m ON m.id = l2.id_raw_punch
                WHERE l2.id_dispositivo = ? AND l2.device_generation = ? AND l2.es_governado_nivel2 = 1
                ORDER BY m.id ASC');
            if (!$stmt) throw new RuntimeException('LEVEL2_SOURCE_TIMESTAMP_QUERY_FAILED');
            $stmt->bind_param('is', $deviceId, $generationId);
            if (!$stmt->execute()) {
                $stmt->close();
                throw new RuntimeException('LEVEL2_SOURCE_TIMESTAMP_QUERY_FAILED');
            }
            $result = $stmt->get_result();
            if (!$result) {
                $stmt->close();
                throw new RuntimeException('LEVEL2_SOURCE_TIMESTAMP_QUERY_FAILED');
            }

            while ($row = $result->fetch_assoc()) {
                $sourceUtc = null;
                try {
                    $effectiveTimezone = trim((string)($row['effective_timezone'] ?? ''));
                    if ($effectiveTimezone === '') throw new RuntimeException('LEVEL2_SOURCE_TIMEZONE_UNKNOWN');
                    $sourceDate = new DateTimeImmutable((string)$row['source_timestamp_raw'], new DateTimeZone($effectiveTimezone));
                    $sourceUtc = $sourceDate->setTimezone($utc)->format('Y-m-d H:i:s');
                } catch (Throwable $exception) {
                    // An unparseable governed timestamp cannot be assigned to any
                    // business window, so it must never support VERIFIED absence.
                    $status = 'UNKNOWN';
                    $issueCount++;
                    $evaluatedEventCount++;
                    $records[] = [
                        'event_uuid' => (string)$row['event_uuid'],
                        'source_timestamp_utc' => null,
                        'occurred_at_utc' => $row['ocurrido_at_utc'],
                        'result' => 'SOURCE_TIME_UNRESOLVED'
                    ];
                    continue;
                }

                $occurredUtc = $row['ocurrido_at_utc'] === null ? null : (string)$row['ocurrido_at_utc'];
                $sourceTs = strtotime($sourceUtc . ' UTC');
                $occurredTs = $occurredUtc === null ? false : strtotime($occurredUtc . ' UTC');
                $sourceInWindow = $sourceTs !== false && $sourceTs >= $fromTs && $sourceTs <= $toTs;
                $occurredInWindow = $occurredTs !== false && $occurredTs >= $fromTs && $occurredTs <= $toTs;

                if ($occurredUtc === null || $occurredTs === false) {
                    if ($sourceInWindow) {
                        if ($status !== 'UNKNOWN') $status = 'UNKNOWN';
                        $issueCount++;
                        $evaluatedEventCount++;
                        $records[] = [
                            'event_uuid' => (string)$row['event_uuid'],
                            'source_timestamp_utc' => $sourceUtc,
                            'occurred_at_utc' => $occurredUtc,
                            'result' => 'OCCURRENCE_PROJECTION_MISSING'
                        ];
                    }
                    continue;
                }

                if ($sourceUtc !== $occurredUtc && ($sourceInWindow || $occurredInWindow)) {
                    if ($status === 'VERIFIED') $status = 'DEGRADED';
                    $issueCount++;
                    $evaluatedEventCount++;
                    $records[] = [
                        'event_uuid' => (string)$row['event_uuid'],
                        'source_timestamp_utc' => $sourceUtc,
                        'occurred_at_utc' => $occurredUtc,
                        'result' => 'SOURCE_OCCURRENCE_MISMATCH'
                    ];
                } elseif ($sourceInWindow || $occurredInWindow) {
                    $evaluatedEventCount++;
                    $records[] = [
                        'event_uuid' => (string)$row['event_uuid'],
                        'source_timestamp_utc' => $sourceUtc,
                        'occurred_at_utc' => $occurredUtc,
                        'result' => 'MATCH'
                    ];
                }
            }
            $stmt->close();
        }

        usort($records, static fn(array $a, array $b): int => strcmp($a['event_uuid'], $b['event_uuid']));
        $canonical = json_encode($records, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        return [
            'status' => $status,
            'checked_event_count' => $evaluatedEventCount,
            'issue_count' => $issueCount,
            'evidence_digest' => hash('sha256', $canonical)
        ];
    }

    // 1. Registro y Consulta de Generaciones de Dispositivo
    public function registrarGeneracion($conexion, int $idDispositivo, string $deviceUuid, string $deviceGeneration): array {
        $idDispositivo = (int)$idDispositivo;
        $deviceUuid = trim($deviceUuid);
        $deviceGeneration = trim($deviceGeneration);

        if ($idDispositivo <= 0 || empty($deviceUuid) || empty($deviceGeneration)) {
            return ['success' => false, 'code' => 400, 'status' => 'BAD_REQUEST', 'error' => 'Identificadores de dispositivo o generación inválidos.'];
        }

        // Verificar que idDispositivo coincida con deviceUuid
        $stmtCheck = $conexion->prepare('SELECT id, uuid_dispositivo FROM op_rh_v2_dispositivos WHERE id = ? LIMIT 1');
        $stmtCheck->bind_param('i', $idDispositivo);
        $stmtCheck->execute();
        $disp = $stmtCheck->get_result()->fetch_assoc();
        $stmtCheck->close();

        if (!$disp || $disp['uuid_dispositivo'] !== $deviceUuid) {
            return ['success' => false, 'code' => 403, 'status' => 'DEVICE_MISMATCH', 'error' => 'El dispositivo autenticado no coincide con el UUID proporcionado.'];
        }

        // Buscar si ya existe la generación
        $stmtGen = $conexion->prepare('SELECT id, estado FROM op_rh_v2_dispositivo_generaciones WHERE device_uuid = ? AND device_generation = ? LIMIT 1');
        $stmtGen->bind_param('ss', $deviceUuid, $deviceGeneration);
        $stmtGen->execute();
        $existing = $stmtGen->get_result()->fetch_assoc();
        $stmtGen->close();

        if ($existing) {
            return ['success' => true, 'code' => 200, 'status' => 'ALREADY_REGISTERED', 'id' => (int)$existing['id'], 'estado' => $existing['estado']];
        }

        // Marcar generaciones anteriores como CLOSED para este dispositivo
        $stmtClose = $conexion->prepare('UPDATE op_rh_v2_dispositivo_generaciones SET estado = "CLOSED", cerrado_at_utc = UTC_TIMESTAMP() WHERE id_dispositivo = ? AND estado = "ACTIVE"');
        $stmtClose->bind_param('i', $idDispositivo);
        $stmtClose->execute();
        $stmtClose->close();

        // Insertar nueva generación activa
        $nowUtc = gmdate('Y-m-d H:i:s');
        $stmtIns = $conexion->prepare('INSERT INTO op_rh_v2_dispositivo_generaciones (id_dispositivo, device_uuid, device_generation, estado, registrado_at_utc) VALUES (?, ?, ?, "ACTIVE", ?)');
        $stmtIns->bind_param('isss', $idDispositivo, $deviceUuid, $deviceGeneration, $nowUtc);
        
        if ($stmtIns->execute()) {
            $genId = (int)$stmtIns->insert_id;
            $stmtIns->close();
            return ['success' => true, 'code' => 201, 'status' => 'REGISTERED', 'id' => $genId, 'estado' => 'ACTIVE'];
        } else {
            $stmtIns->close();
            return ['success' => false, 'code' => 500, 'status' => 'INTERNAL_ERROR', 'error' => 'Error al registrar generación de dispositivo.'];
        }
    }

    public function validarGeneracionDispositivo($conexion, int $idDispositivo, string $deviceGeneration): bool {
        $stmt = $conexion->prepare('SELECT id FROM op_rh_v2_dispositivo_generaciones WHERE id_dispositivo = ? AND device_generation = ? LIMIT 1');
        $stmt->bind_param('is', $idDispositivo, $deviceGeneration);
        $stmt->execute();
        $res = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $res !== null;
    }

    // 2. Historial de Asignaciones Dispositivo <-> Estación
    /**
     * Resuelve la estación asignada al dispositivo en el instante efectivo del evento.
     * Los intervalos son semiabiertos [valido_desde_utc, valido_hasta_utc), en UTC.
     * Fail closed: historial ausente, ambiguo o con estación no catalogada no produce una estación.
     */
    public function resolverEstacionHistorica($conexion, int $idDispositivo, string $ocurridoAtUtc): array {
        if ($idDispositivo <= 0 || trim($ocurridoAtUtc) === '') {
            return ['success' => false, 'status' => 'INVALID_EVENT_TIME'];
        }

        $stmt = $conexion->prepare(
            'SELECT id_estacion FROM op_rh_v2_dispositivo_estacion_historial
             WHERE id_dispositivo = ?
               AND valido_desde_utc <= ?
               AND (valido_hasta_utc IS NULL OR valido_hasta_utc > ?)
             ORDER BY valido_desde_utc DESC, id DESC
             LIMIT 2'
        );
        if (!$stmt) {
            return ['success' => false, 'status' => 'HISTORY_QUERY_FAILED'];
        }

        $stmt->bind_param('iss', $idDispositivo, $ocurridoAtUtc, $ocurridoAtUtc);
        if (!$stmt->execute()) {
            $stmt->close();
            return ['success' => false, 'status' => 'HISTORY_QUERY_FAILED'];
        }

        $result = $stmt->get_result();
        if (!$result) {
            $stmt->close();
            return ['success' => false, 'status' => 'HISTORY_QUERY_FAILED'];
        }

        $rows = [];
        while ($row = $result->fetch_assoc()) {
            $rows[] = $row;
        }
        $stmt->close();

        if (count($rows) === 0) {
            return ['success' => false, 'status' => 'HISTORY_NOT_FOUND'];
        }
        if (count($rows) !== 1) {
            return ['success' => false, 'status' => 'HISTORY_AMBIGUOUS'];
        }

        $idEstacion = (int)($rows[0]['id_estacion'] ?? 0);
        if ($idEstacion <= 0) {
            return ['success' => false, 'status' => 'INVALID_STATION'];
        }

        $stmtStation = $conexion->prepare('SELECT id FROM tb_estaciones WHERE id = ? LIMIT 1');
        if (!$stmtStation) {
            return ['success' => false, 'status' => 'STATION_QUERY_FAILED'];
        }
        $stmtStation->bind_param('i', $idEstacion);
        if (!$stmtStation->execute()) {
            $stmtStation->close();
            return ['success' => false, 'status' => 'STATION_QUERY_FAILED'];
        }
        $stationResult = $stmtStation->get_result();
        $stationExists = $stationResult && $stationResult->num_rows === 1;
        $stmtStation->close();

        if (!$stationExists) {
            return ['success' => false, 'status' => 'INVALID_STATION'];
        }

        return ['success' => true, 'status' => 'RESOLVED', 'id_estacion' => $idEstacion];
    }

    public function registrarAsignacionEstacion($conexion, int $idDispositivo, int $idEstacion, string $validoDesdeUtc, ?string $validoHastaUtc = null): array {
        $idDispositivo = (int)$idDispositivo;
        $idEstacion = (int)$idEstacion;
        $nowUtc = gmdate('Y-m-d H:i:s');

        // Cerrar asignaciones vigentes anteriores si las hay
        $stmtClose = $conexion->prepare('UPDATE op_rh_v2_dispositivo_estacion_historial SET valido_hasta_utc = ? WHERE id_dispositivo = ? AND (valido_hasta_utc IS NULL OR valido_hasta_utc > ?)');
        $stmtClose->bind_param('sis', $validoDesdeUtc, $idDispositivo, $validoDesdeUtc);
        $stmtClose->execute();
        $stmtClose->close();

        // Insertar nueva asignación
        $stmtIns = $conexion->prepare('INSERT INTO op_rh_v2_dispositivo_estacion_historial (id_dispositivo, id_estacion, valido_desde_utc, valido_hasta_utc, creado_at_utc) VALUES (?, ?, ?, ?, ?)');
        $stmtIns->bind_param('iisss', $idDispositivo, $idEstacion, $validoDesdeUtc, $validoHastaUtc, $nowUtc);
        
        if ($stmtIns->execute()) {
            $id = (int)$stmtIns->insert_id;
            $stmtIns->close();
            return ['success' => true, 'id' => $id];
        } else {
            $stmtIns->close();
            return ['success' => false, 'error' => 'Error al registrar historial de asignación de estación.'];
        }
    }

    public function obtenerGeneracionesYDispositivosRelevantes($conexion, int $idEstacion, string $fromUtc, string $toUtc): array {
        $from = $this->normalizarUtcNivel2($fromUtc);
        $to = $this->normalizarUtcNivel2($toUtc);
        if ($idEstacion <= 0 || $from === null || $to === null || $from > $to) {
            throw new RuntimeException('LEVEL2_GENERATION_SCOPE_INVALID');
        }

        // Assignment intervals are authoritative and half-open. Read only rows
        // intersecting the requested closed evidence window, then inspect all
        // assignments for those devices to detect cross-station ambiguity.
        $assignments = $this->level2Rows($conexion,
            'SELECT id, id_dispositivo, id_estacion, valido_desde_utc, valido_hasta_utc
             FROM op_rh_v2_dispositivo_estacion_historial
             WHERE id_estacion = ? AND valido_desde_utc <= ?
               AND (valido_hasta_utc IS NULL OR valido_hasta_utc > ?)
             ORDER BY id_dispositivo, valido_desde_utc, id',
            'iss', [$idEstacion, $to, $from]);

        $deviceIds = array_values(array_unique(array_map(static fn(array $row): int => (int)$row['id_dispositivo'], $assignments)));
        $scopeIssues = [];
        $generations = [];
        $transitions = [];
        $assignmentTransitions = [];
        if ($deviceIds === []) {
            return ['generation_interval_basis'=>'API_REGISTRY_OBSERVED_NOT_DEVICE_CAPTURE_BOUNDARY','generations'=>[], 'scope_issues'=>[], 'generation_transitions'=>[], 'assignment_transitions'=>[], 'scope_known'=>false];
        }
        foreach ($assignments as $row) {
            if ($this->normalizarUtcNivel2((string)($row['valido_desde_utc'] ?? '')) === null
                || ($row['valido_hasta_utc'] !== null && $this->normalizarUtcNivel2((string)$row['valido_hasta_utc']) === null)) {
                $scopeIssues[] = ['code'=>'ASSIGNMENT_INTERVAL_INVALID','id_dispositivo'=>(int)$row['id_dispositivo'],'assignment_id'=>(int)$row['id']];
            }
        }

        $placeholders = implode(',', array_fill(0, count($deviceIds), '?'));
        $types = str_repeat('i', count($deviceIds)).'ss';
        $allAssignments = $this->level2Rows($conexion,
            'SELECT id, id_dispositivo, id_estacion, valido_desde_utc, valido_hasta_utc
             FROM op_rh_v2_dispositivo_estacion_historial
             WHERE id_dispositivo IN ('.$placeholders.') AND valido_desde_utc <= ?
               AND (valido_hasta_utc IS NULL OR valido_hasta_utc > ?)
             ORDER BY id_dispositivo, valido_desde_utc, id',
            $types, array_merge($deviceIds, [$to, $from]));

        $assignmentsByDevice = [];
        foreach ($allAssignments as $row) {
            $row['id'] = (int)$row['id'];
            $row['id_dispositivo'] = (int)$row['id_dispositivo'];
            $row['id_estacion'] = (int)$row['id_estacion'];
            $assignmentsByDevice[$row['id_dispositivo']][] = $row;
        }
        foreach ($assignmentsByDevice as $rows) {
            // Consecutive assignment records are separate facts. Record exact
            // handoffs without interpreting them as formal device replacement.
            // A gap bracketed by assignments to this station leaves the station
            // responsibility interval ambiguous and cannot support VERIFIED.
            for ($i = 0; $i + 1 < count($rows); $i++) {
                $left = $rows[$i];
                $right = $rows[$i + 1];
                $leftEnd = $this->normalizarUtcNivel2((string)($left['valido_hasta_utc'] ?? ''));
                $rightStart = $this->normalizarUtcNivel2((string)($right['valido_desde_utc'] ?? ''));
                if ($leftEnd === null || $rightStart === null) continue;
                if ($leftEnd === $rightStart) {
                    $assignmentTransitions[] = [
                        'id_dispositivo'=>(int)$left['id_dispositivo'],
                        'from_assignment_id'=>(int)$left['id'],
                        'to_assignment_id'=>(int)$right['id'],
                        'from_station_id'=>(int)$left['id_estacion'],
                        'to_station_id'=>(int)$right['id_estacion'],
                        'at_utc'=>$leftEnd,
                        'classification'=>'ASSIGNMENT_HANDOFF_OBSERVED_NOT_DEVICE_REPLACEMENT'
                    ];
                }
                if ($leftEnd < $rightStart
                    && (int)$left['id_estacion'] === $idEstacion
                    && (int)$right['id_estacion'] === $idEstacion
                    && $leftEnd < $to && $rightStart > $from) {
                    $scopeIssues[] = [
                        'code'=>'ASSIGNMENT_HISTORY_GAP',
                        'id_dispositivo'=>(int)$left['id_dispositivo'],
                        'assignment_ids'=>[(int)$left['id'], (int)$right['id']],
                        'from_utc'=>max($from, $leftEnd),
                        'to_utc'=>min($to, $rightStart)
                    ];
                }
            }
            for ($i = 0; $i < count($rows); $i++) {
                $a = $this->level2Interval($rows[$i]['valido_desde_utc'], $rows[$i]['valido_hasta_utc'], $from, $to);
                if ($a === null) continue;
                for ($j = $i + 1; $j < count($rows); $j++) {
                    $b = $this->level2Interval($rows[$j]['valido_desde_utc'], $rows[$j]['valido_hasta_utc'], $from, $to);
                    if ($b === null) continue;
                    $overlapFrom = max($a['from_epoch'], $b['from_epoch']);
                    $overlapTo = min($a['to_epoch'], $b['to_epoch']);
                    if ($overlapFrom < $overlapTo) {
                        $scopeIssues[] = [
                            'code'=>'ASSIGNMENT_HISTORY_OVERLAP',
                            'id_dispositivo'=>(int)$rows[$i]['id_dispositivo'],
                            'assignment_ids'=>[(int)$rows[$i]['id'], (int)$rows[$j]['id']],
                            'from_utc'=>gmdate('Y-m-d H:i:s', $overlapFrom),
                            'to_utc'=>gmdate('Y-m-d H:i:s', $overlapTo)
                        ];
                    }
                }
            }
        }

        foreach ($deviceIds as $deviceId) {
            $deviceAssignments = array_values(array_filter($assignments, static fn(array $row): bool => (int)$row['id_dispositivo'] === $deviceId));
            $generationRows = $this->level2Rows($conexion,
                'SELECT id_dispositivo, device_generation, estado, registrado_at_utc, cerrado_at_utc
                 FROM op_rh_v2_dispositivo_generaciones WHERE id_dispositivo = ?
                 ORDER BY registrado_at_utc, device_generation',
                'i', [$deviceId]);
            $parsedGenerations = [];
            foreach ($generationRows as $row) {
                $registered = $this->normalizarUtcNivel2((string)($row['registrado_at_utc'] ?? ''));
                $closed = $row['cerrado_at_utc'] === null ? null : $this->normalizarUtcNivel2((string)$row['cerrado_at_utc']);
                $state = strtoupper((string)($row['estado'] ?? ''));
                if ($registered === null || ($row['cerrado_at_utc'] !== null && $closed === null)
                    || !in_array($state, ['ACTIVE','CLOSED'], true)
                    || ($state === 'ACTIVE' && $closed !== null)
                    || ($state === 'CLOSED' && $closed === null)
                    || ($closed !== null && $closed <= $registered)) {
                    $scopeIssues[] = ['code'=>'GENERATION_INTERVAL_INVALID','id_dispositivo'=>$deviceId,'device_generation'=>(string)$row['device_generation']];
                    continue;
                }
                $parsedGenerations[] = [
                    'id_dispositivo'=>$deviceId,
                    'device_generation'=>(string)$row['device_generation'],
                    'estado'=>$state,
                    'registrado_at_utc'=>$registered,
                    'cerrado_at_utc'=>$closed
                ];
            }

            // registrado_at_utc/cerrado_at_utc are server-observed registry
            // boundaries, not device-local capture timestamps. A successor
            // registered after this window may have been created offline
            // earlier; do not back-attribute it or claim the predecessor is
            // the complete set for the window.
            foreach ($parsedGenerations as $generation) {
                if ($generation['registrado_at_utc'] > $to) {
                    $scopeIssues[] = [
                        'code'=>'GENERATION_REGISTERED_AFTER_WINDOW_UNRESOLVED',
                        'id_dispositivo'=>$deviceId,
                        'device_generation'=>$generation['device_generation'],
                        'registered_at_utc'=>$generation['registrado_at_utc'],
                        'window_to_utc'=>$to
                    ];
                }
            }

            foreach ($deviceAssignments as $assignment) {
                $assignmentInterval = $this->level2Interval((string)$assignment['valido_desde_utc'], $assignment['valido_hasta_utc'] === null ? null : (string)$assignment['valido_hasta_utc'], $from, $to);
                if ($assignmentInterval === null) {
                    $scopeIssues[] = ['code'=>'ASSIGNMENT_INTERVAL_INVALID','id_dispositivo'=>$deviceId,'assignment_id'=>(int)$assignment['id']];
                    continue;
                }
                $assignmentFrom = $assignmentInterval['from_epoch'];
                $assignmentTo = $assignmentInterval['to_epoch'];
                $covered = [];
                foreach ($parsedGenerations as $generation) {
                    $genFrom = strtotime($generation['registrado_at_utc'].' UTC');
                    $genTo = $generation['cerrado_at_utc'] === null ? PHP_INT_MAX : strtotime($generation['cerrado_at_utc'].' UTC');
                    $effectiveFrom = max($assignmentFrom, $genFrom);
                    $effectiveTo = min($assignmentTo, $genTo);
                    $endpointOnly = $effectiveFrom === $effectiveTo && $effectiveFrom === strtotime($to.' UTC')
                        && ($assignment['valido_hasta_utc'] === null || (string)$assignment['valido_hasta_utc'] > $to)
                        && ($generation['cerrado_at_utc'] === null || $generation['cerrado_at_utc'] > $to);
                    if ($effectiveFrom > $effectiveTo || ($effectiveFrom === $effectiveTo && !$endpointOnly)) continue;
                    $covered[] = ['from'=>$effectiveFrom,'to'=>$effectiveTo,'generation'=>$generation];
                    $inclusiveEnd = $effectiveTo === strtotime($to.' UTC')
                        && ($assignment['valido_hasta_utc'] === null || (string)$assignment['valido_hasta_utc'] > $to)
                        && ($generation['cerrado_at_utc'] === null || $generation['cerrado_at_utc'] > $to);
                    $key = $deviceId.'|'.$generation['device_generation'];
                    if (!isset($generations[$key])) {
                        $generations[$key] = $generation + ['responsibility_intervals'=>[]];
                    }
                    $generations[$key]['responsibility_intervals'][] = [
                        'assignment_id'=>(int)$assignment['id'],
                        'station_id'=>(int)$assignment['id_estacion'],
                        'from_utc'=>gmdate('Y-m-d H:i:s', $effectiveFrom),
                        'to_utc'=>gmdate('Y-m-d H:i:s', $effectiveTo),
                        'to_inclusive'=>$inclusiveEnd
                    ];
                }
                usort($covered, static fn(array $a,array $b): int => [$a['from'],$a['to'],$a['generation']['device_generation']] <=> [$b['from'],$b['to'],$b['generation']['device_generation']]);
                $cursor = $assignmentFrom;
                $previousGeneration = null;
                foreach ($covered as $entry) {
                    if ($entry['from'] > $cursor) {
                        $scopeIssues[] = ['code'=>'GENERATION_SCOPE_GAP','id_dispositivo'=>$deviceId,'assignment_id'=>(int)$assignment['id'],'from_utc'=>gmdate('Y-m-d H:i:s',$cursor),'to_utc'=>gmdate('Y-m-d H:i:s',$entry['from'])];
                    }
                    if ($entry['from'] < $cursor) {
                        $scopeIssues[] = ['code'=>'GENERATION_INTERVAL_OVERLAP','id_dispositivo'=>$deviceId,'assignment_id'=>(int)$assignment['id'],'from_utc'=>gmdate('Y-m-d H:i:s',$entry['from']),'to_utc'=>gmdate('Y-m-d H:i:s',min($cursor,$entry['to']))];
                    }
                    if ($previousGeneration !== null && $entry['from'] === $cursor
                        && $previousGeneration['device_generation'] !== $entry['generation']['device_generation']) {
                        $transitionAt = gmdate('Y-m-d H:i:s', $cursor);
                        $transitions[] = [
                            'id_dispositivo'=>$deviceId,
                            'from_generation'=>$previousGeneration['device_generation'],
                            'to_generation'=>$entry['generation']['device_generation'],
                            'at_utc'=>$transitionAt,
                            'reset_boundary'=>'UNRESOLVED'
                        ];
                        // Contract §5.4 invalidates a Level 2 frontier that
                        // crosses a durable queue reset. Registry timestamps
                        // establish only API-observed boundaries; they do not
                        // prove local capture continuity or §9.4 replacement.
                        if ($transitionAt > $from && $transitionAt < $to) {
                            $scopeIssues[] = [
                                'code'=>'GENERATION_RESET_BOUNDARY_UNRESOLVED',
                                'id_dispositivo'=>$deviceId,
                                'from_generation'=>$previousGeneration['device_generation'],
                                'to_generation'=>$entry['generation']['device_generation'],
                                'at_utc'=>$transitionAt
                            ];
                        }
                    }
                    if ($entry['to'] > $cursor) {
                        $cursor = $entry['to'];
                        $previousGeneration = $entry['generation'];
                    }
                }
                if ($cursor < $assignmentTo) {
                    $scopeIssues[] = ['code'=>'GENERATION_SCOPE_GAP','id_dispositivo'=>$deviceId,'assignment_id'=>(int)$assignment['id'],'from_utc'=>gmdate('Y-m-d H:i:s',$cursor),'to_utc'=>gmdate('Y-m-d H:i:s',$assignmentTo)];
                }
                if ($covered === []) {
                    $scopeIssues[] = ['code'=>'GENERATION_SCOPE_UNKNOWN','id_dispositivo'=>$deviceId,'assignment_id'=>(int)$assignment['id'],'from_utc'=>gmdate('Y-m-d H:i:s',$assignmentFrom),'to_utc'=>gmdate('Y-m-d H:i:s',$assignmentTo)];
                }
            }
        }

        foreach ($generations as &$generation) {
            usort($generation['responsibility_intervals'], static fn(array $a,array $b): int => [$a['from_utc'],$a['to_utc'],$a['assignment_id']] <=> [$b['from_utc'],$b['to_utc'],$b['assignment_id']]);
        }
        unset($generation);
        // A generation boundary can coincide with two adjacent assignment
        // rows. Compare the clipped responsibility intervals as a whole: the
        // per-assignment loop cannot see the predecessor in that case.
        $intervalsByDevice = [];
        foreach ($generations as $generation) {
            foreach ($generation['responsibility_intervals'] as $interval) {
                $intervalsByDevice[$generation['id_dispositivo']][] = $interval + ['device_generation'=>$generation['device_generation']];
            }
        }
        foreach ($intervalsByDevice as $deviceId => $intervals) {
            usort($intervals, static fn(array $a, array $b): int => [$a['from_utc'],$a['to_utc'],$a['assignment_id']] <=> [$b['from_utc'],$b['to_utc'],$b['assignment_id']]);
            for ($i = 1; $i < count($intervals); $i++) {
                $left = $intervals[$i-1]; $right = $intervals[$i];
                $at = $right['from_utc'];
                if ($left['assignment_id'] === $right['assignment_id'] || $left['to_utc'] !== $at
                    || $left['device_generation'] === $right['device_generation'] || $at <= $from || $at >= $to) continue;
                $transitions[] = ['id_dispositivo'=>$deviceId,'from_generation'=>$left['device_generation'],'to_generation'=>$right['device_generation'],'at_utc'=>$at,'reset_boundary'=>'UNRESOLVED'];
                $scopeIssues[] = ['code'=>'GENERATION_RESET_BOUNDARY_UNRESOLVED','id_dispositivo'=>$deviceId,'from_generation'=>$left['device_generation'],'to_generation'=>$right['device_generation'],'at_utc'=>$at];
            }
        }
        $generations = array_values($generations);
        usort($generations, static fn(array $a,array $b): int => [$a['id_dispositivo'],$a['device_generation']] <=> [$b['id_dispositivo'],$b['device_generation']]);
        $scopeIssues = $this->uniqueSortedLevel2Records($scopeIssues);
        $transitions = $this->uniqueSortedLevel2Records($transitions);
        $assignmentTransitions = $this->uniqueSortedLevel2Records($assignmentTransitions);
        return ['generation_interval_basis'=>'API_REGISTRY_OBSERVED_NOT_DEVICE_CAPTURE_BOUNDARY','generations'=>$generations,'scope_issues'=>$scopeIssues,'generation_transitions'=>$transitions,'assignment_transitions'=>$assignmentTransitions,'scope_known'=>$scopeIssues === []];
    }

    private function normalizarUtcNivel2(string $value): ?string {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();
        if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) || $date->format('Y-m-d H:i:s') !== $value) return null;
        return $value;
    }

    /** Return clipped half-open assignment interval epochs, bounded by the closed query window. */
    private function level2Interval(string $start, ?string $end, string $from, string $to): ?array {
        $startUtc = $this->normalizarUtcNivel2($start);
        $endUtc = $end === null ? null : $this->normalizarUtcNivel2($end);
        if ($startUtc === null || ($end !== null && $endUtc === null) || ($endUtc !== null && $endUtc <= $startUtc)) return null;
        $fromEpoch = strtotime($from.' UTC');
        $toEpoch = strtotime($to.' UTC');
        $startEpoch = max($fromEpoch, strtotime($startUtc.' UTC'));
        $endEpoch = min($toEpoch, $endUtc === null ? PHP_INT_MAX : strtotime($endUtc.' UTC'));
        $endpointOnly = $startEpoch === $endEpoch && $startEpoch === $toEpoch
            && ($endUtc === null || $endUtc > $to);
        if ($startEpoch > $endEpoch || ($startEpoch === $endEpoch && !$endpointOnly)) return null;
        return ['from_epoch'=>$startEpoch,'to_epoch'=>$endEpoch];
    }

    private function level2Rows($conexion, string $sql, string $types, array $values): array {
        $stmt = $conexion->prepare($sql);
        if (!$stmt) throw new RuntimeException('LEVEL2_GENERATION_SCOPE_QUERY_FAILED');
        if ($types !== '') {
            $params = [$types];
            foreach ($values as $index => &$value) $params[] = &$value;
            unset($value);
            if (!call_user_func_array([$stmt, 'bind_param'], $params)) {
                $stmt->close();
                throw new RuntimeException('LEVEL2_GENERATION_SCOPE_QUERY_FAILED');
            }
        }
        if (!$stmt->execute()) {
            $stmt->close();
            throw new RuntimeException('LEVEL2_GENERATION_SCOPE_QUERY_FAILED');
        }
        $result = $stmt->get_result();
        if (!$result) {
            $stmt->close();
            throw new RuntimeException('LEVEL2_GENERATION_SCOPE_QUERY_FAILED');
        }
        $rows = [];
        while ($row = $result->fetch_assoc()) $rows[] = $row;
        $stmt->close();
        return $rows;
    }

    private function uniqueSortedLevel2Records(array $rows): array {
        $byJson = [];
        foreach ($rows as $row) {
            if (isset($row['assignment_ids'])) sort($row['assignment_ids'], SORT_NUMERIC);
            ksort($row, SORT_STRING);
            $json = json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $byJson[$json] = $row;
        }
        ksort($byJson, SORT_STRING);
        return array_values($byJson);
    }

    // 3. Ingesta y Validación de Secuencia Nivel 2
    public function procesarSecuenciaNivel2($conexion, int $idRawPunch, int $idDispositivo, string $deviceGeneration, int $deviceSequence): array {
        // Verificar que la generación esté registrada para el dispositivo
        if (!$this->validarGeneracionDispositivo($conexion, $idDispositivo, $deviceGeneration)) {
            return ['success' => false, 'code' => 400, 'status' => 'INVALID_GENERATION', 'error' => 'La generación enviada no está registrada para este dispositivo.'];
        }

        // Verificar si el evento raw ya tiene metadatos Nivel 2 vinculados
        $stmtRawCheck = $conexion->prepare('SELECT id_dispositivo, device_generation, device_sequence, es_governado_nivel2 FROM op_rh_v2_marcaciones_nivel2_metadata WHERE id_raw_punch = ? LIMIT 1');
        $stmtRawCheck->bind_param('i', $idRawPunch);
        $stmtRawCheck->execute();
        $existingRaw = $stmtRawCheck->get_result()->fetch_assoc();
        $stmtRawCheck->close();

        if ($existingRaw) {
            if ((int)$existingRaw['id_dispositivo'] === $idDispositivo && $existingRaw['device_generation'] === $deviceGeneration && (int)$existingRaw['device_sequence'] === $deviceSequence && (int)$existingRaw['es_governado_nivel2'] === 1) {
                return ['success' => true, 'code' => 200, 'status' => 'DUPLICATE_SEQUENCE_SAME_EVENT'];
            } else {
                return ['success' => false, 'code' => 409, 'status' => 'SEQUENCE_MISMATCH', 'error' => 'El evento ya tiene metadatos Nivel 2 vinculados con diferente secuencia o generación.'];
            }
        }

        // Verificar si la secuencia ya fue usada para esta generación
        $stmtSeqCheck = $conexion->prepare('SELECT id_raw_punch, es_governado_nivel2 FROM op_rh_v2_marcaciones_nivel2_metadata WHERE id_dispositivo = ? AND device_generation = ? AND device_sequence = ? LIMIT 1');
        $stmtSeqCheck->bind_param('isi', $idDispositivo, $deviceGeneration, $deviceSequence);
        $stmtSeqCheck->execute();
        $existingSeq = $stmtSeqCheck->get_result()->fetch_assoc();
        $stmtSeqCheck->close();

        if ($existingSeq) {
            if ((int)$existingSeq['id_raw_punch'] === $idRawPunch && (int)$existingSeq['es_governado_nivel2'] === 1) {
                return ['success' => true, 'code' => 200, 'status' => 'DUPLICATE_SEQUENCE_SAME_EVENT'];
            } else {
                return ['success' => false, 'code' => 409, 'status' => 'SEQUENCE_COLLISION', 'error' => 'La secuencia ya fue asignada a otro evento diferente dentro de la misma generación.'];
            }
        }

        // Insertar metadatos Nivel 2 en la tabla sidecar
        $nowUtc = gmdate('Y-m-d H:i:s');
        $stmtIns = $conexion->prepare('INSERT INTO op_rh_v2_marcaciones_nivel2_metadata (id_raw_punch, id_dispositivo, device_generation, device_sequence, es_governado_nivel2, creado_at_utc) VALUES (?, ?, ?, ?, 1, ?)');
        $stmtIns->bind_param('iisis', $idRawPunch, $idDispositivo, $deviceGeneration, $deviceSequence, $nowUtc);
        
        $insertErrorCode = 0;
        try {
            $inserted = $stmtIns->execute();
            $insertErrorCode = (int)$stmtIns->errno;
        } catch (Throwable $exception) {
            $inserted = false;
            $insertErrorCode = (int)$stmtIns->errno;
            if ($insertErrorCode === 0) {
                $insertErrorCode = (int)$exception->getCode();
            }
        }

        if ($inserted) {
            $stmtIns->close();
            return ['success' => true, 'code' => 201, 'status' => 'LEVEL2_METADATA_BOUND'];
        }

        $stmtIns->close();
        if ($insertErrorCode === 1062) {
            $duplicateResult = $this->resolverDuplicadoSidecar($conexion, $idRawPunch, $idDispositivo, $deviceGeneration, $deviceSequence);
            if ($duplicateResult !== null) {
                return $duplicateResult;
            }
        }

        return ['success' => false, 'code' => 500, 'status' => 'INTERNAL_ERROR', 'error' => 'Error al registrar metadatos Nivel 2.'];
    }

    private function resolverDuplicadoSidecar($conexion, int $idRawPunch, int $idDispositivo, string $deviceGeneration, int $deviceSequence): ?array {
        $stmtRaw = $conexion->prepare('SELECT id_dispositivo, device_generation, device_sequence, es_governado_nivel2 FROM op_rh_v2_marcaciones_nivel2_metadata WHERE id_raw_punch = ? LIMIT 1');
        $stmtRaw->bind_param('i', $idRawPunch);
        $stmtRaw->execute();
        $existingRaw = $stmtRaw->get_result()->fetch_assoc();
        $stmtRaw->close();

        if ($existingRaw) {
            if ((int)$existingRaw['id_dispositivo'] === $idDispositivo && $existingRaw['device_generation'] === $deviceGeneration && (int)$existingRaw['device_sequence'] === $deviceSequence && (int)$existingRaw['es_governado_nivel2'] === 1) {
                return ['success' => true, 'code' => 200, 'status' => 'DUPLICATE_SEQUENCE_SAME_EVENT'];
            }
            return ['success' => false, 'code' => 409, 'status' => 'SEQUENCE_MISMATCH', 'error' => 'El evento ya tiene metadatos Nivel 2 vinculados con diferente secuencia o generación.'];
        }

        $stmtSequence = $conexion->prepare('SELECT id_raw_punch, es_governado_nivel2 FROM op_rh_v2_marcaciones_nivel2_metadata WHERE id_dispositivo = ? AND device_generation = ? AND device_sequence = ? LIMIT 1');
        $stmtSequence->bind_param('isi', $idDispositivo, $deviceGeneration, $deviceSequence);
        $stmtSequence->execute();
        $existingSequence = $stmtSequence->get_result()->fetch_assoc();
        $stmtSequence->close();

        if ($existingSequence) {
            if ((int)$existingSequence['id_raw_punch'] === $idRawPunch && (int)$existingSequence['es_governado_nivel2'] === 1) {
                return ['success' => true, 'code' => 200, 'status' => 'DUPLICATE_SEQUENCE_SAME_EVENT'];
            }
            return ['success' => false, 'code' => 409, 'status' => 'SEQUENCE_COLLISION', 'error' => 'La secuencia ya fue asignada a otro evento diferente dentro de la misma generación.'];
        }

        return null;
    }

    // 4. Cálculo de Accepted-Through y Detección de Gaps de Secuencia
    public function calcularAcceptedThrough($conexion, int $idDispositivo, string $deviceGeneration): int {
        $stmt = $conexion->prepare('SELECT device_sequence FROM op_rh_v2_marcaciones_nivel2_metadata WHERE id_dispositivo = ? AND device_generation = ? AND es_governado_nivel2 = 1 ORDER BY device_sequence ASC');
        $stmt->bind_param('is', $idDispositivo, $deviceGeneration);
        $stmt->execute();
        $res = $stmt->get_result();

        $expected = 1;
        $acceptedThrough = 0;

        while ($row = $res->fetch_assoc()) {
            $seq = (int)$row['device_sequence'];
            if ($seq === $expected) {
                $acceptedThrough = $seq;
                $expected++;
            } else if ($seq > $expected) {
                // Gap detectado, la contigüidad se detiene
                break;
            }
        }
        $stmt->close();
        return $acceptedThrough;
    }

    /** Evaluate immutable telemetry in sequence order, including late arrivals. */
    private function captureFrontierEvidence($db, int $deviceId, string $generation, string $windowEnd, int $acceptedThrough, int $maxDrift): array {
        $stmt = $db->prepare('SELECT id, telemetry_sequence, observado_at_utc, server_received_at_utc, clock_status, payload_json FROM op_rh_v2_dispositivo_telemetria WHERE id_dispositivo = ? AND device_generation = ? ORDER BY telemetry_sequence');
        if (!$stmt) throw new RuntimeException('LEVEL2_FRONTIER_QUERY_FAILED');
        $stmt->bind_param('is', $deviceId, $generation);
        $stmt->execute();
        $rows = $stmt->get_result();
        $last = null;
        $selected = null;
        $conflict = false;
        while ($row = $rows->fetch_assoc()) {
            $payload = json_decode((string)$row['payload_json'], true);
            if (!is_array($payload) || !array_key_exists('captured_through_sequence', $payload)) continue;
            $value = $payload['captured_through_sequence'];
            if (!is_int($value) || $value < 0 || ($last !== null && $value < $last)) {
                $conflict = true;
                continue;
            }
            $last = $value;
            $observed = strtotime((string)$row['observado_at_utc'].' UTC');
            $received = strtotime((string)$row['server_received_at_utc'].' UTC');
            if ($observed !== false && $received !== false && $observed >= strtotime($windowEnd.' UTC')
                && $observed <= $received && $received <= time() && $received - $observed <= $maxDrift
                && strtoupper(trim((string)$row['clock_status'])) === 'SYNCED') {
                $selected = ['telemetry_id' => (int)$row['id'], 'telemetry_sequence' => (int)$row['telemetry_sequence'],
                    'observed_at_utc' => $row['observado_at_utc'], 'received_at_utc' => $row['server_received_at_utc'],
                    'captured_through_sequence' => $value, 'delivery_evidence' => $payload['delivery_evidence'] ?? null];
            }
        }
        $stmt->close();
        $status = $conflict || $selected === null ? 'UNKNOWN' : ($acceptedThrough < $selected['captured_through_sequence'] ? 'INCOMPLETE' : 'VERIFIED');
        if ($status === 'VERIFIED') {
            $boundary = $selected['captured_through_sequence'];
            $events = $db->prepare('SELECT m.source_timestamp_raw, m.effective_timezone, m.ocurrido_at_utc FROM op_rh_v2_marcaciones_nivel2_metadata l JOIN op_rh_v2_marcaciones_crudas m ON m.id=l.id_raw_punch WHERE l.id_dispositivo=? AND l.device_generation=? AND l.es_governado_nivel2=1 AND l.device_sequence>?');
            if (!$events) throw new RuntimeException('LEVEL2_FRONTIER_EVENTS_QUERY_FAILED');
            $events->bind_param('isi', $deviceId, $generation, $boundary);
            $events->execute();
            $result = $events->get_result();
            while ($event = $result->fetch_assoc()) {
                try {
                    $zone = trim((string)$event['effective_timezone']);
                    $raw = trim((string)$event['source_timestamp_raw']);
                    if ($zone === '' || $raw === '') throw new RuntimeException('INVALID_SOURCE_TIME');
                    $projected = (new DateTimeImmutable($raw, new DateTimeZone($zone)))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
                    if ($projected !== $event['ocurrido_at_utc'] || $projected <= $windowEnd) $status = 'UNKNOWN';
                } catch (Throwable $e) {
                    $status = 'UNKNOWN';
                }
            }
            $events->close();
        }
        $auditEvidence = 'UNAVAILABLE';
        try {
            $audit = $db->prepare("SELECT payload_json FROM op_rh_v2_marcaciones_intentos_auditoria WHERE id_dispositivo=? AND rejection_reason='SEQUENCE_COLLISION' ORDER BY id");
            $audit->bind_param('i', $deviceId);
            $audit->execute();
            $auditRows = $audit->get_result();
            $conflictCount = 0;
            while ($row = $auditRows->fetch_assoc()) {
                $data = json_decode((string)$row['payload_json'], true);
                if (!is_array($data) || !isset($data['device_generation'], $data['device_sequence']) || !is_int($data['device_sequence'])) {
                    $conflictCount++;
                } elseif ($data['device_generation'] === $generation) {
                    $outside = false;
                    try {
                        $raw = $data['source_timestamp'] ?? null;
                        $acceptedUuid = $data['accepted_event_uuid'] ?? null;
                        if (!is_string($raw) || !preg_match('/(?:Z|[+-]\\d{2}:\\d{2})$/D', $raw) || !is_string($acceptedUuid)) throw new RuntimeException('UNVERIFIED_CONFLICT_TIME');
                        $incomingUtc = (new DateTimeImmutable($raw))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
                        $q = $db->prepare('SELECT m.source_timestamp_raw,m.effective_timezone,m.ocurrido_at_utc FROM op_rh_v2_marcaciones_nivel2_metadata l JOIN op_rh_v2_marcaciones_crudas m ON m.id=l.id_raw_punch WHERE l.id_dispositivo=? AND l.device_generation=? AND l.device_sequence=? AND m.event_uuid=? LIMIT 1');
                        $sequence = $data['device_sequence'];
                        $q->bind_param('isis',$deviceId,$generation,$sequence,$acceptedUuid); $q->execute(); $accepted=$q->get_result()->fetch_assoc(); $q->close();
                        if (!$accepted || empty($accepted['effective_timezone']) || empty($accepted['source_timestamp_raw'])) throw new RuntimeException('UNVERIFIED_ACCEPTED_TIME');
                        $acceptedUtc=(new DateTimeImmutable($accepted['source_timestamp_raw'],new DateTimeZone($accepted['effective_timezone'])))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
                        $outside=$acceptedUtc === $accepted['ocurrido_at_utc'] && $acceptedUtc > $windowEnd && $incomingUtc > $windowEnd;
                    } catch (Throwable $e) { $outside=false; }
                    if (!$outside) $conflictCount++;
                }
            }
            $audit->close();
            $auditEvidence = $conflictCount > 0 ? 'CONFLICT_PRESENT' : 'NO_RECORDED_CONFLICT';
        } catch (Throwable $e) {
            $auditEvidence = 'UNAVAILABLE';
        }
        if ($selected !== null) {
            $proof = $selected['delivery_evidence'];
            $boundary = $selected['captured_through_sequence'];
            $entriesValid = true;
            $seen = [];
            $seenUuids = [];
            $acked = is_array($proof) ? ($proof['acked_through_sequence'] ?? null) : null;
            $entries = is_array($proof) ? ($proof['unresolved'] ?? null) : null;
            if (is_array($entries) && array_is_list($entries) && count($entries) <= 256 && is_int($acked)) {
                foreach ($entries as $entry) {
                    if (!is_array($entry) || array_is_list($entry) || count($entry) !== 4
                        || !is_int($entry['device_sequence'] ?? null) || $entry['device_sequence'] < 1 || $entry['device_sequence'] > $boundary
                        || !is_string($entry['event_uuid'] ?? null) || trim($entry['event_uuid']) !== $entry['event_uuid']
                        || $entry['event_uuid'] === '' || mb_strlen($entry['event_uuid'], 'UTF-8') > 64
                        || !in_array($entry['state'] ?? null, ['PENDING','REJECTED','CONFLICT'], true) || ($entry['ack'] ?? null) !== 'NONE'
                        || ($entry['device_sequence'] <= $acked && $entry['state'] !== 'CONFLICT')) {
                        $entriesValid = false; break;
                    }
                    $key = $entry['device_sequence'].'|'.$entry['event_uuid'];
                    if (isset($seen[$key]) || isset($seenUuids[$entry['event_uuid']])) { $entriesValid = false; break; }
                    $seen[$key] = true;
                    $seenUuids[$entry['event_uuid']] = true;
                    if ($entry['device_sequence'] <= $acked) {
                        $q = $db->prepare('SELECT m.event_uuid FROM op_rh_v2_marcaciones_nivel2_metadata l JOIN op_rh_v2_marcaciones_crudas m ON m.id=l.id_raw_punch WHERE l.id_dispositivo=? AND l.device_generation=? AND l.device_sequence=? LIMIT 1');
                        $sequence = $entry['device_sequence'];
                        $q->bind_param('isi', $deviceId, $generation, $sequence); $q->execute();
                        $accepted = $q->get_result()->fetch_assoc(); $q->close();
                        if (!$accepted || $accepted['event_uuid'] === $entry['event_uuid']) { $entriesValid = false; break; }
                    }
                }
            } else $entriesValid = false;
            if (!is_array($proof) || array_is_list($proof) || count($proof) !== 4
                || ($proof['version'] ?? null) !== 1 || !is_int($acked) || $acked < 0 || $acked > $boundary
                || !is_string($proof['accepted_manifest_sha256'] ?? null)
                || !preg_match('/\\A[0-9a-f]{64}\\z/D', $proof['accepted_manifest_sha256'])
                || !isset($proof['unresolved']) || !is_array($proof['unresolved']) || !array_is_list($proof['unresolved'])
                || count($proof['unresolved']) > 256 || !$entriesValid || $auditEvidence !== 'NO_RECORDED_CONFLICT') {
                $status = 'UNKNOWN';
            } elseif ($proof['unresolved'] !== []) {
                $status = 'INCOMPLETE';
            } elseif ($acked !== $boundary) {
                $status = 'UNKNOWN';
            } elseif ($status === 'VERIFIED') {
                $manifest = hash_init('sha256');
                $q = $db->prepare('SELECT l.device_sequence, m.event_uuid FROM op_rh_v2_marcaciones_nivel2_metadata l JOIN op_rh_v2_marcaciones_crudas m ON m.id=l.id_raw_punch WHERE l.id_dispositivo=? AND l.device_generation=? AND l.es_governado_nivel2=1 AND l.device_sequence<=? ORDER BY l.device_sequence');
                if (!$q) throw new RuntimeException('LEVEL2_FRONTIER_MANIFEST_QUERY_FAILED');
                $q->bind_param('isi', $deviceId, $generation, $boundary);
                $q->execute(); $result = $q->get_result(); $expected = 1;
                while ($event = $result->fetch_assoc()) {
                    if ((int)$event['device_sequence'] !== $expected) { $status = 'INCOMPLETE'; break; }
                    hash_update($manifest, $expected.':'.$event['event_uuid']."\n");
                    $expected++;
                }
                $q->close();
                if ($expected !== $boundary + 1 || !hash_equals($proof['accepted_manifest_sha256'], hash_final($manifest))) $status = 'UNKNOWN';
            }
        }
        return ['device_id' => $deviceId, 'device_generation' => $generation, 'accepted_through_sequence' => $acceptedThrough,
            'frontier' => $selected, 'monotonicity_conflict' => $conflict, 'status' => $status,
            'conflict_evidence' => $auditEvidence];
    }

    // 5. Ingesta y Consulta de Telemetría Operativa
    private function normalizarPayloadTelemetria(array $payload): array {
        $normalizar = static function ($value) use (&$normalizar) {
            if (!is_array($value)) {
                return $value;
            }

            foreach ($value as $key => $nestedValue) {
                $value[$key] = $normalizar($nestedValue);
            }

            if (!array_is_list($value)) {
                ksort($value, SORT_STRING);
            }
            return $value;
        };

        return $normalizar($payload);
    }

    public function registrarTelemetria($conexion, int $idDispositivo, string $deviceGeneration, int $telemetrySequence, string $observationRaw, ?int $batteryLevel, ?string $networkStatus, ?string $clockStatus, array $payloadJson, ?string $serverReceivedAtUtc = null): array {
        if (array_key_exists('captured_through_sequence', $payloadJson)
            && (!is_int($payloadJson['captured_through_sequence']) || $payloadJson['captured_through_sequence'] < 0)) {
            return ['success' => false, 'code' => 400, 'status' => 'BAD_REQUEST', 'error' => 'La frontera de captura debe ser un entero no negativo.'];
        }
        if ($telemetrySequence < 1 || trim($observationRaw) === '') {
            return ['success' => false, 'code' => 400, 'status' => 'BAD_REQUEST', 'error' => 'La secuencia de telemetría debe iniciar en 1 y observation_timestamp es obligatorio.'];
        }

        if (!$this->validarGeneracionDispositivo($conexion, $idDispositivo, $deviceGeneration)) {
            return ['success' => false, 'code' => 400, 'status' => 'INVALID_GENERATION', 'error' => 'Generación no registrada para el dispositivo.'];
        }

        $serverReceivedAt = !empty($serverReceivedAtUtc) ? $serverReceivedAtUtc : gmdate('Y-m-d H:i:s');
        $observadoAtUtc = null;
        try {
            $dt = new DateTime($observationRaw, new DateTimeZone('UTC'));
            $observadoAtUtc = $dt->format('Y-m-d H:i:s');
        } catch (Exception $e) {
            $observadoAtUtc = null;
        }

        $payloadStr = json_encode($payloadJson, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $findExisting = function () use ($conexion, $idDispositivo, $deviceGeneration, $telemetrySequence): ?array {
            $stmtExisting = $conexion->prepare('SELECT id, observation_timestamp_raw, battery_level, network_status, clock_status, payload_json FROM op_rh_v2_dispositivo_telemetria WHERE id_dispositivo = ? AND device_generation = ? AND telemetry_sequence = ? LIMIT 1');
            if (!$stmtExisting) {
                return null;
            }
            $stmtExisting->bind_param('isi', $idDispositivo, $deviceGeneration, $telemetrySequence);
            if (!$stmtExisting->execute()) {
                $stmtExisting->close();
                return null;
            }
            $existing = $stmtExisting->get_result()->fetch_assoc() ?: null;
            $stmtExisting->close();
            return $existing;
        };

        $resolveDuplicate = function (array $existing) use ($observationRaw, $batteryLevel, $networkStatus, $clockStatus, $payloadJson): array {
            $storedPayload = json_decode((string)($existing['payload_json'] ?? ''), true);
            $samePayload = is_array($storedPayload)
                && $this->normalizarPayloadTelemetria($storedPayload) === $this->normalizarPayloadTelemetria($payloadJson);
            $sameObservation = (string)$existing['observation_timestamp_raw'] === $observationRaw;
            $sameBattery = ($existing['battery_level'] === null ? null : (int)$existing['battery_level']) === $batteryLevel;
            $sameNetwork = $existing['network_status'] === $networkStatus;
            $sameClock = $existing['clock_status'] === $clockStatus;

            if ($sameObservation && $sameBattery && $sameNetwork && $sameClock && $samePayload) {
                return ['success' => true, 'code' => 200, 'status' => 'ALREADY_RECEIVED', 'id' => (int)$existing['id']];
            }
            return ['success' => false, 'code' => 409, 'status' => 'SEQUENCE_COLLISION', 'error' => 'La secuencia de telemetría ya fue usada por una observación diferente.'];
        };

        $existing = $findExisting();
        if ($existing !== null) {
            return $resolveDuplicate($existing);
        }

        $stmt = $conexion->prepare('INSERT INTO op_rh_v2_dispositivo_telemetria (id_dispositivo, device_generation, telemetry_sequence, observation_timestamp_raw, observado_at_utc, server_received_at_utc, battery_level, network_status, clock_status, payload_json) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $stmt->bind_param('isisssisss', $idDispositivo, $deviceGeneration, $telemetrySequence, $observationRaw, $observadoAtUtc, $serverReceivedAt, $batteryLevel, $networkStatus, $clockStatus, $payloadStr);

        try {
            $inserted = $stmt->execute();
            $insertErrorCode = (int)$stmt->errno;
        } catch (Throwable $exception) {
            $inserted = false;
            $insertErrorCode = (int)$stmt->errno;
            if ($insertErrorCode === 0) {
                $insertErrorCode = (int)$exception->getCode();
            }
        }

        if ($inserted) {
            $id = (int)$stmt->insert_id;
            $stmt->close();
            return ['success' => true, 'code' => 201, 'status' => 'TELEMETRY_RECORDED', 'id' => $id];
        }

        $stmt->close();
        if ($insertErrorCode === 1062) {
            $existingAfterCollision = $findExisting();
            if ($existingAfterCollision !== null) {
                return $resolveDuplicate($existingAfterCollision);
            }
        }
        return ['success' => false, 'code' => 500, 'status' => 'INTERNAL_ERROR', 'error' => 'Error al registrar telemetría.'];
    }

    // 6. Evaluación de Ventana Nivel 2 y Generación de Manifiesto
    public function evaluarVentanaNivel2($conexion, int $idEstacion, string $fromUtc, string $toUtc, string $coveragePolicyRef = 'POLICY_V1.0_DEFAULT'): array {
        $utc = new DateTimeZone('UTC');
        try {
            $dtFrom = new DateTime($fromUtc, $utc);
            $dtFrom->setTimezone($utc);
            $fromUtc = $dtFrom->format('Y-m-d H:i:s');
            $dtTo = new DateTime($toUtc, $utc);
            $dtTo->setTimezone($utc);
            $toUtc = $dtTo->format('Y-m-d H:i:s');
        } catch (Throwable $e) {
            return [
                'window_level2_status' => 'UNKNOWN',
                'delivery_completeness' => 'UNKNOWN',
                'operational_coverage' => 'UNKNOWN',
                'time_window_attribution' => 'UNKNOWN',
                'has_zero_governed_events' => false,
                'reason' => 'VENTANA_UTC_INVALIDA'
            ];
        }

        if ($dtFrom > $dtTo) {
            return [
                'window_level2_status' => 'UNKNOWN',
                'delivery_completeness' => 'UNKNOWN',
                'operational_coverage' => 'UNKNOWN',
                'time_window_attribution' => 'UNKNOWN',
                'has_zero_governed_events' => false,
                'reason' => 'VENTANA_UTC_INVALIDA'
            ];
        }

        // A future interval has not closed yet and cannot be credited from past heartbeats.
        if ($dtTo > new DateTime('now', $utc)) {
            return [
                'window_level2_status' => 'UNKNOWN',
                'delivery_completeness' => 'UNKNOWN',
                'operational_coverage' => 'UNKNOWN',
                'time_window_attribution' => 'UNKNOWN',
                'has_zero_governed_events' => false,
                'reason' => 'VENTANA_AUN_ABIERTA'
            ];
        }

        // A. Consultar Política de Cobertura
        $stmtPol = $conexion->prepare('SELECT max_heartbeat_gap_seconds, max_clock_drift_seconds, require_telemetry_continuity FROM op_rh_v2_coverage_policies WHERE coverage_policy_ref = ? AND es_activo = 1 LIMIT 1');
        $stmtPol->bind_param('s', $coveragePolicyRef);
        $stmtPol->execute();
        $policy = $stmtPol->get_result()->fetch_assoc();
        $stmtPol->close();

        if (!$policy) {
            return [
                'window_level2_status' => 'UNKNOWN',
                'delivery_completeness' => 'UNKNOWN',
                'operational_coverage' => 'UNKNOWN',
                'time_window_attribution' => 'UNKNOWN',
                'has_zero_governed_events' => false,
                'reason' => 'POLITICA_DE_COBERTURA_NO_ENCONTRADA'
            ];
        }

        $policySnapshot = [
            'max_heartbeat_gap_seconds' => (int)$policy['max_heartbeat_gap_seconds'],
            'max_clock_drift_seconds' => (int)$policy['max_clock_drift_seconds'],
            'require_telemetry_continuity' => (int)$policy['require_telemetry_continuity']
        ];

        // A policy reference is an immutable version identity. Once the service
        // has recorded its parameters in evidence, changing any parameter under
        // the same reference is rejected; operators must select a new reference.
        $stmtPolicyHistory = $conexion->prepare("SELECT 1
            FROM op_rh_v2_level2_window_evaluations
            WHERE coverage_policy_ref = ?
              AND JSON_VALID(canonical_evidence_json) = 1
              AND JSON_EXTRACT(canonical_evidence_json, '$.coverage_policy_parameters.max_heartbeat_gap_seconds') IS NOT NULL
              AND (
                JSON_UNQUOTE(JSON_EXTRACT(canonical_evidence_json, '$.coverage_policy_parameters.max_heartbeat_gap_seconds')) <> ?
                OR JSON_UNQUOTE(JSON_EXTRACT(canonical_evidence_json, '$.coverage_policy_parameters.max_clock_drift_seconds')) <> ?
                OR JSON_UNQUOTE(JSON_EXTRACT(canonical_evidence_json, '$.coverage_policy_parameters.require_telemetry_continuity')) <> ?
              )
            LIMIT 1");
        if (!$stmtPolicyHistory) throw new RuntimeException('LEVEL2_POLICY_HISTORY_QUERY_FAILED');
        $heartbeatSnapshot = (string)$policySnapshot['max_heartbeat_gap_seconds'];
        $driftSnapshot = (string)$policySnapshot['max_clock_drift_seconds'];
        $continuitySnapshot = (string)$policySnapshot['require_telemetry_continuity'];
        $stmtPolicyHistory->bind_param('ssss', $coveragePolicyRef, $heartbeatSnapshot, $driftSnapshot, $continuitySnapshot);
        if (!$stmtPolicyHistory->execute()) {
            $stmtPolicyHistory->close();
            throw new RuntimeException('LEVEL2_POLICY_HISTORY_QUERY_FAILED');
        }
        $policyHistoryConflict = $stmtPolicyHistory->get_result()->fetch_assoc() !== null;
        $stmtPolicyHistory->close();
        if ($policyHistoryConflict) {
            return [
                'window_level2_status' => 'UNKNOWN',
                'delivery_completeness' => 'UNKNOWN',
                'operational_coverage' => 'UNKNOWN',
                'time_window_attribution' => 'UNKNOWN',
                'has_zero_governed_events' => false,
                'reason' => 'POLICY_REF_PARAMETERS_CHANGED'
            ];
        }

        // B. Obtener dispositivos y generaciones relevantes para la estación e intervalo
        $relevantes = $this->obtenerGeneracionesYDispositivosRelevantes($conexion, $idEstacion, $fromUtc, $toUtc);
        $generaciones = $relevantes['generations'] ?? [];
        $scopeIssues = $relevantes['scope_issues'] ?? [];
        if ($generaciones === []) {
            return [
                'window_level2_status' => 'UNKNOWN',
                'delivery_completeness' => 'UNKNOWN',
                'operational_coverage' => 'UNKNOWN',
                'time_window_attribution' => 'UNKNOWN',
                'has_zero_governed_events' => false,
                'reason' => 'DISPOSITIVOS_RELEVANTES_DESCONOCIDOS'
            ];
        }

        $deliveryCompleteness = 'VERIFIED';
        $operationalCoverage = 'VERIFIED';
        $timeWindowAttribution = 'VERIFIED';
        $captureFrontiers = [];

        // C. Evaluar Delivery Completeness & Telemetry para cada dispositivo relevante
        foreach ($generaciones as $rel) {
            $dispId = $rel['id_dispositivo'];
            $gen = $rel['device_generation'];

            // Check Gaps / Accepted-Through en Secuencias de Marcación
            $stmtMaxSeq = $conexion->prepare('SELECT MAX(device_sequence) as max_seq, COUNT(*) as total_count FROM op_rh_v2_marcaciones_nivel2_metadata WHERE id_dispositivo = ? AND device_generation = ? AND es_governado_nivel2 = 1');
            $stmtMaxSeq->bind_param('is', $dispId, $gen);
            $stmtMaxSeq->execute();
            $seqRow = $stmtMaxSeq->get_result()->fetch_assoc();
            $stmtMaxSeq->close();

            $maxSeq = (int)($seqRow['max_seq'] ?? 0);
            $totalCount = (int)($seqRow['total_count'] ?? 0);
            $acceptedThrough = $this->calcularAcceptedThrough($conexion, $dispId, $gen);

            $frontier = $this->captureFrontierEvidence($conexion, (int)$dispId, (string)$gen, $toUtc, $acceptedThrough, (int)$policy['max_clock_drift_seconds']);
            $captureFrontiers[] = $frontier;

            if ($maxSeq > 0 && ($acceptedThrough < $maxSeq || $totalCount !== $maxSeq)) {
                $deliveryCompleteness = 'INCOMPLETE';
            }

            // Telemetry and time attribution are evaluated only over this
            // generation's station-responsibility slices, never the global window.
            foreach (($rel['responsibility_intervals'] ?? []) as $responsibility) {
                $responsibilityFrom = (string)$responsibility['from_utc'];
                $responsibilityTo = (string)$responsibility['to_utc'];
                $endOperator = ($responsibility['to_inclusive'] ?? false) === true ? '<=' : '<';
                $sqlTelem = 'SELECT telemetry_sequence, observado_at_utc, server_received_at_utc, clock_status, payload_json
                             FROM op_rh_v2_dispositivo_telemetria
                             WHERE id_dispositivo = ? AND device_generation = ?
                               AND observado_at_utc >= ? AND observado_at_utc '.$endOperator.' ?
                             ORDER BY observado_at_utc ASC, telemetry_sequence ASC';
                $stmtTelem = $conexion->prepare($sqlTelem);
                if (!$stmtTelem) throw new RuntimeException('LEVEL2_TELEMETRY_SCOPE_QUERY_FAILED');
                $stmtTelem->bind_param('isss', $dispId, $gen, $responsibilityFrom, $responsibilityTo);
                if (!$stmtTelem->execute()) {
                    $stmtTelem->close();
                    throw new RuntimeException('LEVEL2_TELEMETRY_SCOPE_QUERY_FAILED');
                }
                $resTelem = $stmtTelem->get_result();
                if (!$resTelem) {
                    $stmtTelem->close();
                    throw new RuntimeException('LEVEL2_TELEMETRY_SCOPE_QUERY_FAILED');
                }
                $telemetrias = [];
                while ($tRow = $resTelem->fetch_assoc()) $telemetrias[] = $tRow;
                $stmtTelem->close();

                if ($telemetrias === []) {
                    if ($operationalCoverage !== 'INCOMPLETE') $operationalCoverage = 'UNKNOWN';
                    if ($timeWindowAttribution === 'VERIFIED') $timeWindowAttribution = 'UNKNOWN';
                    continue;
                }
                $maxGapAllowed = (int)$policy['max_heartbeat_gap_seconds'];
                $prevTime = strtotime($responsibilityFrom.' UTC');
                $prevTelemetrySequence = null;
                foreach ($telemetrias as $t) {
                    $currTime = strtotime((string)$t['observado_at_utc'].' UTC');
                    if (($currTime - $prevTime) > $maxGapAllowed) $operationalCoverage = 'INCOMPLETE';
                    $prevTime = $currTime;
                    if ((int)$policy['require_telemetry_continuity'] === 1) {
                        $telemetrySequence = (int)$t['telemetry_sequence'];
                        if ($telemetrySequence < 1 || ($prevTelemetrySequence !== null && $telemetrySequence !== $prevTelemetrySequence + 1)) $operationalCoverage = 'INCOMPLETE';
                        $prevTelemetrySequence = $telemetrySequence;
                    }
                    $healthPayload = json_decode((string)($t['payload_json'] ?? ''), true);
                    $requiredHealthSignals = ['application_running','sdk_initialized','sensor_connected','capture_thread_alive','queue_writable'];
                    $healthEvidenceComplete = is_array($healthPayload);
                    $captureHealthy = true;
                    foreach ($requiredHealthSignals as $healthSignal) {
                        if (!is_array($healthPayload) || !array_key_exists($healthSignal, $healthPayload) || !is_bool($healthPayload[$healthSignal])) {
                            $healthEvidenceComplete = false;
                            continue;
                        }
                        if ($healthPayload[$healthSignal] === false) $captureHealthy = false;
                    }
                    if (!$captureHealthy) $operationalCoverage = 'INCOMPLETE';
                    elseif (!$healthEvidenceComplete && $operationalCoverage === 'VERIFIED') $operationalCoverage = 'UNKNOWN';

                    $recTime = strtotime((string)$t['server_received_at_utc'].' UTC');
                    if (abs($recTime - $currTime) > (int)$policy['max_clock_drift_seconds']) $timeWindowAttribution = 'DEGRADED';
                    $clockStatus = strtoupper(trim((string)($t['clock_status'] ?? '')));
                    if ($clockStatus === '') {
                        if ($timeWindowAttribution === 'VERIFIED') $timeWindowAttribution = 'UNKNOWN';
                    } elseif ($clockStatus !== 'SYNCED') $timeWindowAttribution = 'DEGRADED';
                }
                $responsibilityEnd = strtotime($responsibilityTo.' UTC');
                if (($responsibilityEnd - $prevTime) > $maxGapAllowed) $operationalCoverage = 'INCOMPLETE';
            }
        }

        // The event time used for window membership is derived from the original
        // source timestamp. Check that the immutable raw value still projects to
        // the stored UTC occurrence; telemetry health alone cannot repair a
        // contradictory or unresolvable event timestamp.
        $sourceTimestampEvidence = $this->sourceTimestampWindowEvidence($conexion, $generaciones, $fromUtc, $toUtc);
        if ($sourceTimestampEvidence['status'] === 'UNKNOWN') {
            $timeWindowAttribution = 'UNKNOWN';
        } elseif ($sourceTimestampEvidence['status'] === 'DEGRADED' && $timeWindowAttribution === 'VERIFIED') {
            $timeWindowAttribution = 'DEGRADED';
        }

        // A known registry/assignment gap or overlap is insufficient evidence
        // for a positive claim. Known negative evidence remains INCOMPLETE.
        if ($scopeIssues !== []) {
            if ($deliveryCompleteness === 'VERIFIED') $deliveryCompleteness = 'UNKNOWN';
            if ($operationalCoverage === 'VERIFIED') $operationalCoverage = 'UNKNOWN';
            if ($timeWindowAttribution === 'VERIFIED') $timeWindowAttribution = 'UNKNOWN';
        }

        // D. Determinar Estado Consolidado Nivel 2
        $overallStatus = 'UNKNOWN';
        if ($deliveryCompleteness === 'VERIFIED' && $operationalCoverage === 'VERIFIED' && $timeWindowAttribution === 'VERIFIED') {
            $overallStatus = 'VERIFIED';
        } else if ($deliveryCompleteness === 'INCOMPLETE' || $operationalCoverage === 'INCOMPLETE') {
            $overallStatus = 'INCOMPLETE';
        }

        // E. Contar Marcaciones Gobernadas en la ventana
        $stmtCountEvents = $conexion->prepare('SELECT COUNT(*) as count FROM op_rh_v2_marcaciones_crudas m INNER JOIN op_rh_v2_marcaciones_nivel2_metadata l2 ON m.id = l2.id_raw_punch WHERE m.id_estacion_resuelta = ? AND m.ocurrido_at_utc >= ? AND m.ocurrido_at_utc <= ? AND l2.es_governado_nivel2 = 1');
        $stmtCountEvents->bind_param('iss', $idEstacion, $fromUtc, $toUtc);
        $stmtCountEvents->execute();
        $eventCount = (int)($stmtCountEvents->get_result()->fetch_assoc()['count'] ?? 0);
        $stmtCountEvents->close();

        $hasZeroGovernedEvents = ($eventCount === 0);

        // F. Generar Manifiesto de Evidencia Reproducible
        $evaluationRef = 'eval_ref_' . bin2hex(random_bytes(24));
        $evaluatedAtUtc = gmdate('Y-m-d H:i:s');

        $evidenceData = [
            'contract_version' => 'V1.1',
            'evaluation_ref' => $evaluationRef,
            'id_estacion' => $idEstacion,
            'window_from_utc' => $fromUtc,
            'window_to_utc' => $toUtc,
            'coverage_policy_ref' => $coveragePolicyRef,
            'coverage_policy_parameters' => $policySnapshot,
            'relevant_device_generations' => $relevantes,
            'source_timestamp_attribution' => $sourceTimestampEvidence,
            'capture_frontiers' => $captureFrontiers,
            'delivery_completeness' => $deliveryCompleteness,
            'operational_coverage' => $operationalCoverage,
            'time_window_attribution' => $timeWindowAttribution,
            'window_level2_status' => $overallStatus,
            'has_zero_governed_events' => $hasZeroGovernedEvents,
            'governed_event_count' => $eventCount,
            'evaluated_at_utc' => $evaluatedAtUtc
        ];

        $canonicalEvidenceJson = json_encode($evidenceData, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $manifestDigest = hash('sha256', $canonicalEvidenceJson);

        $relevantesJson = json_encode($relevantes, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $stmtInsEval = $conexion->prepare('INSERT INTO op_rh_v2_level2_window_evaluations (evaluation_ref, id_estacion, window_from_utc, window_to_utc, coverage_policy_ref, relevant_device_generations_json, delivery_completeness, operational_coverage, time_window_attribution, window_level2_status, has_zero_governed_events, evaluated_at_utc, manifest_digest, canonical_evidence_json) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $stmtInsEval->bind_param('sissssssssisss', $evaluationRef, $idEstacion, $fromUtc, $toUtc, $coveragePolicyRef, $relevantesJson, $deliveryCompleteness, $operationalCoverage, $timeWindowAttribution, $overallStatus, $hasZeroGovernedEvents, $evaluatedAtUtc, $manifestDigest, $canonicalEvidenceJson);
        $stmtInsEval->execute();
        $stmtInsEval->close();

        return [
            'evaluation_ref' => $evaluationRef,
            'window_level2_status' => $overallStatus,
            'delivery_completeness' => $deliveryCompleteness,
            'operational_coverage' => $operationalCoverage,
            'time_window_attribution' => $timeWindowAttribution,
            'has_zero_governed_events' => $hasZeroGovernedEvents,
            'governed_event_count' => $eventCount,
            'manifest_digest' => $manifestDigest,
            'evaluated_at_utc' => $evaluatedAtUtc
        ];
    }
}
