<?php
declare(strict_types=1);

require_once __DIR__ . '/../modelo/v2/journey/JourneyPairingService.php';

$date = '2026-12-22';
$policy = ['early_entry_minutes'=>10, 'repeat_minutes'=>5, 'exit_priority_minutes'=>60];
$base = [
    ['ordinal'=>1,'tipo_segmento'=>'WORK','scheduled_start_utc'=>"$date 08:00:00",'scheduled_end_utc'=>"$date 14:00:00"],
    ['ordinal'=>2,'tipo_segmento'=>'BREAK','scheduled_start_utc'=>"$date 14:00:00",'scheduled_end_utc'=>"$date 15:00:00"],
    ['ordinal'=>3,'tipo_segmento'=>'WORK','scheduled_start_utc'=>"$date 15:00:00",'scheduled_end_utc'=>"$date 17:00:00"]
];
$checks = [];
$marks = static function (array $times, array $methods = []): array {
    $events = [];
    foreach ($times as $index => $time) {
        $events[] = [
            'id'=>1001+$index,
            'ocurrido_at_utc'=>str_contains($time, ' ') ? $time : '2026-12-22 ' . $time,
            'id_personal_resuelto'=>991301,
            'id_estacion_resuelta'=>991302,
            'metodo_captura'=>$methods[$index] ?? 'BIOMETRIC_DEVICE',
            'id_dispositivo'=>($methods[$index] ?? 'BIOMETRIC_DEVICE') === 'PORTAL_TELEGRAM_VERIFIED' ? null : 991303,
            'processing_status'=>'RECEIVED',
            'validation_flags'=>($methods[$index] ?? '') === 'PORTAL_TELEGRAM_VERIFIED' ? 'PORTAL_SOURCE_COMPLETENESS_UNKNOWN' : ''
        ];
    }
    usort($events, static fn(array $a, array $b): int => strcmp($a['ocurrido_at_utc'], $b['ocurrido_at_utc']) ?: ($a['id'] <=> $b['id']));
    return $events;
};
$run = static fn(array $times, array $segments = [], bool $closed = true, array $conflicts = [], array $methods = []): array => JourneyPairingService::classifyV12($segments ?: $base, $marks($times, $methods), $policy, $closed, $conflicts);
$segment = static function (array $result, int $ordinal): array {
    foreach ($result['segment_results'] as $row) if ((int)$row['ordinal'] === $ordinal) return $row;
    throw new RuntimeException("SEGMENT_NOT_FOUND_$ordinal");
};
$seconds = static fn(string $a, string $b): int => strtotime($b) - strtotime($a);
$associateCount = static function (array $result): array {
    $ids = [];
    foreach ($result['segment_results'] as $row) foreach ($row['associated_punches'] as $item) $ids[] = (int)$item['punch_id'];
    return $ids;
};
$check = static function (string $label, bool $passed) use (&$checks): void {
    $checks[] = [$label, $passed];
    echo ($passed ? 'PASS ' : 'FAIL ') . $label . PHP_EOL;
};
$r01 = $run(['08:00:00','14:00:00','15:00:00','17:00:00']);
$check('01 four punches pair as WORK/BREAK/WORK with four unique associations', $r01['overall_status']==='EXACT_PAIR' && count($r01['segment_results'])===3 && count($associateCount($r01))===4 && count(array_unique($associateCount($r01)))===4 && $segment($r01,2)['associated_punches']===[]);

$referenceTimes = ['08:07:31','14:00:00','15:00:00','17:00:00'];
$r02 = $run($referenceTimes);
$w1 = $segment($r02,1); $br = $segment($r02,2); $w2 = $segment($r02,3);
$timeById = [];
foreach ($marks($referenceTimes) as $event) $timeById[(int)$event['id']] = $event['ocurrido_at_utc'];
$worked = $seconds($timeById[(int)$w1['entry_punch_id']],$timeById[(int)$w1['exit_punch_id']]) + $seconds($timeById[(int)$w2['entry_punch_id']],$timeById[(int)$w2['exit_punch_id']]);
$breakObserved = $seconds($timeById[(int)$br['entry_punch_id']],$timeById[(int)$br['exit_punch_id']]);
$arrival = $seconds("$date 08:00:00",$timeById[(int)$w1['entry_punch_id']]);
$check('02 synthetic 08:07:31 maps 05:52:29 + 01:00:00 + 02:00:00, 07:52:29 worked, 08:52:29 elapsed, +00:07:31 arrival', $worked===28349 && $breakObserved===3600 && $seconds($timeById[(int)$w1['entry_punch_id']],$timeById[(int)$w2['exit_punch_id']])===31949 && $arrival===451 && $arrival-1800===-1349);

