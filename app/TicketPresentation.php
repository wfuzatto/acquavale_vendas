<?php
declare(strict_types=1);
namespace AcquaVale;

final class TicketPresentation
{
    public static function validQr(mixed $image): bool
    {
        if (!is_string($image) || !str_starts_with($image,'data:image/png;base64,') || strlen($image)>699074) return false;
        $bytes=base64_decode(substr($image,22),true);
        return is_string($bytes) && strlen($bytes)<=524288 && (@getimagesizefromstring($bytes)['mime']??'')==='image/png';
    }

    public static function forTicket(array $ticket, int $waitRemaining): array
    {
        $state=(string)($ticket['integration_state']??'pending');
        $details=json_decode((string)($ticket['integration_details']??''),true);
        $credential=json_decode((string)($ticket['qr_credential']??''),true);
        $qr=(string)($credential['qr_image']??'');
        if (!self::validQr($qr)) $qr=(string)($details['access_credential']['qr_image']??'');
        $ready=self::validQr($qr);
        $confirmed=$state==='confirmed';
        $unavailable=!$ready && ($waitRemaining===0 || $state==='failed');
        return [
            'id'=>(int)$ticket['id'],'state'=>$state,'qr_ready'=>$ready,
            'qr_image'=>$ready?$qr:null,'confirmed'=>$confirmed,'unavailable'=>$unavailable,
            'label'=>$ready?($confirmed?'Integrado':'QR recebido'):($unavailable?'QR indisponível':'Em preparação'),
            'note'=>$ready&&!$confirmed
                ? 'QR oficial recebido. O acesso nas catracas ainda aguarda confirmação. Esta página atualiza automaticamente.' : '',
        ];
    }
}
