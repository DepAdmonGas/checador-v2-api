<?php
declare(strict_types=1);
// Test-only child: credentials and payload travel over its private stdin pipe.
$input=json_decode((string)fgets(STDIN),true,512,JSON_THROW_ON_ERROR);
if (!in_array($input['port']??0,[18091,18092],true)) throw new RuntimeException('LOOPBACK_PORT_REQUIRED');
echo "READY\n"; flush();
if (trim((string)fgets(STDIN))!=='GO') throw new RuntimeException('BARRIER_REQUIRED');
$ctx=stream_context_create(['http'=>['method'=>'POST','header'=>"Content-Type: application/json\r\nX-Device-Id: {$input['device']}\r\nX-Credential-Key: {$input['key']}\r\nAuthorization: Bearer {$input['secret']}\r\n",'content'=>json_encode($input['body'],JSON_THROW_ON_ERROR),'ignore_errors'=>true,'timeout'=>15]]);
$response=file_get_contents('http://127.0.0.1:'.$input['port'].'/api/v2/punch-events',false,$ctx);
preg_match('~^HTTP/\\S+ (\\d+)~',$http_response_header[0]??'',$m);
echo json_encode(['code'=>(int)($m[1]??0),'body'=>json_decode((string)$response,true)],JSON_THROW_ON_ERROR)."\n";