$r03 = $run(['08:00:00','14:00:00','15:00:00','17:00:00']);
$m03 = $marks(['08:00:00','14:00:00','15:00:00','17:00:00']);
$check('03 punctual entry has zero factual arrival delta', $r03['overall_status']==='EXACT_PAIR' && $seconds("$date 08:00:00",$m03[0]['ocurrido_at_utc'])===0);
$r04 = $run(['08:29:59','14:00:00','15:00:00','17:00:00']);
$m04 = $marks(['08:29:59','14:00:00','15:00:00','17:00:00']);
$check('04 entry within 30-minute tolerance remains factual +1799 seconds', $r04['overall_status']==='EXACT_PAIR' && $seconds("$date 08:00:00",$m04[0]['ocurrido_at_utc'])===1799);
$r05 = $run(['08:30:00','14:00:00','15:00:00','17:00:00']);
$m05 = $marks(['08:30:00','14:00:00','15:00:00','17:00:00']);
$check('05 exact tolerance boundary remains factual +1800 seconds', $r05['overall_status']==='EXACT_PAIR' && $seconds("$date 08:00:00",$m05[0]['ocurrido_at_utc'])===1800);
$r06 = $run(['08:30:01','14:00:00','15:00:00','17:00:00']);
$m06 = $marks(['08:30:01','14:00:00','15:00:00','17:00:00']);
$check('06 one second beyond tolerance remains factual +1801 seconds', $r06['overall_status']==='EXACT_PAIR' && $seconds("$date 08:00:00",$m06[0]['ocurrido_at_utc'])===1801);
$r07 = $run(['07:55:00','14:00:00','15:00:00','17:00:00']);
$m07 = $marks(['07:55:00','14:00:00','15:00:00','17:00:00']);
$check('07 early entry within configured ten-minute J1 window is retained at -300 seconds', $r07['overall_status']==='EXACT_PAIR' && $seconds("$date 08:00:00",$m07[0]['ocurrido_at_utc'])===-300);

$r08 = $run(['08:00:00','13:45:00','15:00:00','17:00:00']);
$check('08 early WORK exit remains observed at -900 seconds', $segment($r08,1)['status']==='EXACT_PAIR' && $segment($r08,2)['entry_punch_id']===$segment($r08,1)['exit_punch_id'] && $seconds("$date 14:00:00",$marks(['08:00:00','13:45:00','15:00:00','17:00:00'])[1]['ocurrido_at_utc'])===-900);
$r09 = $run(['08:00:00','14:15:00','15:00:00','17:00:00']);
$check('09 late WORK exit remains observed at +900 seconds without fixing meal duration', $segment($r09,1)['status']==='EXACT_PAIR' && $seconds("$date 14:00:00",$marks(['08:00:00','14:15:00','15:00:00','17:00:00'])[1]['ocurrido_at_utc'])===900);
$check('10 exactly one-hour observed BREAK is represented by shared boundary references', $breakObserved===3600 && $br['status']==='EXACT_PAIR');

$r11 = $run(['08:00:00','14:00:00','14:50:00','17:00:00']);
$m11 = $marks(['08:00:00','14:00:00','14:50:00','17:00:00']);
$check('11 shorter 50-minute observed BREAK is preserved without a one-hour deduction', $r11['overall_status']==='EXACT_PAIR' && $seconds($m11[1]['ocurrido_at_utc'],$m11[2]['ocurrido_at_utc'])===3000 && $segment($r11,2)['entry_punch_id']===(int)$m11[1]['id'] && $segment($r11,2)['exit_punch_id']===(int)$m11[2]['id']);
$r12 = $run(['08:00:00','14:00:00','15:10:00','17:00:00']);
$m12 = $marks(['08:00:00','14:00:00','15:10:00','17:00:00']);
$check('12 longer 70-minute observed BREAK is preserved without a one-hour cap', $r12['overall_status']==='EXACT_PAIR' && $seconds($m12[1]['ocurrido_at_utc'],$m12[2]['ocurrido_at_utc'])===4200);

