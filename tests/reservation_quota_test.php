<?php
declare(strict_types=1);
// Isolated synthetic tests: no production database, reservations or payment.
require dirname(__DIR__).'/app/helpers.php';
require dirname(__DIR__).'/app/ReservationQuotaService.php';
date_default_timezone_set('America/Sao_Paulo');
use AcquaVale\ReservationQuotaService as Quota;
$passed=0;
function check(bool $value,string $label): void {
    global $passed;
    if (!$value) throw new RuntimeException($label);
    $passed++;
}
function rejects(callable $call,string $fragment): void {
    try { $call(); }
    catch (RuntimeException $e) { check(str_contains($e->getMessage(),$fragment),$e->getMessage()); return; }
    throw new RuntimeException('Expected rejection: '.$fragment);
}
$d1=date('Y-m-d',strtotime('+1 day'));
$d2=date('Y-m-d',strtotime('+2 days'));
$d3=date('Y-m-d',strtotime('+3 days'));
$r=['reservation_id'=>'123','reservation_code'=>'RES-TEST','guest_count'=>2,'checkin_date'=>$d1,'checkout_date'=>$d3];
$products=[1=>['product_type'=>'ticket','requires_visitor'=>1,'duration_days'=>1],
    2=>['product_type'=>'ticket','requires_visitor'=>1,'duration_days'=>2],
    3=>['product_type'=>'locker','requires_visitor'=>0,'duration_days'=>1]];
$a=['product_id'=>1,'document_type'=>'CPF','document_number'=>'TEST-A','entry_date'=>$d1];
$a2=array_replace($a,['entry_date'=>$d2]);
$b=array_replace($a,['document_number'=>'TEST-B']);
$b2=array_replace($b,['entry_date'=>$d2]);
$bMulti=array_replace($b,['product_id'=>2]);
Quota::validateAssignments($r,$products,[1=>2,2=>1],[$a,$a2,$bMulti]);
check(true,'Mixed ticket durations are allowed within the shared guest-day budget');
Quota::validateAssignments($r,$products,[1=>4],[$a,$a2,$b,$b2]);
check(true,'Four single-day tickets can cover two guests over two different days');
Quota::validateAssignments($r,$products,[2=>2],[array_replace($a,['product_id'=>2]),$bMulti]);
check(true,'Two two-day tickets must work');
rejects(fn()=>Quota::validateAssignments($r,$products,[1=>5],[]),'excede');
Quota::validateAssignments($r,$products,[1=>3],[$a,$a2,$b]);
check(true,'A mixed distribution may use more ticket units than guests when no guest exceeds their stay');
rejects(fn()=>Quota::validateAssignments($r,$products,[1=>2,2=>1],[$a,array_replace($a2,['document_number'=>'TEST-C']),$bMulti]),'hóspedes distintos');
rejects(fn()=>Quota::validateAssignments($r,$products,[1=>2],[$a,$a]),'já possui ingresso');
rejects(fn()=>Quota::validateAssignments($r,$products,[2=>2],[array_replace($a,['product_id'=>2]),array_replace($a,['product_id'=>2])]),'já possui ingresso');
rejects(fn()=>Quota::validateAssignments($r,$products,[1=>1],[$bMulti]),'carrinho');
rejects(fn()=>Quota::validateAssignments($r,$products,[1=>2],[$a]),'quantidade');
rejects(fn()=>Quota::validateAssignments($r,$products,[1=>1],[array_replace($a,['entry_date'=>$d3])]),'validade');
rejects(fn()=>Quota::validateAssignments($r,$products,[2=>1],[array_replace($bMulti,['entry_date'=>$d2])]),'validade');
rejects(fn()=>Quota::validateAssignments($r,$products,[1=>1],[array_replace($a,['entry_date'=>'2030-02-30'])]),'validade');
$holders=Quota::resolveHolders([$a,['product_id'=>1,'entry_date'=>$d2,'holder_ref'=>'0'],['product_id'=>2,'entry_date'=>$d1,'holder_ref'=>'1']]);
check($holders[1]['document_number']==='TEST-A' && $holders[2]['_holder_index']===0,'Reuse holder and uploaded photo through references');
check($holders[1]['entry_date']===$d2 && $holders[2]['product_id']===2,'Reuse must not overwrite ticket fields');
rejects(fn()=>Quota::resolveHolders([array_replace($a,['holder_ref'=>'0'])]),'inválido');
rejects(fn()=>Quota::resolveHolders([$a,['holder_ref'=>'999']]),'inválido');
rejects(fn()=>Quota::resolveHolders([$a,['holder_ref'=>[]]]),'inválido');

