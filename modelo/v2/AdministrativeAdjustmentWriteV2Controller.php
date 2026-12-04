<?php
declare(strict_types=1);

require_once __DIR__ . '/../BD.php';
require_once __DIR__ . '/Portal3JwtAuthHelper.php';
require_once __DIR__ . '/AdministrativeAdjustmentReadAuthorization.php';
require_once __DIR__ . '/journey/AdministrativeEvaluationService.php';

/** Authenticated, station-scoped façade over the existing adjustment writer. */
final class AdministrativeAdjustmentWriteV2Controller
{
    public function handleCreate(): void
    {
        $this->headers();
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            header('Allow: POST'); $this->error(405, 'METHOD_NOT_ALLOWED'); return;
        }
        $key = $this->header('Idempotency-Key');
        if ($key === '' || strlen($key) > 64 || preg_match('/[\x00-\x20\x7f]/', $key)) {
            $this->error(400, 'INVALID_IDEMPOTENCY_KEY'); return;
        }
        $body = json_decode((string)file_get_contents('php://input'), true);
        if (!is_array($body)) { $this->error(400, 'INVALID_PAYLOAD'); return; }

        $operation = strtoupper(trim((string)($body['operation'] ?? '')));
        $workerId = self::positive($body['worker_id'] ?? null);
        $workplaceId = self::positive($body['workplace_id'] ?? null);
        $journeyId = self::positive($body['journey_id'] ?? null);
        $calculationId = self::positive($body['calculation_revision_id'] ?? null);
        $workDate = trim((string)($body['work_date'] ?? ''));
        $reason = trim((string)($body['reason'] ?? ''));
        $previousUuid = trim((string)($body['previous_adjustment_uuid'] ?? ''));
        $entry = self::utcValue($body['interpreted_entry_at_utc'] ?? null);
        $exit = self::utcValue($body['interpreted_exit_at_utc'] ?? null);
        if (!in_array($operation, ['MISSING_ENTRY', 'MISSING_EXIT', 'CORRECTION', 'REVOCATION'], true)
            || $workerId === null || $workplaceId === null || $journeyId === null || $calculationId === null
            || !self::civilDate($workDate) || $reason === '' || strlen($reason) > 2000
            || (array_key_exists('interpreted_entry_at_utc', $body) && $entry === false)
            || (array_key_exists('interpreted_exit_at_utc', $body) && $exit === false)) {
            $this->error(400, 'INVALID_PAYLOAD'); return;
        }
        if (($operation === 'MISSING_ENTRY' || $operation === 'MISSING_EXIT') && ($entry !== null || $exit !== null || $previousUuid !== '')) {
            $this->error(422, 'INVALID_OPERATION_FIELDS'); return;
        }
        if ($operation === 'CORRECTION' && ($previousUuid === '' || (($entry === null) === ($exit === null)))) {
            $this->error(422, 'CORRECTION_REQUIRES_ONE_INTERPRETED_TIME'); return;
        }
        if ($operation === 'REVOCATION' && ($previousUuid === '' || $entry !== null || $exit !== null)) {
            $this->error(422, 'REVOCATION_REQUIRES_ACTIVE_ADJUSTMENT'); return;
        }

        $bd = new BD();
        $db = $bd->conectarBD();
        $auth = Portal3JwtAuthHelper::validateToken($db, $_SERVER['HTTP_AUTHORIZATION'] ?? '');
        if (!($auth['valid'] ?? false)) {
            $bd->desconectarBD($db); $this->error((int)($auth['status'] ?? 401), (string)($auth['code'] ?? 'UNAUTHORIZED')); return;
        }
        $actorId = (int)($auth['user_id'] ?? 0);
        if ($actorId < 1) { $bd->desconectarBD($db); $this->error(401, 'UNAUTHORIZED'); return; }
        $authz = AdministrativeAdjustmentReadAuthorization::authorize($db, $auth, 'editar');
        if (!($authz['success'] ?? false)) {
            $bd->desconectarBD($db); $this->error((int)($authz['http_status'] ?? 403), (string)($authz['code'] ?? 'FUNCTION_PERMISSION_DENIED')); return;
        }
        if (!in_array($workplaceId, $authz['authorized_workplaces'] ?? [], true)) {
            $bd->desconectarBD($db); $this->error(403, 'STATION_SCOPE_DENIED'); return;
        }

