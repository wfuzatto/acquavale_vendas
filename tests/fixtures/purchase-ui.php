<?php
declare(strict_types=1);
// Explicitly enabled loopback-only UI fixture. No real orders or external calls.
namespace AcquaVale;
if (PHP_SAPI!=='cli-server' || getenv('AQV_UI_FIXTURE')!=='1'
    || !in_array($_SERVER['REMOTE_ADDR']??'',['127.0.0.1','::1'],true)) {
    http_response_code(404); exit;
}
$path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
if (str_starts_with($path,'/assets/')) return false;
if ($_SERVER['REQUEST_METHOD']!=='GET' || !in_array($path,['/','/index.php'],true)) {
    http_response_code(405); exit('UI fixture: no purchases permitted');
}
final class Database {
    private static ?\PDO $pdo=null;
    public static function connection(): \PDO {
        if (self::$pdo) return self::$pdo;
        $GLOBALS['aqv_config']=['app'=>['name'=>'AcquaVale — TESTE','base_path'=>'','debug'=>false],
            'reservation'=>['bypass'=>false]];
        $_SESSION['validated_reservation']=[
            'reservation_id'=>'fixture','reservation_code'=>'RES-TESTE','guest_count'=>2,
            'guest_name'=>'Hóspede de teste','checkin_date'=>date('Y-m-d',strtotime('+1 day')),
            'checkout_date'=>date('Y-m-d',strtotime('+3 days')),
        ];
        $pdo=new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE,\PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE,\PDO::FETCH_ASSOC);
        $pdo->exec('CREATE TABLE acquavale_vendas_products(id INTEGER,name TEXT,description TEXT,product_type TEXT,price REAL,duration_days INTEGER,requires_visitor INTEGER,active INTEGER,sort_order INTEGER)');
        $pdo->exec("INSERT INTO acquavale_vendas_products VALUES
            (1,'Ingresso 1 dia','Acesso individual por 1 dia.','ticket',129.90,1,1,1,1),
            (2,'Ingresso 2 dias','Acesso individual por 2 dias consecutivos.','ticket',219.90,2,1,1,2),
            (3,'Locker diário','Locação de armário.','locker',35,1,0,1,3)");
        $pdo->exec('CREATE TABLE acquavale_vendas_orders(id INTEGER,expresso_reservation_id TEXT,expresso_reservation_code TEXT,status TEXT)');
        $pdo->exec('CREATE TABLE acquavale_vendas_visitors(id INTEGER,document_type TEXT,document_number TEXT)');
        $pdo->exec('CREATE TABLE acquavale_vendas_tickets(order_id INTEGER,visitor_id INTEGER,valid_from TEXT,valid_to TEXT,status TEXT)');
        return self::$pdo=$pdo;
    }
}
require dirname(__DIR__,2).'/public_html/index.php';
