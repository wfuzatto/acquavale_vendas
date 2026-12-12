<?php
declare(strict_types=1);
// Isolated tests: no config.local.php, real reservations, payments or devices.
require dirname(__DIR__).'/app/AccessCredential.php';
require dirname(__DIR__).'/app/TicketDeliveryService.php';
date_default_timezone_set('America/Sao_Paulo');
use AcquaVale\AccessCredential;
use AcquaVale\TicketDeliveryService;

$passed=0;
function check(bool $condition,string $name): void {
    global $passed;
    if (!$condition) throw new RuntimeException('FAIL: '.$name);
    $passed++;
}
function rejects(array $qr,array $ticket,DateTimeImmutable $now,string $name): void {
    try { AccessCredential::validate($qr,$ticket,$now); }
    catch (RuntimeException) { check(true,$name); return; }
    throw new RuntimeException('FAIL: accepted '.$name);
}
$now=new DateTimeImmutable('2030-10-25T12:00:00-03:00');
$ticket=['valid_from'=>'2030-10-25','valid_to'=>'2030-10-26'];
$qr=['source'=>'hikcentral','format'=>'payload','value'=>'EXACT-CREDENTIAL-012345',
    'valid_from'=>'2030-10-25T00:00:00-03:00','valid_until'=>'2030-10-27T00:00:00-03:00',
    'devices_confirmed'=>true,'reader_ids'=>['READER-01']];
check(AccessCredential::validate($qr,$ticket,$now)['value']===$qr['value'],'preserve exact Hik payload');
foreach ([['source'=>'local'],['devices_confirmed'=>false],['reader_ids'=>[]],['value'=>''],
    ['format'=>'url','value'=>'https://example.org/qr'],['format'=>'png_base64','value'=>'not-an-image'],
    ['valid_until'=>'2030-10-25T11:00:00-03:00'],['valid_until'=>'2030-10-28T00:00:00-03:00'],
    ['valid_from'=>'2030-10-24T00:00:00-03:00'],['valid_from'=>'2030-02-30T00:00:00-03:00']
] as $index=>$override) rejects(array_replace($qr,$override),$ticket,$now,'invalid credential '.$index);
$row=$ticket+['order_status'=>'paid','status'=>'active','integration_state'=>'confirmed',
    'hcp_visitor_id'=>'123','confirmed_at'=>'2030-10-25 12:00:00','qr_credential'=>json_encode($qr)];
check(AccessCredential::deliverable($row,$now)!==null,'confirmed deliverable');
foreach ([['qr_credential'=>null],['integration_state'=>'syncing'],['status'=>'blocked'],
    ['status'=>'used'],['order_status'=>'refunded'],['hcp_visitor_id'=>null],['confirmed_at'=>null],
    ['qr_credential'=>'broken json']] as $index=>$override) {
    check(AccessCredential::deliverable(array_replace($row,$override),$now)===null,'withhold '.$index);
}
check(AccessCredential::deliverable($row,new DateTimeImmutable($qr['valid_until']))===null,'expiry boundary');
check(AccessCredential::deliverable($row,new DateTimeImmutable('2030-10-24'))!==null,'future ticket available for delivery');

// A real PNG byte stream, built without GD. Never encode the base64 string as QR text.
function chunk(string $type,string $data): string { return pack('N',strlen($data)).$type.$data.pack('N',crc32($type.$data)); }
$png="\x89PNG\r\n\x1a\n".chunk('IHDR',pack('NNCCCCC',32,32,8,2,0,0,0))
    .chunk('IDAT',gzcompress(str_repeat("\0".str_repeat("\xff",32*3),32))).chunk('IEND','');
$imageQr=array_replace($qr,['format'=>'png_base64','value'=>base64_encode($png)]);
check(AccessCredential::validate($imageQr,$ticket,$now)['value']===base64_encode($png),'image returned unchanged');

// Query delivery end-to-end against an isolated in-memory database.
$pdo=new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);
function db(): PDO { return $GLOBALS['pdo']; }
function cfg(string $path,mixed $default=null): mixed { return $default; }
$pdo->exec('CREATE TABLE acquavale_vendas_orders(id INTEGER PRIMARY KEY,order_code TEXT,status TEXT)');
$pdo->exec('CREATE TABLE acquavale_vendas_tickets(id INTEGER PRIMARY KEY,order_id INTEGER,ticket_code TEXT,status TEXT,valid_from TEXT,valid_to TEXT)');
$pdo->exec('CREATE TABLE acquavale_vendas_ticket_integrations(ticket_id INTEGER,consumer TEXT,state TEXT,hcp_visitor_id TEXT,confirmed_at TEXT,qr_credential TEXT)');
$pdo->exec("INSERT INTO acquavale_vendas_orders VALUES(1,'PED-TEST','paid')");
$pdo->exec("INSERT INTO acquavale_vendas_tickets VALUES(1,1,'AQV-TEST','active','2030-10-25','2030-10-26')");
$service=new TicketDeliveryService();
check($service->forOrder('PED-TEST')['tickets'][0]['qr']===null,'paid without integration exposes no QR');
$pdo->prepare('INSERT INTO acquavale_vendas_ticket_integrations VALUES(1,?,?,?,?,?)')
    ->execute(['vale-visitor','confirmed','123','2030-10-25 12:00:00',json_encode($qr)]);
check($service->forOrder('PED-TEST')['ready']===true,'confirmed credential delivered');
$pdo->exec("UPDATE acquavale_vendas_ticket_integrations SET consumer='other'");
check($service->forOrder('PED-TEST')['ready']===false,'wrong consumer cannot release');
$pdo->exec("UPDATE acquavale_vendas_ticket_integrations SET consumer='vale-visitor'");
$pdo->exec("UPDATE acquavale_vendas_orders SET status='refunded'");
check($service->forOrder('PED-TEST')['tickets'][0]['qr']===null,'refund removes QR');
check($service->forOrder('UNKNOWN')===null,'unknown order');
echo "PASS: {$passed} ticket delivery checks.\n";
