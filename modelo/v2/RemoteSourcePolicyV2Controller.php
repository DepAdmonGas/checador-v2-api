<?php
declare(strict_types=1);

require_once __DIR__ . '/../BD.php';
require_once __DIR__ . '/Portal3JwtAuthHelper.php';
require_once __DIR__ . '/RemoteSourcePolicyAuthorizationService.php';
require_once __DIR__ . '/RemoteSourcePolicyAdminService.php';

/** Narrow Portal3 transport for API-owned source-policy administration. */
final class RemoteSourcePolicyV2Controller
{
    private const PATH = '/api/v2/attendance-source-policies';

    public function handle(string $method): void
    {
        $this->headers();
        if (!$this->featureEnabled()) {
            $this->error('FEATURE_DISABLED', 'La administración de políticas de fuente permanece deshabilitada.', 503);
            return;
        }
        if (!in_array($method, ['GET','POST'], true)) {
            header('Allow: GET, POST'); $this->error('METHOD_NOT_ALLOWED', 'Método no permitido.', 405); return;
        }
        $raw = $method === 'POST' ? file_get_contents('php://input') : '';
        $body = json_decode(is_string($raw) ? $raw : '', true);
        if ($method === 'POST' && (!is_array($body) || !is_string($raw) || strlen($raw) > 8192)) {
            $this->error('INVALID_PAYLOAD', 'El cuerpo JSON no es válido.', 400); return;
        }
        $idempotencyKey = $this->header('HTTP_IDEMPOTENCY_KEY');
        if ($method === 'POST' && preg_match('/\A[A-Za-z0-9._:-]{1,64}\z/D', $idempotencyKey) !== 1) {
            $this->error('INVALID_PAYLOAD', "Encabezado 'Idempotency-Key' requerido o inválido.", 400); return;
        }

        $bd = new BD();
        $db = $bd->conectarBD();
        try {
            $auth = Portal3JwtAuthHelper::validateToken($db, (string)($_SERVER['HTTP_AUTHORIZATION'] ?? ''));
            if (!($auth['valid'] ?? false)) {
                $this->error((string)($auth['error'] ?? 'UNAUTHORIZED'), 'No se pudo autenticar el actor Portal3.', (int)($auth['status'] ?? 401)); return;
            }
            $authz = RemoteSourcePolicyAuthorizationService::authorize($db, $auth);
            if (!($authz['success'] ?? false)) {
                $this->error((string)$authz['status'], (string)$authz['error'], (int)$authz['code']); return;
            }

            if ($method === 'GET') {
                $workerId = self::positiveInt($_GET['worker_id'] ?? null);
                $workplaceId = self::positiveInt($_GET['workplace_id'] ?? null);
                $effectiveDate = is_string($_GET['effective_date'] ?? null) ? trim($_GET['effective_date']) : '';
                if ($workerId === null || $workplaceId === null || !self::isCivilDate($effectiveDate)) {
                    $this->error('INVALID_PAYLOAD', 'Se requieren worker_id, workplace_id y effective_date válidos.', 400); return;
                }
                if (!in_array($workplaceId, $authz['authorized_workplaces'] ?? [], true)) {
                    $this->error('STATION_SCOPE_DENIED', 'La localidad solicitada está fuera del alcance autorizado.', 403); return;
                }
                $data = (new RemoteSourcePolicyAdminService($db))->read($workerId, $workplaceId, $effectiveDate);
                $this->json(200, ['status'=>'success','data'=>$data]);
                return;
            }

            $path = (string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?: '');
            if ($path !== self::PATH || !$this->verifyAndConsumeServiceSignature($db, $path, (string)$raw, $idempotencyKey)) {
                $this->error('SERVICE_AUTHENTICATION_FAILED', 'La solicitud administrativa no superó la autenticación de servicio.', 401); return;
            }
            $workerId = self::positiveInt($body['worker_id'] ?? null);
            $workplaceId = self::positiveInt($body['workplace_id'] ?? null);
            if ($workerId === null || $workplaceId === null || !in_array($workplaceId, $authz['authorized_workplaces'] ?? [], true)) {
                $this->error($workplaceId === null ? 'INVALID_PAYLOAD' : 'STATION_SCOPE_DENIED', 'Trabajador o localidad fuera del alcance autorizado.', $workplaceId === null ? 400 : 403); return;
            }
            try {
                $created = (new RemoteSourcePolicyAdminService($db))->createVersion((int)$auth['user_id'], $workerId, $workplaceId, $body, $idempotencyKey);
                $this->json(($created['idempotent_replay'] ?? false) ? 200 : 201, ['status'=>'success','data'=>$created]);
            } catch (DomainException $exception) {
                $code = $exception->getMessage();
                $status = match ($code) {
                    'INVALID_SOURCE_POLICY_INPUT' => 400,
                    'WORKER_UNAVAILABLE' => 404,
                    'IDEMPOTENCY_CONFLICT','POLICY_VERSION_DATE_CONFLICT','SOURCE_POLICY_NOT_ACTIVE' => 409,
                    'SELF_ASSIGNMENT_DENIED','WORKER_MEMBERSHIP_UNVERIFIED','POLICY_MUST_BE_PROSPECTIVE','SOURCE_POLICY_REVOCATION_SCHEMA_REQUIRED' => 422,
                    default => 503,
                };
                $this->error($code, self::domainMessage($code), $status);
            }
        } catch (Throwable) {
            $this->error('SERVER_ERROR', 'No fue posible consultar o guardar la política de fuentes.', 503);
        } finally {
            $bd->desconectarBD($db);
        }
    }

