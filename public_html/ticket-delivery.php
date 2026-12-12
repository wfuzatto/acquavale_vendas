<?php
declare(strict_types=1);
require dirname(__DIR__).'/config/bootstrap.php';

if ($_SERVER['REQUEST_METHOD']!=='POST') json_response(['ok'=>false],405);
$input=json_input();
$csrf=$input['_csrf']??null;
$code=$input['order_code']??null;
if (!is_string($csrf) || !hash_equals($_SESSION['csrf']??'',$csrf) || !is_string($code)
    || empty($_SESSION['delivery_orders'][$code])) {
    json_response(['ok'=>false,'message'=>'Atualize a página do pedido para acompanhar seus ingressos.'],403);
}
session_write_close();
try {
    $delivery=(new AcquaVale\TicketDeliveryService())->forOrder($code);
    json_response($delivery??['ok'=>false],$delivery ? 200 : 404);
} catch (Throwable $e) {
    error_log('Ticket delivery unavailable');
    json_response(['ok'=>false,'message'=>'Não foi possível consultar a liberação. Tentaremos novamente.'],503);
}
