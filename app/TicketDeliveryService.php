<?php
declare(strict_types=1);

namespace AcquaVale;

final class TicketDeliveryService
{
    public function forOrder(string $code): ?array
    {
        $query=\db()->prepare('SELECT id,status FROM acquavale_vendas_orders WHERE order_code=?');
        $query->execute([$code]);
        $order=$query->fetch();
        if (!$order) return null;
        $query=\db()->prepare("SELECT t.*, o.status order_status,
            ti.state integration_state,ti.hcp_visitor_id,ti.confirmed_at,ti.qr_credential
            FROM acquavale_vendas_tickets t
            JOIN acquavale_vendas_orders o ON o.id=t.order_id
            LEFT JOIN acquavale_vendas_ticket_integrations ti ON ti.ticket_id=t.id AND ti.consumer=?
            WHERE t.order_id=? ORDER BY t.id");
        $query->execute([(string)\cfg('visitor_receiver.consumer','vale-visitor'),$order['id']]);
        $tickets=[];
        $ready=0;
        foreach ($query->fetchAll() as $row) {
            $qr=AccessCredential::deliverable($row);
            if ($qr) $ready++;
            $tickets[]=['ticket_code'=>$row['ticket_code'],'ready'=>$qr!==null,'qr'=>$qr];
        }
        return ['ok'=>true,'order_code'=>$code,'paid'=>$order['status']==='paid',
            'ready'=>$ready>0 && $ready===count($tickets),'ready_count'=>$ready,
            'total'=>count($tickets),'tickets'=>$tickets];
    }
}
