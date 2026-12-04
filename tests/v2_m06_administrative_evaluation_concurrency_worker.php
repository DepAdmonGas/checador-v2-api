<?php
declare(strict_types=1);

require_once __DIR__ . '/test_bootstrap_guard.php';
require_once __DIR__ . '/../modelo/BD.php';
require_once __DIR__ . '/../modelo/v2/journey/AdministrativeEvaluationService.php';

$calculationId = isset($argv[1]) ? (int)$argv[1] : 0;
if ($calculationId < 1) throw new InvalidArgumentException('CALCULATION_ID_REQUIRED');
$bd = new BD();
$db = $bd->conectarBD();
try {
    $result = (new \modelo\v2\journey\AdministrativeEvaluationService($db))
        ->evaluateCalculationRevision($calculationId, ['enforce_p3g_human_falta_gate' => true]);
    echo json_encode([
        'id_evaluacion' => (int)$result['id_evaluacion'],
        'revision_numero' => (int)$result['revision_numero'],
        'is_existing' => (bool)$result['is_existing'],
        'incidencias_aplicaciones_ids' => array_map('intval', $result['incidencias_aplicaciones_ids'] ?? []),
    ], JSON_THROW_ON_ERROR);
} finally {
    $bd->desconectarBD($db);
}
