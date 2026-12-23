<?php
declare(strict_types=1);

// The service configuration must explicitly opt in to writes; default is disabled.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/JourneyBatchProcessor.php';
$diagnosticStage = 'cli_arguments';
$diagnosticScope = [];
if ($argc === 2 && $argv[1] === '--help') {
    echo "Usage: php scripts/journey_processor.php --dry-run|--execute [--remote-source] --config=FILE --station=N --worker=N --date=YYYY-MM-DD\n       php scripts/journey_processor.php [--remote-source] --batch-dry-run|--batch-execute --config=FILE\n";
    exit(0);
}
try {
    $opts = getopt('', ['dry-run', 'execute', 'remote-source', 'batch-dry-run', 'batch-execute', 'config:', 'station:', 'worker:', 'date:']);
    $remoteSourceMode = isset($opts['remote-source']);
    if (isset($opts['batch-dry-run']) || isset($opts['batch-execute'])) {
        $diagnosticStage = 'batch_cli';
        require_once __DIR__.'/journey_batch_runtime.php';
        exit(journeyBatchMain($opts,$argc,$remoteSourceMode));
    }
    $expectedOptions = $remoteSourceMode ? 6 : 5;
    $expectedArgc = $remoteSourceMode ? 7 : 6;
    if (isset($opts['dry-run']) === isset($opts['execute']) || count($opts) !== $expectedOptions || $argc !== $expectedArgc) throw new RuntimeException('MODE_REQUIRED');
    if (!function_exists('posix_geteuid')) throw new RuntimeException('POSIX_REQUIRED');
    $path = $opts['config'];
    if (!is_string($path) || !str_starts_with($path, '/') || is_link($path)) throw new RuntimeException('INVALID_CONFIG');
    $real = realpath($path);
    $repo = realpath(dirname(__DIR__));
    $stat = $real ? stat($real) : false;
    if (!$stat || !is_file($real) || str_starts_with($real, $repo . '/') || ($stat['mode'] & 0077) !== 0 || !in_array($stat['uid'], [0, posix_geteuid()], true)) throw new RuntimeException('INVALID_CONFIG_PERMISSIONS');
    $config = json_decode((string)file_get_contents($real), true, 32, JSON_THROW_ON_ERROR);
    $worker = filter_var($opts['worker'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $station = filter_var($opts['station'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $date = $opts['date'];
    if (!$worker || !$station || !is_string($date) || !preg_match('/\A\d{4}-\d{2}-\d{2}\z/D', $date)) throw new RuntimeException('INVALID_SCOPE');
    [$y, $m, $d] = array_map('intval', explode('-', $date));
    if (!checkdate($m, $d, $y)) throw new RuntimeException('INVALID_SCOPE');
    $diagnosticScope = ['worker' => (int)$worker, 'station' => (int)$station, 'date' => $date];
    $diagnosticStage = 'config_validation';
    if (!is_array($config)) throw new RuntimeException('SERVICE_SCOPE_DENIED');
    require_once __DIR__.'/JourneyEnvironmentProfile.php';
    JourneyEnvironmentProfile::validate($config, posix_geteuid(), $station);
    $coverageAuthorizationContext = ['principal_type'=>'SERVICE','service_id'=>$config['service_id'],'system_uid'=>posix_geteuid(),'stations'=>$config['stations']];
    if (isset($opts['execute']) && (($config['execution_enabled'] ?? false) !== true || getenv('CHECADOR_JOURNEY_CLI_EXECUTION_ENABLED') !== '1')) throw new RuntimeException('EXECUTION_DISABLED');
    if (isset($opts['execute']) && $remoteSourceMode && (($config['remote_source_execution_enabled'] ?? false) !== true
        || getenv('CHECADOR_REMOTE_SOURCE_EVIDENCE_ENABLED') !== '1'
        || getenv('CHECADOR_J1_V12_PERSISTENCE_ENABLED') !== '1'
        || getenv('CHECADOR_J2_SOURCE_AWARE_PERSISTENCE_ENABLED') !== '1')) throw new RuntimeException('REMOTE_SOURCE_EXECUTION_DISABLED');
    $environment = (string)($config['environment'] ?? 'development');
    $isPreprod = $environment === 'preprod';
    $isProduction = $environment === 'production';
    $deploymentProfile = $isPreprod || $isProduction;
    $isE2e = !$deploymentProfile && getenv('APP_ENV') === 'test' && getenv('CHECADOR_E2E_ISOLATED') === '1' && getenv('DB_HOST') === 'localhost' && getenv('DB_NAME') === 'checador_batch_isolated_v1';
    if (isset($opts['execute']) && $isPreprod && getenv('CHECADOR_JOURNEY_PREPROD_EXECUTION_ENABLED') !== '1') throw new RuntimeException('PREPROD_EXECUTION_DISABLED');
    if (isset($opts['execute']) && $isProduction && getenv('CHECADOR_JOURNEY_PRODUCTION_EXECUTION_ENABLED') !== '1') throw new RuntimeException('PRODUCTION_EXECUTION_DISABLED');
    if (isset($opts['execute']) && $remoteSourceMode && $isPreprod && getenv('CHECADOR_REMOTE_SOURCE_PREPROD_EXECUTION_ENABLED') !== '1') throw new RuntimeException('PREPROD_REMOTE_SOURCE_EXECUTION_DISABLED');
    if (isset($opts['execute']) && $remoteSourceMode && $isProduction && getenv('CHECADOR_REMOTE_SOURCE_PRODUCTION_EXECUTION_ENABLED') !== '1') throw new RuntimeException('PRODUCTION_REMOTE_SOURCE_EXECUTION_DISABLED');
    if (!$deploymentProfile && !$isE2e && (!in_array(getenv('DB_HOST'), ['localhost','127.0.0.1','::1'], true) || getenv('DB_NAME') !== 'bd_admongas')) throw new RuntimeException('DATABASE_SCOPE_DENIED');
    $diagnosticStage = 'database_connect';
    require_once __DIR__ . '/../modelo/BD.php';
    require_once __DIR__ . '/../modelo/v2/shift/ScheduleResolutionService.php';
    if ($isPreprod) {
        [$db, $hostIdentity, $databaseIdentity] = JourneyEnvironmentProfile::connectPreprod($config, isset($opts['execute']) ? 'single_write' : 'dry_run');
        $coverageAuthorizationContext['preprod_verified'] = true;
    } elseif ($isProduction) {
        [$db, $hostIdentity, $databaseIdentity, $productionExpectedIdentity] = JourneyEnvironmentProfile::connectProduction($config, isset($opts['execute']) ? 'single_write' : 'dry_run');
        $coverageAuthorizationContext['production_verified'] = true;
        $coverageAuthorizationContext['production_expected_identity'] = $productionExpectedIdentity;
    } else {
        $db = (new BD())->conectarBD();
        $databaseIdentity=$db->query('SELECT DATABASE() AS database_name')->fetch_assoc();
        if ($isE2e) {
            require_once __DIR__.'/ChecadorE2EIsolation.php';
            $row=$db->query('SELECT DATABASE() AS db, @@socket AS socket, @@datadir AS datadir, @@port AS port, @@skip_networking AS skip_networking, @@pid_file AS pid_file, CURRENT_USER() AS principal')->fetch_assoc();
            if (!str_contains(strtolower($db->host_info),'socket') || !ChecadorE2EIsolation::verify($row, (string)getenv('JOURNEY_BATCH_TEST_SOCKET'))) throw new RuntimeException('DATABASE_SCOPE_DENIED');
        } elseif (($databaseIdentity['database_name']??null)!=='bd_admongas') throw new RuntimeException('DATABASE_SCOPE_DENIED');
    }
    $diagnosticStage = 'utc_session';
    JourneyEnvironmentProfile::requireUtcSession($db);
    if ($remoteSourceMode) {
        if (!$deploymentProfile && !$isE2e && (strtolower(trim((string)(getenv('APP_ENV') ?: ''))) !== 'local'
            || ($databaseIdentity['database_name'] ?? null) !== 'bd_admongas')) throw new RuntimeException('REMOTE_SOURCE_LOCAL_ONLY');
        require_once __DIR__.'/RemoteJourneyCliProcessor.php';
        $processor = new RemoteJourneyCliProcessor($db, $coverageAuthorizationContext);
        if (isset($opts['execute'])) {
            require_once __DIR__.'/JourneyBatchProcessor.php';
            require_once __DIR__.'/journey_batch_runtime.php';
            $diagnosticStage = 'remote_source_execute';
            $result = $processor->execute((int)$worker, (int)$station, $date);
            $result['service_id'] = $config['service_id'];
            echo json_encode($result, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR).PHP_EOL;
            $db->close();
            exit(($result['status'] ?? null) === 'BLOCKED' ? 3 : 0);
        }
        $diagnosticStage = 'remote_source_dry_run';
        echo json_encode($processor->dryRun((int)$worker, (int)$station, $date), JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR).PHP_EOL;
        $db->close();
        exit(0);
    }
    if (isset($opts['execute'])) {
        $schedule = (new ScheduleResolutionService($db))->resolveSchedule($worker, $station, $date);
        if (!in_array($schedule['estado_jornada'] ?? '', ['SCHEDULED', 'DAY_OFF'], true)) throw new RuntimeException('SCHEDULE_NOT_EVALUABLE');
        require_once __DIR__.'/JourneyBatchProcessor.php';
        require_once __DIR__.'/journey_batch_runtime.php';
        require_once __DIR__ . '/../modelo/v2/journey/JourneySharedExecutionService.php';
        $level2=null;
        $result = (new JourneySharedExecutionService($db))->evaluate($worker, $station, $date, false,
            static function(int $idPersonal,int $idEstacion,string $fechaLocal)use($db,&$level2):void {
                $level2=JourneyBatchProcessor::validateLevel2BeforeExecution(journeyBatchEvaluateLevel2($db,$idPersonal,$idEstacion,$fechaLocal));
            },$coverageAuthorizationContext);
        echo json_encode(['mode'=>'execute','service_id'=>$config['service_id'],'worker'=>$worker,'station'=>$station,'date'=>$date,'shift_id'=>$result['shift']['id'],'pairing_id'=>$result['pairing']['pairing_id'],'j1_algorithm'=>$result['pairing']['algorithm_version']??$result['pairing']['algorithm']??null,'level2'=>($level2['skipped']??false)?null:JourneyBatchProcessor::level2Status($level2),'level2_reason'=>$level2['reason']??null,'level2_evaluation_ref'=>$level2['evaluation_ref']??null,'provisional'=>($level2['provisional']??false)||(($result['pairing']['pairing_status']??null)==='PENDING_SYNC_COMPLETION'),'p2_for_pairing_id'=>$result['calculation']['id_pareo_jornada']??null,'p2_status'=>$result['calculation']['estado_calculo']??null,'status'=>'EXECUTED'], JSON_THROW_ON_ERROR) . PHP_EOL;
        $db->close();
        exit(0);
    }
    require_once __DIR__.'/journey_batch_runtime.php';
    $diagnosticStage = 'dry_run';
    echo json_encode(journeyProcessorDryRun($db,$worker,$station,$date,$coverageAuthorizationContext), JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR).PHP_EOL;
    $db->close();
} catch (Throwable $e) {
    $diagnostic = JourneyBatchProcessor::failureDiagnostic($e, $diagnosticScope, $diagnosticStage);
    fwrite(STDERR, json_encode(['status' => 'ERROR', 'diagnostic' => $diagnostic], JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR).PHP_EOL);
    exit(2);
}
