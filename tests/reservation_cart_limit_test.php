<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require dirname(__DIR__).'/config/bootstrap.php';
$reservation=['guest_count'=>1,'checkin_date'=>date('Y-m-d',strtotime('+1 day')),
    'checkout_date'=>date('Y-m-d',strtotime('+3 days'))];
$products=[
    1=>['product_type'=>'ticket','requires_visitor'=>1,'duration_days'=>1],
    2=>['product_type'=>'ticket','requires_visitor'=>1,'duration_days'=>2],
    3=>['product_type'=>'addon','requires_visitor'=>0,'duration_days'=>1],
    4=>['product_type'=>'ticket','requires_visitor'=>0,'duration_days'=>1],
];
$passed=0;
foreach ([[1=>1],[1=>2],[2=>1],[1=>1,3=>20],[1=>1,4=>1]] as $cart) {
    validate_reservation_cart_capacity($reservation,$products,$cart);
    $passed++;
}
foreach ([[1=>1,2=>1],[1=>3],[2=>2],[2=>1,4=>1]] as $cart) {
    try {
        validate_reservation_cart_capacity($reservation,$products,$cart);
    } catch (RuntimeException $e) {
        if (!str_contains($e->getMessage(),'excede')) throw $e;
        $passed++;
        continue;
    }
    throw new RuntimeException('Over-capacity cart was accepted');
}
$reservation['guest_count']=4;
$reservation['checkout_date']=date('Y-m-d',strtotime('+5 days'));
foreach ([[1=>16],[2=>8],[1=>8,2=>4]] as $cart) {
    validate_reservation_cart_capacity($reservation,$products,$cart); $passed++;
}
foreach ([[1=>17],[2=>9],[1=>9,2=>4]] as $cart) {
    try { validate_reservation_cart_capacity($reservation,$products,$cart); }
    catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'excede')) throw $e; $passed++; continue; }
    throw new RuntimeException('Over-capacity or over-guest-count cart was accepted');
}
$reservation['guest_count']=3;
$reservation['checkout_date']=date('Y-m-d',strtotime('+4 days'));
validate_reservation_cart_capacity($reservation,$products,[1=>3,2=>3]);
$passed++;
echo "PASS: {$passed} server-side reservation cart capacity checks.\n";