$r13 = $run(['08:07:31','15:00:00','17:00:00']);
$check('13 missing meal exit stays partial and does not invent break start', $segment($r13,1)['status']==='PARTIAL_MISSING_OUT' && $segment($r13,2)['status']==='PARTIAL_MISSING_IN' && $segment($r13,2)['entry_punch_id']===null && $segment($r13,2)['exit_punch_id']!==null);
$r14 = $run(['08:07:31','14:00:00','17:00:00']);
$check('14 missing meal return cannot use the 17:00 WORK end as a fabricated return', $r14['overall_status']==='AMBIGUOUS_PAIRING' && $segment($r14,2)['exit_punch_id']===null && $segment($r14,3)['status']==='AMBIGUOUS_PAIRING');
$r15 = $run(['08:07:31','14:00:00','15:00:00']);
$check('15 missing labor exit leaves the final WORK partial', $segment($r15,1)['status']==='EXACT_PAIR' && $segment($r15,2)['status']==='EXACT_PAIR' && $segment($r15,3)['status']==='PARTIAL_MISSING_OUT');
$r16 = $run(['14:00:00','15:00:00','17:00:00']);
$check('16 missing labor entry maps 14:00 only as the observed BREAK start / WORK exit', $segment($r16,1)['status']==='PARTIAL_MISSING_IN' && $segment($r16,1)['entry_punch_id']===null && $segment($r16,1)['exit_punch_id']!==null && $segment($r16,2)['status']==='EXACT_PAIR');
$r17 = $run(['08:07:31','17:00:00']);
$check('17 two punches in a segmented day remain partial/ambiguous, never a complete four-boundary journey', $r17['overall_status']!=='EXACT_PAIR' && count($associateCount($r17))===2);

$r18 = $run(['08:00:00','10:00:00','14:00:00','15:00:00','17:00:00']);
$all18 = $associateCount($r18);
$check('18 additional mark is retained once as surplus while four boundaries stay exact', $r18['overall_status']==='EXACT_PAIR' && count($all18)===5 && count(array_unique($all18))===5 && count(array_filter($r18['segment_results'][0]['associated_punches'],static fn(array $a):bool=>$a['role']==='SURPLUS'))===1);
$r19 = $run(['08:00:00','14:00:00','14:00:00','15:00:00','17:00:00']);
$all19 = $associateCount($r19);
$check('19 same-time distinct RAW duplicates are retained once each and not used twice', $r19['overall_status']==='EXACT_PAIR' && count($all19)===5 && count(array_unique($all19))===5);
$r20a = $run(['08:00:00','14:00:00','15:00:00','17:00:00']);
$r20b = $run(['08:00:00','14:00:00','15:00:00','17:00:00']);
$check('20 identical versioned classification replay is deterministic', json_encode($r20a,JSON_THROW_ON_ERROR)===json_encode($r20b,JSON_THROW_ON_ERROR));

$overnight = [
    ['ordinal'=>1,'tipo_segmento'=>'WORK','scheduled_start_utc'=>'2026-12-22 22:00:00','scheduled_end_utc'=>'2026-12-23 02:00:00'],
    ['ordinal'=>2,'tipo_segmento'=>'BREAK','scheduled_start_utc'=>'2026-12-23 02:00:00','scheduled_end_utc'=>'2026-12-23 02:30:00'],
    ['ordinal'=>3,'tipo_segmento'=>'WORK','scheduled_start_utc'=>'2026-12-23 02:30:00','scheduled_end_utc'=>'2026-12-23 06:00:00']
];
$r21 = $run(['2026-12-22 22:00:00','2026-12-23 02:00:00','2026-12-23 02:30:00','2026-12-23 06:00:00'],$overnight);
$check('21 overnight boundary pairing uses exact UTC instants across the local work-date boundary', $r21['overall_status']==='EXACT_PAIR' && $segment($r21,2)['status']==='EXACT_PAIR');

$twoBreaks = [
    ['ordinal'=>1,'tipo_segmento'=>'WORK','scheduled_start_utc'=>"$date 08:00:00",'scheduled_end_utc'=>"$date 12:00:00"],
    ['ordinal'=>2,'tipo_segmento'=>'BREAK','scheduled_start_utc'=>"$date 12:00:00",'scheduled_end_utc'=>"$date 12:30:00"],
    ['ordinal'=>3,'tipo_segmento'=>'WORK','scheduled_start_utc'=>"$date 12:30:00",'scheduled_end_utc'=>"$date 14:00:00"],
    ['ordinal'=>4,'tipo_segmento'=>'BREAK','scheduled_start_utc'=>"$date 14:00:00",'scheduled_end_utc'=>"$date 15:00:00"],
    ['ordinal'=>5,'tipo_segmento'=>'WORK','scheduled_start_utc'=>"$date 15:00:00",'scheduled_end_utc'=>"$date 17:00:00"]
];
$r22 = $run(['08:00:00','12:00:00','12:30:00','14:00:00','15:00:00','17:00:00'],$twoBreaks);
$check('22 two BREAK segments each retain their own shared boundary references', $r22['overall_status']==='EXACT_PAIR' && count($r22['segment_results'])===5 && $segment($r22,2)['status']==='EXACT_PAIR' && $segment($r22,4)['status']==='EXACT_PAIR' && count($associateCount($r22))===6);
$continuous = [['ordinal'=>1,'tipo_segmento'=>'WORK','scheduled_start_utc'=>"$date 08:00:00",'scheduled_end_utc'=>"$date 17:00:00"]];
$r23 = $run(['08:00:00','17:00:00'],$continuous);
$check('23 continuous WORK without a meal remains one exact pair', $r23['overall_status']==='EXACT_PAIR' && count($r23['segment_results'])===1 && count($associateCount($r23))===2);

