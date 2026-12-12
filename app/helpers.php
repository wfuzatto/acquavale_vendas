<?php
declare(strict_types=1);

use AcquaVale\Database;

function db(): PDO { return Database::connection(); }

function e(?string $v): string {
    return htmlspecialchars((string)$v, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8');
}

function money(float|string|int $v): string {
    return 'R$ '.number_format((float)$v, 2, ',', '.');
}

function base_path(): string {
    $path=trim((string)cfg('app.base_path',''));
    if ($path==='' || $path==='/') return '';
    return '/'.trim($path,'/');
}

function url(string $path=''): string {
    $path='/'.ltrim($path,'/');
    return base_path().($path==='/' ? '/' : $path);
}

function absolute_url(string $path=''): string {
    $base=rtrim((string)cfg('app.url',''),'/');
    if ($base==='') return url($path);
    return $base.'/'.ltrim($path,'/');
}

function csrf_token(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf']=bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}

function csrf_validate(): void {
    $token=$_POST['_csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!is_string($token) || !hash_equals($_SESSION['csrf'] ?? '', $token)) {
        http_response_code(419);
        exit('Sessão expirada. Atualize a página e tente novamente.');
    }
}

function redirect(string $target): never {
    header('Location: '.$target);
    exit;
}

function random_code(string $prefix='AQV'): string {
    return $prefix.'-'.strtoupper(bin2hex(random_bytes(5)));
}

function api_bearer(): ?string {
    $h=$_SERVER['HTTP_AUTHORIZATION'] ?? '';
    return preg_match('/Bearer\s+(.+)/i',$h,$m) ? trim($m[1]) : null;
}

function require_api_key(): void {
    $expected=(string)cfg('api.key','');
    $provided=api_bearer() ?? ($_SERVER['HTTP_X_API_KEY'] ?? '');
    if ($expected==='' || $provided==='' || !hash_equals($expected,$provided)) {
        json_response(['ok'=>false,'error'=>'unauthorized'],401);
    }
}

function json_input(): array {
    $raw=file_get_contents('php://input') ?: '';
    if ($raw==='') return $_POST;
    $d=json_decode($raw,true);
    return is_array($d) ? $d : $_POST;
}

function json_response(array $data,int $status=200): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    exit;
}

function normalize_document(string $v): string {
    return strtoupper(preg_replace('/[^A-Za-z0-9]/','',$v) ?? '');
}

function client_ip(): string {
    return $_SERVER['REMOTE_ADDR'] ?? 'unknown';
}

function reservation_guest_count(array $reservation): int {
    $explicit=(int)preg_replace('/[^0-9]/','',(string)($reservation['guest_count']??''));
    if ($explicit>0) return $explicit;
    $adults=(int)preg_replace('/[^0-9]/','',(string)($reservation['adults']??''));
    $children=(int)preg_replace('/[^0-9]/','',(string)($reservation['children']??''));
    return max(0,$adults+$children);
}

function reservation_date(mixed $value): ?DateTimeImmutable {
    $raw=trim((string)$value);
    foreach (['!Y-m-d','!d/m/Y','!Y-m-d H:i:s'] as $format) {
        $date=DateTimeImmutable::createFromFormat($format,$format==='!Y-m-d H:i:s' ? $raw : substr($raw,0,10));
        $errors=DateTimeImmutable::getLastErrors();
        if ($date && ($errors===false || (is_array($errors) && $errors['warning_count']===0 && $errors['error_count']===0))) return $date;
    }
    return null;
}

function reservation_nights(array $reservation): int {
    $checkin=reservation_date($reservation['checkin_date']??'');
    $checkout=reservation_date($reservation['checkout_date']??'');
    if (!$checkin || !$checkout || $checkout <= $checkin) return 1;
    return max(1,(int)$checkin->diff($checkout)->days);
}

function reservation_state(array $reservation): string {
    $checkin=reservation_date($reservation['checkin_date']??'');
    $checkout=reservation_date($reservation['checkout_date']??'');
    if (!$checkin || !$checkout || $checkout <= $checkin) return 'invalid_dates';
    $today=new DateTimeImmutable('today');
    if ($checkout <= $today) return 'expired';
    if ($checkin > $today) return 'future';
    return 'active';
}

function reservation_remaining_nights(array $reservation): int {
    $checkin=reservation_date($reservation['checkin_date']??'');
    $checkout=reservation_date($reservation['checkout_date']??'');
    if (!$checkin || !$checkout || $checkout <= $checkin || reservation_state($reservation)==='expired') return 0;
    $today=new DateTimeImmutable('today');
    $start=$checkin>$today ? $checkin : $today;
    return max(0,(int)$start->diff($checkout)->days);
}

function reservation_ticket_capacity(array $reservation): int {
    return reservation_guest_count($reservation)*reservation_remaining_nights($reservation);
}

function product_requires_admission(array $product): bool {
    return ($product['product_type']??'')==='ticket' || (int)($product['requires_visitor']??0)===1;
}

function validate_reservation_cart_capacity(array $reservation,array $products,array $quantities): void {
    $capacity=reservation_ticket_capacity($reservation);
    if ($capacity<1) {
        throw new RuntimeException('A reserva não retornou quantidade de pessoas e período válidos.');
    }
    if (isset($reservation['available_ticket_days'])) {
        $capacity=min($capacity,max(0,(int)$reservation['available_ticket_days']));
        if ($capacity<1) throw new RuntimeException('A reserva não possui saldo de ingressos. Verifique os pedidos já pagos ou aguardando pagamento.');
    }
    $days=0;
    foreach ($quantities as $id=>$quantity) {
        $product=$products[$id]??null;
        if (!$product) throw new RuntimeException('Um dos produtos selecionados não está disponível.');
        if (product_requires_admission($product)) {
            $duration=max(1,(int)($product['duration_days']??1));
            $days+=(int)$quantity*$duration;
        }
    }
    if ($days>$capacity) {
        throw new RuntimeException('A quantidade de ingressos excede o limite da reserva de '.$capacity.' dias-pessoa.');
    }
}
