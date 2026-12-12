<?php
declare(strict_types=1);

namespace AcquaVale;

use DateTimeImmutable;
use RuntimeException;
use Throwable;

final class OrderService
{
    public function create(array $payload, array $photos): array
    {
        $sessionReservation=$_SESSION['validated_reservation']??null;
        if (
            (bool)\cfg('reservation.bypass',false) &&
            (!is_array($sessionReservation) || trim((string)($sessionReservation['reservation_code']??''))==='')
        ) {
            $sessionReservation=(new ReservationService())->lookup('DEV-'.substr(session_id(),0,8));
            $_SESSION['validated_reservation']=$sessionReservation;
        }
        if (!is_array($sessionReservation) || trim((string)($sessionReservation['reservation_code']??''))==='') {
            throw new RuntimeException('Localize e valide sua reserva antes de iniciar a compra.');
        }

        // Double check server-side: nunca confia apenas no passo visual do navegador.
        $reservation=(new ReservationService())->lookup((string)$sessionReservation['reservation_code']);
        $_SESSION['validated_reservation']=$reservation;

        $cart = $payload['cart'] ?? [];
        if (is_string($cart)) {
            $cart = json_decode($cart, true) ?: [];
        }
        if (!is_array($cart) || !$cart) {
            throw new RuntimeException('Carrinho vazio.');
        }

        $normalized = [];
        foreach ($cart as $productId => $qty) {
            $productId = (int)$productId;
            if ((!is_int($qty) && !is_string($qty)) || filter_var($qty,FILTER_VALIDATE_INT)===false || (int)$qty<0) {
                throw new RuntimeException('Quantidade de ingressos inválida.');
            }
            $qty = (int)$qty;
            if ($productId > 0 && $qty > 0) {
                $normalized[$productId] = $qty;
            }
        }
        if (!$normalized) {
            throw new RuntimeException('Carrinho vazio.');
        }

        $placeholders = implode(',', array_fill(0, count($normalized), '?'));
        $stmt = \db()->prepare("SELECT * FROM acquavale_vendas_products WHERE id IN ($placeholders) AND active=1");
        $stmt->execute(array_keys($normalized));

        $products = [];
        foreach ($stmt->fetchAll() as $product) {
            $products[(int)$product['id']] = $product;
        }
        if (count($products) !== count($normalized)) {
            throw new RuntimeException('Um dos produtos selecionados não está disponível.');
        }

        $ticketUnits = 0;
        $subtotal = 0.0;
        foreach ($normalized as $id => $qty) {
            $subtotal += (float)$products[$id]['price'] * $qty;
            if (\product_requires_admission($products[$id])) {
                $ticketUnits += $qty;
            } elseif ($qty>20) {
                throw new RuntimeException('O limite de cada adicional é 20 unidades.');
            }
        }

        if ($ticketUnits < 1) {
            throw new RuntimeException('Adicione ao menos um ingresso para continuar.');
        }

        \validate_reservation_cart_capacity($reservation,$products,$normalized);

        $profiles=$payload['holders']??null;
        $assignments=$payload['assignments']??null;
        if (is_array($profiles) && is_array($assignments)) {
            $guestCount=\reservation_guest_count($reservation);
            $directGuestFlow=(string)($payload['direct_guest_flow']??'')==='1';
            if ($directGuestFlow && $ticketUnits>$guestCount) {
                throw new RuntimeException('Cada hóspede pode selecionar no máximo um ingresso.');
            }
            $legacyProfiles=!$directGuestFlow && array_is_list($profiles) && count($profiles)===$guestCount;
            if (count($assignments)!==$ticketUnits) {
                throw new RuntimeException('Vincule cada ingresso comprado a um hóspede e uma data.');
            }
            if (!$legacyProfiles && count($profiles)!==$ticketUnits) {
                throw new RuntimeException('Preencha os dados de cada hóspede que selecionou um ingresso.');
            }
            $profilesByGuest=[];
            foreach ($profiles as $guestIndex=>$profile) {
                if (!is_int($guestIndex) && (!is_string($guestIndex) || !ctype_digit($guestIndex))) {
                    throw new RuntimeException('Índice de hóspede inválido.');
                }
                $guestIndex=(int)$guestIndex;
                if ($guestIndex<0 || $guestIndex>=$guestCount || isset($profilesByGuest[$guestIndex])) {
                    throw new RuntimeException('Índice de hóspede inválido.');
                }
                if (!is_array($profile)
                    || trim((string)($profile['first_name']??''))===''
                    || trim((string)($profile['last_name']??''))===''
                    || !filter_var(trim((string)($profile['email']??'')),FILTER_VALIDATE_EMAIL)
                    || trim((string)($profile['phone']??''))===''
                    || \normalize_document((string)($profile['document_number']??''))===''
                    || !in_array(strtoupper((string)($profile['document_type']??'')),['CPF','RG','CNH'],true)
                    || !in_array(strtolower((string)($profile['sex']??'')),['feminino','masculino','outro','nao_informado'],true)) {
                    throw new RuntimeException('Há dados incompletos ou inválidos no cadastro de um hóspede.');
                }
                $profilesByGuest[$guestIndex]=$profile;
            }
            $visitors=[];
            $assignedGuests=[];
            foreach ($assignments as $assignmentIndex=>$assignment) {
                if (!is_array($assignment)) throw new RuntimeException('Vínculo de ingresso inválido.');
                if ($legacyProfiles) {
                    $holder=$assignment['holder_ref']??null;
                    if (!is_scalar($holder)
                        || filter_var($holder,FILTER_VALIDATE_INT)===false
                        || (int)$holder<0 || !isset($profilesByGuest[(int)$holder])) {
                        throw new RuntimeException('Selecione um hóspede válido para cada ingresso.');
                    }
                    $holder=(int)$holder;
                } else {
                    if ((!is_int($assignmentIndex) && (!is_string($assignmentIndex) || !ctype_digit($assignmentIndex)))
                        || (int)$assignmentIndex<0 || (int)$assignmentIndex>=$guestCount
                        || !isset($profilesByGuest[(int)$assignmentIndex])
                        || (int)($assignment['holder_ref']??-1)!==(int)$assignmentIndex
                        || isset($assignedGuests[(int)$assignmentIndex])) {
                        throw new RuntimeException('O ingresso deve permanecer vinculado ao hóspede que o selecionou.');
                    }
                    $holder=(int)$assignmentIndex;
                }
                $assignedGuests[$holder]=true;
                $visitor=$profilesByGuest[$holder];
                $visitor['product_id']=$assignment['product_id']??null;
                $visitor['entry_date']=$assignment['entry_date']??'';
                $visitor['_holder_index']=$holder;
                $visitors[]=$visitor;
            }
        } else {
            $visitors = $payload['visitors'] ?? [];
            if (!is_array($visitors) || count($visitors) !== $ticketUnits) {
                throw new RuntimeException('Preencha o cadastro completo dos hóspedes e vincule cada ingresso.');
            }
            $visitors=ReservationQuotaService::resolveHolders($visitors);
        }
        ReservationQuotaService::validateAssignments($reservation,$products,$normalized,$visitors);

        $termsAccepted = (string)($payload['terms_accepted'] ?? '') === '1';
        $biometricConsent = (string)($payload['biometric_consent'] ?? '') === '1';
        if (!$termsAccepted) {
            throw new RuntimeException('É necessário aceitar as regras de compra e utilização.');
        }
        if (!$biometricConsent) {
            throw new RuntimeException('É necessário autorizar o uso das fotos para identificação e controle de acesso.');
        }

        $buyerEmail = trim((string)($payload['buyer_email'] ?? ''));
        $buyerPhone = trim((string)($payload['buyer_phone'] ?? ''));
        if (!filter_var($buyerEmail, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('E-mail principal inválido.');
        }
        if ($buyerPhone === '') {
            throw new RuntimeException('Telefone principal obrigatório.');
        }

        $pdo = \db();
        $savedFiles = [];
        $quota=new ReservationQuotaService($pdo);
        $lockKey=null;

        try {
            $lockKey=$quota->lock($reservation);
            $pdo->beginTransaction();
            $existing=$quota->existingTickets($reservation);
            ReservationQuotaService::validateAssignments($reservation,$products,$normalized,$visitors,$existing);

            $orderCode = \random_code('PED');
            $stmt = $pdo->prepare(
                "INSERT INTO acquavale_vendas_orders
                (order_code,buyer_email,buyer_phone,
                 expresso_reservation_id,expresso_reservation_code,expresso_guest_name,expresso_guest_cpf,
                 expresso_checkin_date,expresso_checkout_date,expresso_adults,expresso_children,expresso_uh,
                 expresso_reservation_snapshot,reservation_verified_at,
                 status,payment_status,subtotal,total,integration_status,created_at,updated_at)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,NOW(),'pending_payment','pending',?,?,'not_ready',NOW(),NOW())"
            );
            $stmt->execute([
                $orderCode,
                $buyerEmail,
                $buyerPhone,
                $reservation['reservation_id']??null,
                $reservation['reservation_code']??null,
                $reservation['guest_name']??null,
                $reservation['guest_cpf']??null,
                $reservation['checkin_date']??null,
                $reservation['checkout_date']??null,
                $reservation['adults']??null,
                $reservation['children']??null,
                $reservation['uh']??null,
                json_encode($reservation,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
                $subtotal,
                $subtotal,
            ]);
            $orderId = (int)$pdo->lastInsertId();

            foreach ($normalized as $productId => $qty) {
                $product = $products[$productId];
                $stmt = $pdo->prepare(
                    "INSERT INTO acquavale_vendas_order_items
                    (order_id,product_id,product_name,unit_price,quantity,ncm,cest,created_at)
                    VALUES (?,?,?,?,?,?,?,NOW())"
                );
                $stmt->execute([
                    $orderId,
                    $productId,
                    $product['name'],
                    $product['price'],
                    $qty,
                    $product['ncm'],
                    $product['cest'],
                ]);
            }

            $savedVisitors=[];
            foreach ($visitors as $index => $visitor) {
                $productId = (int)($visitor['product_id'] ?? 0);
                if (!isset($products[$productId]) || !\product_requires_admission($products[$productId])) {
                    throw new RuntimeException('Ingresso inválido no cadastro de uma das pessoas.');
                }

                $product = $products[$productId];
                $firstName = trim((string)($visitor['first_name'] ?? ''));
                $lastName = trim((string)($visitor['last_name'] ?? ''));
                $email = trim((string)($visitor['email'] ?? ''));
                $phone = trim((string)($visitor['phone'] ?? ''));
                $entryDateRaw = trim((string)($visitor['entry_date'] ?? ''));
                $documentType = strtoupper(trim((string)($visitor['document_type'] ?? 'CPF')));
                $documentNumber = \normalize_document((string)($visitor['document_number'] ?? ''));
                $sex = strtolower(trim((string)($visitor['sex'] ?? 'nao_informado')));

                if (
                    $firstName === '' ||
                    $lastName === '' ||
                    !filter_var($email, FILTER_VALIDATE_EMAIL) ||
                    $phone === '' ||
                    $documentNumber === ''
                ) {
                    throw new RuntimeException('Há um cadastro de pessoa incompleto.');
                }

                if (!in_array($documentType, ['CPF', 'RG', 'CNH'], true)) {
                    throw new RuntimeException('Tipo de documento inválido.');
                }

                if (!in_array($sex, ['feminino', 'masculino', 'outro', 'nao_informado'], true)) {
                    throw new RuntimeException('Sexo inválido.');
                }

                $entryDate = DateTimeImmutable::createFromFormat('!Y-m-d', $entryDateRaw);
                if (!$entryDate || $entryDate->format('Y-m-d') !== $entryDateRaw) {
                    throw new RuntimeException('Data de entrada inválida.');
                }
                if ($entryDate < new DateTimeImmutable('today')) {
                    throw new RuntimeException('A data de entrada não pode estar no passado.');
                }

                $reservationCheckin=\reservation_date($reservation['checkin_date']??'');
                $reservationCheckout=\reservation_date($reservation['checkout_date']??'');
                $today=new DateTimeImmutable('today');
                $days=max(1,(int)$product['duration_days']);
                $allowedStart=$reservationCheckin && $reservationCheckin>$today ? $reservationCheckin : $today;
                $latestEntry=$reservationCheckout ? $reservationCheckout->modify('-'.$days.' days') : null;
                if (!$reservationCheckin || !$reservationCheckout || $entryDate<$allowedStart || !$latestEntry || $entryDate>$latestEntry) {
                    throw new RuntimeException('A data de entrada deve ficar dentro do periodo da reserva e o ingresso deve terminar ate o checkout.');
                }

                $identity=$documentType.':'.$documentNumber;
                if (isset($savedVisitors[$identity])) {
                    $visitorId=$savedVisitors[$identity];
                } else {
                    $photoPath = $this->storePhoto($photos, (int)$visitor['_holder_index']);
                    $savedFiles[] = STORAGE_ROOT . '/private/visitors/' . $photoPath;

                    $stmt = $pdo->prepare(
                        "INSERT INTO acquavale_vendas_visitors
                        (order_id,first_name,last_name,email,phone,document_type,document_number,sex,photo_path,biometric_consent_at,created_at)
                        VALUES (?,?,?,?,?,?,?,?,?,NOW(),NOW())"
                    );
                    $stmt->execute([
                        $orderId,
                        $firstName,
                        $lastName,
                        $email,
                        $phone,
                        $documentType,
                        $documentNumber,
                        $sex,
                        $photoPath,
                    ]);
                    $visitorId = (int)$pdo->lastInsertId();
                    $savedVisitors[$identity]=$visitorId;
                }

                $validTo = $entryDate->modify('+' . ($days - 1) . ' days')->format('Y-m-d');

                $stmt = $pdo->prepare(
                    "INSERT INTO acquavale_vendas_tickets
                    (order_id,product_id,visitor_id,ticket_code,valid_from,valid_to,validation_mode,status,created_at)
                    VALUES (?,?,?,?,?,?,?,'pending',NOW())"
                );
                $stmt->execute([
                    $orderId,
                    $productId,
                    $visitorId,
                    \random_code('AQV'),
                    $entryDate->format('Y-m-d'),
                    $validTo,
                    $product['validation_mode'],
                ]);
            }

            $metadata = json_encode([
                'terms_version' => '2026-09-21',
                'terms_accepted' => true,
                'biometric_consent' => true,
                'visitor_count' => count($savedVisitors),
                'ticket_count' => $ticketUnits,
                'expresso_reservation_code' => $reservation['reservation_code']??null,
                'expresso_reservation_id' => $reservation['reservation_id']??null,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            $stmt = $pdo->prepare(
                "INSERT INTO acquavale_vendas_audit_log(actor,action,entity_type,entity_id,metadata,ip)
                 VALUES (?,?,?,?,?,?)"
            );
            $stmt->execute([
                'checkout:' . $buyerEmail,
                'checkout.rules.accepted',
                'order',
                (string)$orderId,
                $metadata,
                \client_ip(),
            ]);

            $pdo->commit();
            unset($_SESSION['validated_reservation']);

            return [
                'id' => $orderId,
                'order_code' => $orderCode,
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            foreach ($savedFiles as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }

            throw $e;
        } finally {
            if ($lockKey!==null) {
                try { $quota->unlock($lockKey); }
                catch (Throwable $e) { error_log('Reservation quota lock release failed.'); }
            }
        }
    }

    private function storePhoto(array $photos, int $index): string
    {
        if (!isset($photos['tmp_name'][$index]) || !is_uploaded_file($photos['tmp_name'][$index])) {
            throw new RuntimeException('A foto é obrigatória para cada pessoa.');
        }

        if (($photos['error'][$index] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new RuntimeException('Falha no envio de uma das fotos.');
        }

        $maxBytes = ((int)\cfg('uploads.max_photo_mb', 8)) * 1024 * 1024;
        $size = (int)($photos['size'][$index] ?? 0);
        if ($size < 1 || $size > $maxBytes) {
            throw new RuntimeException('Uma das fotos excede o limite permitido.');
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($photos['tmp_name'][$index]);
        $extension = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
        ][$mime] ?? null;

        if (!$extension) {
            throw new RuntimeException('Formato de foto inválido. Use JPG, PNG ou WEBP.');
        }

        $name = bin2hex(random_bytes(20)) . '.' . $extension;
        $destination = STORAGE_ROOT . '/private/visitors/' . $name;

        if (!move_uploaded_file($photos['tmp_name'][$index], $destination)) {
            throw new RuntimeException('Não foi possível armazenar uma das fotos.');
        }

        @chmod($destination, 0640);
        return $name;
    }

    public function simulatePayment(int $orderId): void
    {
        $pdo = \db();
        $pdo->beginTransaction();

        $stmt = $pdo->prepare("SELECT status FROM acquavale_vendas_orders WHERE id=? FOR UPDATE");
        $stmt->execute([$orderId]);
        $order = $stmt->fetch();

        if (!$order) {
            $pdo->rollBack();
            throw new RuntimeException('Pedido não encontrado.');
        }
        if (!in_array($order['status'],['pending_payment','paid'],true)) {
            $pdo->rollBack();
            throw new RuntimeException('Este pedido não está disponível para pagamento.');
        }

        if ($order['status'] !== 'paid') {
            $pdo->prepare(
                "UPDATE acquavale_vendas_orders
                 SET status='paid',payment_status='approved',paid_at=NOW(),
                     integration_status='pending',updated_at=NOW()
                 WHERE id=?"
            )->execute([$orderId]);

            $pdo->prepare(
                "UPDATE acquavale_vendas_tickets SET status='active'
                 WHERE order_id=? AND status='pending'"
            )->execute([$orderId]);
        }

        $pdo->commit();

        // The payment POST redirects immediately. Finish sending that response
        // before using this request's FPM worker for the real-time visitor push.
        // If FPM is unavailable, leave the durable pending order to the cron.
        register_shutdown_function(static function () use ($orderId): void {
            if (\cfg('visitor_receiver.transport','push')==='pull') return;
            if (!function_exists('fastcgi_finish_request')) {
                return;
            }

            ignore_user_abort(true);
            fastcgi_finish_request();

            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }

            try {
                (new VisitorPushService())->dispatchOrder($orderId);
            } catch (Throwable $e) {
                error_log('Vale Visitor push after payment: '.$e->getMessage());
            }
        });
    }

    public function getOrderByCode(string $code): ?array
    {
        $stmt = \db()->prepare("SELECT * FROM acquavale_vendas_orders WHERE order_code=?");
        $stmt->execute([$code]);
        $order = $stmt->fetch();

        if (!$order) {
            return null;
        }

        $stmt = \db()->prepare("SELECT * FROM acquavale_vendas_order_items WHERE order_id=? ORDER BY id");
        $stmt->execute([$order['id']]);
        $order['items'] = $stmt->fetchAll();

        $stmt = \db()->prepare(
            "SELECT
                t.*,
                v.first_name,
                v.last_name,
                v.email,
                v.phone,
                v.document_type,
                v.document_number,
                p.name AS product_name
             FROM acquavale_vendas_tickets t
             JOIN acquavale_vendas_visitors v ON v.id=t.visitor_id
             JOIN acquavale_vendas_products p ON p.id=t.product_id
             WHERE t.order_id=?
             ORDER BY t.id"
        );
        $stmt->execute([$order['id']]);
        $order['tickets'] = $stmt->fetchAll();

        return $order;
    }
}