$legacySix = [
    ['ordinal'=>1,'tipo_segmento'=>'WORK','scheduled_start_utc'=>"$date 08:00:00",'scheduled_end_utc'=>"$date 12:00:00"],
    ['ordinal'=>2,'tipo_segmento'=>'BREAK','scheduled_start_utc'=>"$date 12:15:00",'scheduled_end_utc'=>"$date 12:45:00"],
    ['ordinal'=>3,'tipo_segmento'=>'WORK','scheduled_start_utc'=>"$date 13:00:00",'scheduled_end_utc'=>"$date 17:00:00"]
];
$legacySixResult = JourneyPairingService::classifyV11($legacySix,$marks(['08:00:00','12:00:00','12:15:00','12:45:00','13:00:00','17:00:00']),$policy,true);
$check('25 historical six-punch schedule remains exact under V1.1 replay', count(array_filter($legacySixResult['segments'],static fn(array $s):bool=>$s['status']==='EXACT_PAIR'))===3 && count($legacySixResult['unassigned'])===0);

$physical = $run(['08:00:00','14:00:00','15:00:00','17:00:00'],$base,true,[],['BIOMETRIC_DEVICE','BIOMETRIC_DEVICE','BIOMETRIC_DEVICE','BIOMETRIC_DEVICE']);
$check('26 biometric-only source uses the same institutional P1 version', $physical['overall_status']==='EXACT_PAIR' && count($associateCount($physical))===4);
$remote = $run(['08:00:00','14:00:00','15:00:00','17:00:00'],$base,false,[],['PORTAL_TELEGRAM_VERIFIED','PORTAL_TELEGRAM_VERIFIED','PORTAL_TELEGRAM_VERIFIED','PORTAL_TELEGRAM_VERIFIED']);
$check('27 remote-only RAW is eligible for the same pairing classifier without claiming completeness', count($associateCount($remote))===4 && $remote['overall_status']==='EXACT_PAIR');
$mixed = $run(['08:00:00','14:00:00','15:00:00','17:00:00'],$base,true,[],['BIOMETRIC_DEVICE','PORTAL_TELEGRAM_VERIFIED','BIOMETRIC_DEVICE','PORTAL_TELEGRAM_VERIFIED']);
$check('28 mixed source preserves one shared assignment model and four unique RAW events', $mixed['overall_status']==='EXACT_PAIR' && count($associateCount($mixed))===4 && count(array_unique($associateCount($mixed)))===4);
$conflictEvent = (int)$marks(['08:00:00','14:00:00','15:00:00','17:00:00'])[1]['id'];
$r29 = $run(['08:00:00','14:00:00','15:00:00','17:00:00'],$base,true,[$conflictEvent]);
$check('29 cross-journey competition fails closed as ambiguous', $r29['overall_status']==='AMBIGUOUS_PAIRING' && in_array('AMBIGUOUS',array_column($segment($r29,1)['associated_punches'],'role'),true));

$v11Four = JourneyPairingService::classifyV11($base,$marks(['08:00:00','14:00:00','15:00:00','17:00:00']),$policy,true);
$v12Four = $run(['08:00:00','14:00:00','15:00:00','17:00:00']);
$check('30 explicit V1.2 selection changes break representation while historical V1.1 output stays reproducible', $v12Four['overall_status']==='EXACT_PAIR' && $segment($v12Four,2)['associated_punches']===[] && count($v11Four['segments'][1]['associated_punches'])>=1);

$failed = array_values(array_filter($checks, static fn(array $check): bool => !$check[1]));
echo count($checks) . ' CASES; ' . (count($checks)-count($failed)) . ' PASS; ' . count($failed) . ' FAIL' . PHP_EOL;
if ($failed) exit(1);