    private function verifyAndConsumeServiceSignature(mysqli $db, string $path, string $body, string $key): bool
    {
        // Source-policy administration has its own transport key. The capture
        // key's deployment scope is not guaranteed to be limited to this pair.
        $secret = trim((string)(getenv($this->serviceSecretEnvironmentName()) ?: ''));
        $timestamp = $this->header('HTTP_X_PORTAL_SERVICE_TIMESTAMP');
        $nonce = strtolower($this->header('HTTP_X_PORTAL_SERVICE_NONCE'));
        $signature = strtolower($this->header('HTTP_X_PORTAL_SERVICE_SIGNATURE'));
        $correlation = $this->header('HTTP_X_CORRELATION_ID');
        if (strlen($secret) < 32 || !preg_match('/\A[0-9]{10}\z/D', $timestamp)
            || abs(time() - (int)$timestamp) > 60 || !preg_match('/\A[a-f0-9]{32}\z/D', $nonce)
            || !preg_match('/\A[a-f0-9]{64}\z/D', $signature)
            || !preg_match('/\A[A-Za-z0-9._:-]{8,128}\z/D', $correlation)) return false;
        $canonical = implode("\n", ['POST', $path, $timestamp, $nonce, $key, $correlation, hash('sha256', $body)]);
        if (!hash_equals(hash_hmac('sha256', $canonical, $secret), $signature)) return false;
        $nonceHash = hash('sha256', $nonce);
        if (!$db->begin_transaction()) return false;
        try {
            $db->query('DELETE FROM op_rh_v2_portal_capture_service_nonces WHERE expires_at_utc < UTC_TIMESTAMP(6)');
            $stmt = $db->prepare('INSERT INTO op_rh_v2_portal_capture_service_nonces (nonce_sha256,expires_at_utc,created_at_utc) VALUES (?,DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 2 MINUTE),UTC_TIMESTAMP(6))');
            if (!$stmt) { $db->rollback(); return false; }
            $stmt->bind_param('s', $nonceHash);
            $ok = $stmt->execute(); $stmt->close();
            if (!$ok || !$db->commit()) { $db->rollback(); return false; }
            return true;
        } catch (Throwable) { $db->rollback(); return false; }
    }

    private static function positiveInt(mixed $value): ?int
    {
        $result = filter_var($value, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        return $result === false ? null : (int)$result;
    }

    private static function isCivilDate(string $date): bool
    {
        if (!preg_match('/\A\d{4}-\d{2}-\d{2}\z/D', $date)) return false;
        [$y,$m,$d] = array_map('intval', explode('-', $date)); return checkdate($m,$d,$y);
    }

    private static function domainMessage(string $code): string
    {
        return match ($code) {
            'POLICY_MUST_BE_PROSPECTIVE' => 'La vigencia debe iniciar después del día local actual.',
            'POLICY_VERSION_DATE_CONFLICT' => 'Ya existe una vigencia igual o posterior para este trabajador y localidad.',
            'IDEMPOTENCY_CONFLICT' => 'La clave de idempotencia ya se utilizó con otros datos.',
            'SELF_ASSIGNMENT_DENIED' => 'No se permite autoasignar una modalidad de fuente.',
            'WORKER_MEMBERSHIP_UNVERIFIED' => 'No se verificó una adscripción laboral única para esa fecha.',
            'SOURCE_POLICY_REVOCATION_SCHEMA_REQUIRED' => 'La revocación total requiere el addendum de esquema aprobado.',
            'SOURCE_POLICY_NOT_ACTIVE' => 'No existe una política activa que pueda revocarse.',
            'WORKER_UNAVAILABLE' => 'El trabajador no está activo o no existe.',
            default => 'La solicitud de política no es válida.',
        };
    }

    private function headers(): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
    }

    private function header(string $name): string { return trim((string)($_SERVER[$name] ?? '')); }
    private function error(string $code, string $message, int $status): void { $this->json($status, ['status'=>'error','code'=>$code,'message'=>$message]); }
    private function json(int $status, array $data): void { http_response_code($status); echo json_encode($data, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR); }

    private function featureEnabled(): bool
    {
        $environment = strtolower(trim((string)(getenv('APP_ENV') ?: '')));
        $gate = match ($environment) {
            'local', 'dev', 'development', 'testing', 'test' => 'CHECADOR_REMOTE_SOURCE_POLICY_ADMIN_ENABLED',
            'preprod', 'preproduction', 'staging' => 'CHECADOR_REMOTE_SOURCE_POLICY_ADMIN_PREPROD_ENABLED',
            'prod', 'production' => 'CHECADOR_REMOTE_SOURCE_POLICY_ADMIN_PROD_ENABLED',
            default => null,
        };
        return $gate !== null && getenv($gate) === '1';
    }

    private function serviceSecretEnvironmentName(): string
    {
        $environment = strtolower(trim((string)(getenv('APP_ENV') ?: '')));
        return match ($environment) {
            'preprod', 'preproduction', 'staging' => 'PORTAL_SOURCE_POLICY_PREPROD_SERVICE_HMAC_SECRET',
            'prod', 'production' => 'PORTAL_SOURCE_POLICY_PROD_SERVICE_HMAC_SECRET',
            default => 'PORTAL_SOURCE_POLICY_SERVICE_HMAC_SECRET',
        };
    }
}