        $physicalUuid = hash('sha256', "m06-adjustment-v1\0{$actorId}\0{$key}");
        $semantic = ['operation'=>$operation,'worker_id'=>$workerId,'workplace_id'=>$workplaceId,'work_date'=>$workDate,
            'calculation_revision_id'=>$calculationId,'reason'=>$reason,'previous_adjustment_uuid'=>$previousUuid,
            'entry'=>$entry,'exit'=>$exit];
        $storedReason = 'B03:' . $operation . ':' . $previousUuid . ' — ' . $reason;
        $db->begin_transaction();
        try {
            $stmt = $db->prepare('SELECT j.id,j.id_personal,j.id_estacion,j.fecha_jornada_local,c.id AS calculation_id FROM op_rh_v2_jornadas_programadas j JOIN op_rh_v2_calculos_jornada c ON c.id_jornada_programada=j.id WHERE j.id=? AND c.id=? AND j.id_personal=? AND j.id_estacion=? AND j.fecha_jornada_local=? AND c.id_personal=j.id_personal AND c.id_estacion=j.id_estacion AND c.fecha_jornada_local=j.fecha_jornada_local AND c.id=(SELECT c2.id FROM op_rh_v2_calculos_jornada c2 WHERE c2.id_jornada_programada=j.id ORDER BY c2.revision_numero DESC,c2.id DESC LIMIT 1) FOR UPDATE');
            $stmt->bind_param('iiiis', $journeyId, $calculationId, $workerId, $workplaceId, $workDate);
            $stmt->execute(); $target = $stmt->get_result()->fetch_assoc(); $stmt->close();
            if (!$target) throw new DomainException('JOURNEY_NOT_FOUND');

            $existing = $this->one($db, 'SELECT * FROM op_rh_v2_ajustes_administrativos WHERE uuid_ajuste=? FOR UPDATE', 's', [$physicalUuid]);
            if ($existing !== null) {
                if ((int)$existing['id_jornada_programada'] !== $journeyId || (int)$existing['id_calculo_jornada'] !== $calculationId
                    || (int)$existing['creado_por_usuario_id'] !== $actorId || (string)$existing['motivo_ajuste'] !== $storedReason
                    || ($operation !== 'REVOCATION' && !self::sameNullable((string)($existing['hora_interpretada_entrada_utc'] ?? ''), (string)($entry ?? '')))
                    || ($operation !== 'REVOCATION' && !self::sameNullable((string)($existing['hora_interpretada_salida_utc'] ?? ''), (string)($exit ?? '')))) {
                    throw new DomainException('IDEMPOTENCY_CONFLICT');
                }
                $db->commit(); $bd->desconectarBD($db);
                $this->json(200, ['status'=>'success','data'=>['adjustment_uuid'=>$physicalUuid,'revision_number'=>(int)$existing['revision_numero'],'adjustment_status'=>(string)$existing['estado_ajuste'],'idempotent_replay'=>true]]);
                return;
            }

            $prior = null;
            if ($previousUuid !== '') {
                $prior = $this->one($db, 'SELECT * FROM op_rh_v2_ajustes_administrativos WHERE uuid_ajuste=? AND id_jornada_programada=? AND id_calculo_jornada=? FOR UPDATE', 'sii', [$previousUuid,$journeyId,$calculationId]);
                if (!$prior || $prior['estado_ajuste'] !== 'ACTIVE') throw new DomainException('ACTIVE_ADJUSTMENT_NOT_FOUND');
                $latest = $this->one($db, 'SELECT id FROM op_rh_v2_ajustes_administrativos WHERE uuid_ajuste_logico=? ORDER BY revision_numero DESC,id DESC LIMIT 1 FOR UPDATE', 's', [(string)$prior['uuid_ajuste_logico']]);
                if (!$latest || (int)$latest['id'] !== (int)$prior['id']) throw new DomainException('STALE_ADJUSTMENT_REVISION');
            }
            if ($operation === 'MISSING_ENTRY' || $operation === 'MISSING_EXIT') {
                $prefix = 'B03:' . $operation . ': — %';
                $active = $this->one($db, "SELECT id FROM op_rh_v2_ajustes_administrativos WHERE id_jornada_programada=? AND id_calculo_jornada=? AND estado_ajuste='ACTIVE' AND tipo_ajuste='OVERRIDE_STATUS' AND motivo_ajuste LIKE ? LIMIT 1 FOR UPDATE", 'iis', [$journeyId,$calculationId,$prefix]);
                if ($active) throw new DomainException('ACTIVE_ADJUSTMENT_EXISTS');
            }

            $type = match ($operation) {
                'MISSING_ENTRY', 'MISSING_EXIT' => 'OVERRIDE_STATUS',
                'REVOCATION' => (string)$prior['tipo_ajuste'],
                default => $entry !== null ? 'INTERPRETED_ENTRY_TIME' : 'INTERPRETED_EXIT_TIME',
            };
            $state = $operation === 'REVOCATION' ? 'CANCELLED' : 'ACTIVE';
            if ($operation === 'REVOCATION') { $entry = $prior['hora_interpretada_entrada_utc']; $exit = $prior['hora_interpretada_salida_utc']; }
            $service = new \modelo\v2\journey\AdministrativeEvaluationService($db);
            $created = $service->createAdjustmentRevision([
                'id_jornada_programada'=>$journeyId,'id_calculo_jornada'=>$calculationId,'tipo_ajuste'=>$type,
                'hora_interpretada_entrada_utc'=>$entry,'hora_interpretada_salida_utc'=>$exit,
                'motivo_ajuste'=>$storedReason,'creado_por_usuario_id'=>$actorId,'aprobado_por_usuario_id'=>$actorId,
                'id_ajuste_anterior'=>$prior ? (int)$prior['id'] : null,'estado_ajuste'=>$state,
                'uuid_ajuste'=>$physicalUuid,'uuid_ajuste_logico'=>$physicalUuid,
                'require_explicit_actor_context'=>true,
                'join_existing_transaction'=>true,
            ]);
            $evaluation = $service->evaluateCalculationRevision($calculationId, ['enforce_p3g_human_falta_gate'=>true,'join_existing_transaction'=>true]);
            $db->commit(); $bd->desconectarBD($db);
            $this->json(201, ['status'=>'success','data'=>[
                'adjustment_uuid'=>$created['uuid_ajuste'],'logical_adjustment_uuid'=>$created['uuid_ajuste_logico'],
                'revision_number'=>$created['revision_numero'],'adjustment_status'=>$created['estado_ajuste'],
                'administrative_evaluation_id'=>$evaluation['id_evaluacion'] ?? null,
                'administrative_status'=>$evaluation['estado_evaluacion'] ?? null,
                'idempotent_replay'=>false,
            ]]);
        } catch (Throwable $error) {
            try { $db->rollback(); } catch (Throwable) {}
            $bd->desconectarBD($db);
            $code = $error instanceof DomainException ? $error->getMessage() : 'ADJUSTMENT_WRITE_FAILED';
            $status = match ($code) {
                'IDEMPOTENCY_CONFLICT','STALE_ADJUSTMENT_REVISION','ACTIVE_ADJUSTMENT_EXISTS' => 409,
                'ACTIVE_ADJUSTMENT_NOT_FOUND','JOURNEY_NOT_FOUND' => 404,
                default => 500,
            };
            $this->error($status, $code);
        }
    }

    private function header(string $name): string
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        return trim((string)($_SERVER[$key] ?? ''));
    }
    private static function positive(mixed $value): ?int
    {
        return (is_int($value) || (is_string($value) && ctype_digit($value))) && (int)$value > 0 ? (int)$value : null;
    }
    private static function civilDate(string $value): bool
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $date !== false && $date->format('Y-m-d') === $value;
    }
    private static function utcValue(mixed $value): string|false|null
    {
        if ($value === null || $value === '') return null;
        if (!is_string($value)) return false;
        try { $date = new DateTimeImmutable($value); } catch (Throwable) { return false; }
        if (!preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d{1,6})?(?:Z|[+-]\d\d:\d\d)$/', $value)) return false;
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
    private static function sameNullable(string $a, string $b): bool { return $a === $b; }
    private function one(mysqli $db, string $sql, string $types, array $params): ?array
    {
        $stmt=$db->prepare($sql); if(!$stmt) throw new RuntimeException('Query unavailable');
        $refs=[$types]; foreach($params as &$param)$refs[]=&$param; unset($param);
        if(!call_user_func_array([$stmt,'bind_param'],$refs)||!$stmt->execute()){ $stmt->close(); throw new RuntimeException('Query failed'); }
        $row=$stmt->get_result()->fetch_assoc() ?: null; $stmt->close(); return $row;
    }
    private function headers(): void
    {
        header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    private function error(int $status,string $code):void { $this->json($status,['status'=>'error','code'=>$code]); }
    private function json(int $status,array $payload):void { http_response_code($status); echo json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); }
}
