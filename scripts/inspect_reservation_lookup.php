<?php
declare(strict_types=1);
// Read-only diagnostic. Never print tokens, credentials or guest details.
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require dirname(__DIR__).'/config/bootstrap.php';
if (in_array($argv[1]??'',['--normalized','--availability'],true)) {
    foreach (array_slice($argv,2) as $query) {
        try {
            $result=(new AcquaVale\ExpressoReservationService())->lookup($query);
            if ($argv[1]==='--availability') {
                echo json_encode([
                    'reservation_code'=>$result['reservation_code'],
                    'checkin_date'=>$result['checkin_date'],
                    'checkout_date'=>$result['checkout_date'],
                    'guest_count'=>reservation_guest_count($result),
                    'nights'=>reservation_nights($result),
                    'days_remaining'=>reservation_remaining_nights($result),
                    'ticket_capacity'=>reservation_ticket_capacity($result),
                ],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\n";
                continue;
            }
            echo json_encode(array_intersect_key($result,array_flip([
                'reservation_id','reservation_code','reservation_locator','lookup_code',
            ])),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\n";
        } catch (RuntimeException $e) {
            fwrite(STDERR,$e->getMessage()."\n");
            exit(1);
        }
    }
    exit;
}
function probePost(string $url,array $input): array {
    $ch=curl_init($url);
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,
        CURLOPT_POSTFIELDS=>json_encode($input),CURLOPT_HTTPHEADER=>['Content-Type: application/json'],
        CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>20,CURLOPT_FOLLOWLOCATION=>false]);
    $body=curl_exec($ch);
    $http=curl_getinfo($ch,CURLINFO_HTTP_CODE);
    $errno=curl_errno($ch);
    curl_close($ch);
    return ['http'=>$http,'curl_errno'=>$errno,'data'=>json_decode((string)$body,true)];
}
$token=probePost((string)cfg('expresso.token_url'),[
    'cpf'=>(string)(cfg('expresso.cpf')?:cfg('expresso.user')),
    'password'=>(string)cfg('expresso.password')]);
if (!is_string($token['data']['token']??null) || trim($token['data']['token'])==='') {
    echo json_encode(['authentication'=>'failed','http'=>$token['http'],'curl_errno'=>$token['curl_errno']]);
    exit(1);
}
$field=getenv('AQV_PROBE_LOOKUP_FIELD')?:'numero_reserva';
if (!in_array($field,['numero_reserva','numero_localizador'],true)) exit(2);
foreach (array_slice($argv,1) as $query) {
    $response=probePost((string)cfg('expresso.reservation_url'),['token'=>$token['data']['token'],$field=>$query]);
    $raw=$response['data'];
    $data=is_array($raw) ? ($raw['data']??$raw['reserva']??$raw) : [];
    $identifiers=[];
    $occupancy=[];
    if (is_array($data)) foreach ($data as $key=>$value) {
        if (in_array($key,['qt_pessoas','adultos','adults','numero_adultos','criancas','children','numero_criancas','guest_count','total_hospedes'],true)
            && (is_scalar($value) || $value===null)) $occupancy[$key]=$value;
        if (in_array($key,['reserva_id','reservation_id','id','numero_reserva','numero_localizador','reservation_code','reserva','reservation','codigo','code','num_reserva','numero_reserva_externo','reserva_externa','numero_reserva_hotel'],true)
            && is_scalar($value)) $identifiers[$key]=$value;
    }
    echo json_encode(['query'=>$query,'field'=>$field,'http'=>$response['http'],'curl_errno'=>$response['curl_errno'],
        'response_keys'=>is_array($raw)?array_keys($raw):[],
        'data_keys'=>is_array($data)?array_keys($data):[],
        'identifiers'=>$identifiers,'occupancy'=>$occupancy],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\n";
}