$old=['document_type'=>'CPF','document_number'=>'TEST-A','valid_from'=>$d1,'valid_to'=>$d2];
$available=Quota::withAvailability($r,[$old]);
check($available['ticket_capacity']===4 && $available['available_ticket_days']===2,'Previous tickets reduce remaining capacity');
Quota::validateAssignments($r,$products,[2=>1],[$bMulti],[$old]);
check(true,'Second purchase within remaining quota');
rejects(fn()=>Quota::validateAssignments($r,$products,[1=>1],[$a],[$old]),'já possui ingresso');
rejects(fn()=>Quota::validateAssignments($r,$products,[1=>3],[],[$old]),'excede');
Quota::validateAssignments($r,$products,[1=>2],[$b,array_replace($b2,['document_number'=>'TEST-C'])],[$old]);
check(true,'A previous purchase by a different guest does not prevent a new valid purchase within daily capacity');
$active=array_replace($r,['checkin_date'=>date('Y-m-d',strtotime('-1 day')),'checkout_date'=>$d1]);
$past=array_replace($old,['valid_from'=>date('Y-m-d',strtotime('-1 day')),'valid_to'=>date('Y-m-d',strtotime('-1 day'))]);
check(Quota::withAvailability($active,[$past])['available_ticket_days']===2,'Past visits do not consume the remaining-day quota again');

// Exercise the actual historical-ticket query, including canonical code/id aliases.
$pdo=new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE acquavale_vendas_orders(id INTEGER PRIMARY KEY,expresso_reservation_id TEXT,expresso_reservation_code TEXT,status TEXT)');
$pdo->exec('CREATE TABLE acquavale_vendas_visitors(id INTEGER PRIMARY KEY,document_type TEXT,document_number TEXT)');
$pdo->exec('CREATE TABLE acquavale_vendas_tickets(id INTEGER PRIMARY KEY,order_id INTEGER,visitor_id INTEGER,valid_from TEXT,valid_to TEXT,status TEXT)');
$pdo->exec("INSERT INTO acquavale_vendas_visitors VALUES (1,'CPF','TEST-A'),(2,'CPF','TEST-B')");
$pdo->exec("INSERT INTO acquavale_vendas_orders VALUES (1,'123','LEGACY','paid'),(2,'123','RES-TEST','pending_payment'),(3,'123','RES-TEST','cancelled'),(4,'123','RES-TEST','refunded'),(5,'999','OTHER','paid')");
$insert=$pdo->prepare('INSERT INTO acquavale_vendas_tickets VALUES (?,?,?,?,?,?)');
foreach ([1,2,3,4,5] as $id) $insert->execute([$id,$id,$id===2 ? 2 : 1,$d1,$d1,'active']);
$quota=new Quota($pdo);
$existing=$quota->existingTickets($r);
check(count($existing)===2,'Include paid and pending; exclude cancelled/refunded/unrelated reservations');
check($quota->availability($r)['available_ticket_days']===2,'Historical query feeds UI quota');
$insert->execute([6,1,1,$d2,$d2,'cancelled']);
check(count($quota->existingTickets($r))===2,'Cancelled ticket does not consume quota');
echo "PASS: {$passed} reservation quota, holder, dates and existing-order checks.\n";
