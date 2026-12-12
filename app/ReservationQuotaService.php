<?php
declare(strict_types=1);

namespace AcquaVale;

use PDO;
use RuntimeException;
use DateTimeImmutable;

final class ReservationQuotaService
{
    public function __construct(private PDO $pdo) {}

    public function lock(array $reservation): string
    {
        $code=strtoupper(trim((string)($reservation['reservation_code']??'')));
        if ($code==='') throw new RuntimeException('Reserva sem identificador para controle de limite.');
        $key='aqv-quota-'.substr(hash('sha256',$code),0,48);
        $query=$this->pdo->prepare('SELECT GET_LOCK(?,10)');
        $query->execute([$key]);
        if ((int)$query->fetchColumn()!==1) throw new RuntimeException('Outra compra desta reserva está em andamento. Tente novamente.');
        return $key;
    }

    public function unlock(string $key): void
    {
        $query=$this->pdo->prepare('SELECT RELEASE_LOCK(?)');
        $query->execute([$key]);
    }

    public function existingTickets(array $reservation): array
    {
        // Pending orders hold quota as well: another browser/payment must not resell it.
        $query=$this->pdo->prepare("SELECT t.valid_from,t.valid_to,v.document_type,v.document_number
            FROM acquavale_vendas_orders o
            JOIN acquavale_vendas_tickets t ON t.order_id=o.id
            JOIN acquavale_vendas_visitors v ON v.id=t.visitor_id
            WHERE (o.expresso_reservation_code=? OR (?<>'' AND o.expresso_reservation_id=?))
              AND o.status IN ('pending_payment','paid') AND t.status<>'cancelled'");
        $id=(string)($reservation['reservation_id']??'');
        $query->execute([(string)$reservation['reservation_code'],$id,$id]);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    public function availability(array $reservation): array
    {
        return self::withAvailability($reservation,$this->existingTickets($reservation));
    }

    public static function withAvailability(array $reservation,array $existing): array
    {
        $used=0;
        [$start,$end]=self::window($reservation);
        foreach ($existing as $ticket) {
            $from=\reservation_date($ticket['valid_from']??'');
            $to=\reservation_date($ticket['valid_to']??'');
            if (!$from || !$to || $to<$from) throw new RuntimeException('Há um ingresso anterior com datas inválidas. Contate o atendimento.');
            $from=$from>$start ? $from : $start;
            $until=$to->modify('+1 day');
            $until=$until<$end ? $until : $end;
            if ($until>$from) $used+=(int)$from->diff($until)->days;
        }
        $reservation['ticket_capacity']=\reservation_ticket_capacity($reservation);
        $reservation['reserved_ticket_days']=$used;
        $reservation['available_ticket_days']=max(0,$reservation['ticket_capacity']-$used);
        return $reservation;
    }

    private static function window(array $reservation): array
    {
        $start=\reservation_date($reservation['checkin_date']??'');
        $end=\reservation_date($reservation['checkout_date']??'');
        if (!$start || !$end || $end<=$start) throw new RuntimeException('Período da reserva inválido.');
        $today=new DateTimeImmutable('today');
        return [$start>$today ? $start : $today,$end];
    }

    public static function resolveHolders(array $visitors): array
    {
        if (!array_is_list($visitors)) throw new RuntimeException('Lista de ingressos inválida.');
        $resolved=[];
        foreach ($visitors as $index=>$visitor) {
            if (!is_array($visitor)) throw new RuntimeException('Cadastro de ingresso inválido.');
            $reference=$visitor['holder_ref']??'';
            if ($reference!=='') {
                if (!is_scalar($reference) || !ctype_digit((string)$reference)
                    || (int)$reference>=$index || !isset($resolved[(int)$reference])) {
                    throw new RuntimeException('Hóspede vinculado ao ingresso inválido.');
                }
                $holder=$resolved[(int)$reference];
                foreach (['first_name','last_name','email','phone','document_type','document_number','sex'] as $field) {
                    $visitor[$field]=$holder[$field]??'';
                }
                $visitor['_holder_index']=$holder['_holder_index'];
            } else {
                $visitor['_holder_index']=$index;
            }
            $resolved[]=$visitor;
        }
        return $resolved;
    }

    public static function validateAssignments(array $reservation,array $products,array $quantities,array $visitors,array $existing=[]): void
    {
        \validate_reservation_cart_capacity(self::withAvailability($reservation,$existing),$products,$quantities);
        $expected=[];
        foreach ($quantities as $id=>$qty) if (\product_requires_admission($products[$id])) $expected[(int)$id]=(int)$qty;
        $actual=[];
        $newIdentities=[];
        $daily=[];
        $identityDays=[];
        $identityDayCounts=[];
        [$start,$end]=self::window($reservation);
        $guests=\reservation_guest_count($reservation);
        $personDayLimit=\reservation_remaining_nights($reservation);
        $register=static function(array $ticket,bool $new) use (&$newIdentities,&$daily,&$identityDays,&$identityDayCounts,$start,$end,$guests,$personDayLimit): void {
            $document=\normalize_document((string)($ticket['document_number']??''));
            $type=strtoupper((string)($ticket['document_type']??''));
            if ($document==='' || !in_array($type,['CPF','RG','CNH'],true)) throw new RuntimeException('Informe um documento válido para cada hóspede.');
            $identity=$type.':'.$document;
            if ($new) {
                $newIdentities[$identity]=true;
                if (count($newIdentities)>$guests) throw new RuntimeException('O número de hóspedes distintos nesta compra excede as '.$guests.' pessoa(s) da reserva.');
            }
            $from=\reservation_date($ticket['valid_from']??'');
            $to=\reservation_date($ticket['valid_to']??'');
            if (!$from || !$to || $to<$from || ($new && ($from<$start || $to>=$end))) {
                throw new RuntimeException('A validade de cada ingresso deve ficar nas diárias disponíveis, antes do check-out.');
            }
            $coveredDays=0;
            for ($day=$from>$start ? $from : $start;$day<=$to && $day<$end;$day=$day->modify('+1 day')) {
                $key=$day->format('Y-m-d');
                if (isset($identityDays[$identity][$key])) throw new RuntimeException('O mesmo hóspede já possui ingresso para '.$day->format('d/m/Y').'. Escolha outra data.');
                $identityDays[$identity][$key]=true;
                $coveredDays++;
                $daily[$key]=($daily[$key]??0)+1;
                if ($daily[$key]>$guests) throw new RuntimeException('A quantidade de ingressos nesta data excede os hóspedes da reserva.');
            }
            $identityDayCounts[$identity]=($identityDayCounts[$identity]??0)+$coveredDays;
            if ($identityDayCounts[$identity]>$personDayLimit) throw new RuntimeException('A soma das diárias dos ingressos deste hóspede excede as '.$personDayLimit.' diárias disponíveis para ele.');
        };
        foreach ($existing as $ticket) $register($ticket,false);
        foreach ($visitors as $visitor) {
            $id=(int)($visitor['product_id']??0);
            if (!isset($expected[$id])) throw new RuntimeException('O ingresso cadastrado não corresponde ao carrinho.');
            $actual[$id]=($actual[$id]??0)+1;
            $from=\reservation_date($visitor['entry_date']??'');
            $days=max(1,(int)$products[$id]['duration_days']);
            $register([
                'document_type'=>$visitor['document_type']??'',
                'document_number'=>$visitor['document_number']??'',
                'valid_from'=>$from?->format('Y-m-d'),
                'valid_to'=>$from?->modify('+'.($days-1).' days')->format('Y-m-d'),
            ],true);
        }
        ksort($expected);
        ksort($actual);
        if ($expected!==$actual) throw new RuntimeException('A quantidade e os tipos de ingressos cadastrados não correspondem ao carrinho.');
    }
}
