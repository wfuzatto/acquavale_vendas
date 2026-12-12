<?php
declare(strict_types=1);

namespace AcquaVale;

use DateTimeImmutable;
use RuntimeException;

/** Contract between the trusted local worker and the online ticket delivery. */
final class AccessCredential
{
    public static function validate(array $value, array $ticket, ?DateTimeImmutable $now=null): array
    {
        $now ??= new DateTimeImmutable();
        if (($value['source']??null)!=='hikcentral' || ($value['devices_confirmed']??null)!==true) {
            throw new RuntimeException('QR exige origem HikCentral e confirmação de distribuição aos leitores.');
        }
        $readers=$value['reader_ids']??null;
        if (!is_array($readers) || !$readers || count($readers)>100) {
            throw new RuntimeException('Informe os leitores cuja distribuição foi confirmada.');
        }
        foreach ($readers as $reader) {
            if (!is_string($reader) || trim($reader)==='' || strlen($reader)>190) {
                throw new RuntimeException('Identificador de leitor inválido.');
            }
        }
        $from=self::date($value['valid_from']??null);
        $until=self::date($value['valid_until']??null);
        $ticketFrom=new DateTimeImmutable($ticket['valid_from'].' 00:00:00');
        $ticketUntil=(new DateTimeImmutable($ticket['valid_to'].' 00:00:00'))->modify('+1 day');
        if ($from >= $until || $until <= $now || $from < $ticketFrom || $until > $ticketUntil) {
            throw new RuntimeException('Validade do QR expirada ou fora do período do ingresso.');
        }
        // Return the exact image/data issued by HikCentral, never its base64 as QR text.
        $format=$value['format']??null;
        $data=$value['value']??null;
        if (!is_string($data) || trim($data)==='') throw new RuntimeException('QR não informado.');
        if ($format==='payload') {
            if (strlen($data)>1024 || preg_match('//u',$data)!==1 || preg_match('/[\x00-\x1F\x7F]/',$data)) {
                throw new RuntimeException('Conteúdo do QR inválido.');
            }
        } elseif (in_array($format,['png_base64','jpeg_base64'],true)) {
            if (strlen($data)>350000) throw new RuntimeException('Imagem do QR muito grande.');
            $bytes=base64_decode($data,true);
            $info=$bytes===false ? false : @getimagesizefromstring($bytes);
            $mime=$format==='png_base64' ? 'image/png' : 'image/jpeg';
            if (!$info || $info['mime']!==$mime || $info[0]<32 || $info[1]<32 || $info[0]>2048 || $info[1]>2048) {
                throw new RuntimeException('Imagem do QR inválida.');
            }
            $data=base64_encode($bytes);
        } else {
            throw new RuntimeException('Formato do QR não suportado.');
        }
        return [
            'source'=>'hikcentral','format'=>$format,'value'=>$data,
            'valid_from'=>$from->format(DATE_ATOM),'valid_until'=>$until->format(DATE_ATOM),
            'devices_confirmed'=>true,'reader_ids'=>array_values(array_unique($readers)),
        ];
    }

    private static function date(mixed $raw): DateTimeImmutable
    {
        if (!is_string($raw)) throw new RuntimeException('Validade do QR obrigatória.');
        $date=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP',$raw);
        $errors=DateTimeImmutable::getLastErrors();
        if (!$date || ($errors!==false && ($errors['warning_count'] || $errors['error_count'])) || $date->format(DATE_ATOM)!==$raw) {
            throw new RuntimeException('Use data ISO 8601 com fuso horário na validade do QR.');
        }
        return $date;
    }

    public static function deliverable(array $row, ?DateTimeImmutable $now=null): ?array
    {
        if (($row['order_status']??'')!=='paid' || ($row['status']??'')!=='active'
            || ($row['integration_state']??'')!=='confirmed' || empty($row['hcp_visitor_id'])
            || empty($row['confirmed_at']) || empty($row['qr_credential'])) return null;
        try {
            $credential=json_decode($row['qr_credential'],true,512,JSON_THROW_ON_ERROR);
            if (!is_array($credential)) return null;
            $credential=self::validate($credential,$row,$now);
            return array_intersect_key($credential,array_flip(['format','value','valid_from','valid_until']));
        } catch (\Throwable) {
            return null;
        }
    }
}
