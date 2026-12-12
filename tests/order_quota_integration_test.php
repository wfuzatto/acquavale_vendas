<?php
declare(strict_types=1);
// Real OrderService + isolated SQLite. Only HTTP-upload checks and MySQL locks
// are simulated; no config.local.php, live API, payment or production storage.
namespace AcquaVale {
    final class ReservationService {
        public static array $reservation=[];
        public function lookup(string $code): array { return self::$reservation; }
    }
    final class Database {
        public static \PDO $pdo;
        public static function connection(): \PDO { return self::$pdo; }
    }
    function is_uploaded_file(string $path): bool { return is_file($path); }
    function move_uploaded_file(string $source,string $target): bool { return copy($source,$target); }
}
namespace {
    if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
    require dirname(__DIR__).'/app/helpers.php';
    require dirname(__DIR__).'/app/ReservationQuotaService.php';
    require dirname(__DIR__).'/app/OrderService.php';
    date_default_timezone_set('America/Sao_Paulo');
    function cfg(string $key,mixed $default=null): mixed { return $default; }
    $directory=sys_get_temp_dir().'/aqv-order-test-'.bin2hex(random_bytes(8));
    define('STORAGE_ROOT',$directory);
    mkdir($directory.'/private/visitors',0700,true);
    $source=$directory.'/fixture.png';
    file_put_contents($source,base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aO2kAAAAASUVORK5CYII='));
    $pdo=new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);
    AcquaVale\Database::$pdo=$pdo;
    $locks=[];
    $lockCalls=0;
    $pdo->sqliteCreateFunction('GET_LOCK',function($key,$timeout) use (&$locks,&$lockCalls) {
        $lockCalls++;
        if (isset($locks[$key])) return 0;
        $locks[$key]=true;
        return 1;
    },2);
    $pdo->sqliteCreateFunction('RELEASE_LOCK',function($key) use (&$locks) { unset($locks[$key]); return 1; },1);
    $pdo->sqliteCreateFunction('NOW',fn()=>date('Y-m-d H:i:s'),0);
    $schema=[
        'products'=>'id INTEGER PRIMARY KEY,price REAL,requires_visitor INTEGER,product_type TEXT,duration_days INTEGER,name TEXT,ncm TEXT,cest TEXT,active INTEGER,validation_mode TEXT',
        'orders'=>'id INTEGER PRIMARY KEY,order_code TEXT,buyer_email TEXT,buyer_phone TEXT,expresso_reservation_id TEXT,expresso_reservation_code TEXT,expresso_guest_name TEXT,expresso_guest_cpf TEXT,expresso_checkin_date TEXT,expresso_checkout_date TEXT,expresso_adults TEXT,expresso_children TEXT,expresso_uh TEXT,expresso_reservation_snapshot TEXT,reservation_verified_at TEXT,status TEXT,payment_status TEXT,subtotal REAL,total REAL,integration_status TEXT,created_at TEXT,updated_at TEXT',
        'order_items'=>'id INTEGER PRIMARY KEY,order_id INTEGER,product_id INTEGER,product_name TEXT,unit_price REAL,quantity INTEGER,ncm TEXT,cest TEXT,created_at TEXT',
        'visitors'=>'id INTEGER PRIMARY KEY,order_id INTEGER,first_name TEXT,last_name TEXT,email TEXT,phone TEXT,document_type TEXT,document_number TEXT,sex TEXT,photo_path TEXT,biometric_consent_at TEXT,created_at TEXT',
        'tickets'=>'id INTEGER PRIMARY KEY,order_id INTEGER,product_id INTEGER,visitor_id INTEGER,ticket_code TEXT,valid_from TEXT,valid_to TEXT,validation_mode TEXT,status TEXT,created_at TEXT',
        'audit_log'=>'id INTEGER PRIMARY KEY,actor TEXT,action TEXT,entity_type TEXT,entity_id TEXT,metadata TEXT,ip TEXT',
    ];
    foreach ($schema as $table=>$columns) $pdo->exec('CREATE TABLE acquavale_vendas_'.$table.'('.$columns.')');
    $pdo->exec("INSERT INTO acquavale_vendas_products VALUES
        (1,129.90,1,'ticket',1,'Single',NULL,NULL,1,'once_total'),
        (2,219.90,1,'ticket',2,'Double',NULL,NULL,1,'once_per_day')");
    $d1=date('Y-m-d',strtotime('+1 day'));
    $d2=date('Y-m-d',strtotime('+2 days'));
    $d3=date('Y-m-d',strtotime('+3 days'));
    $reservation=['reservation_id'=>'fixture','reservation_code'=>'RES-TEST','guest_count'=>2,'checkin_date'=>$d1,'checkout_date'=>$d3];
    AcquaVale\ReservationService::$reservation=$reservation;
    $visitor=['first_name'=>'Test','last_name'=>'Guest','email'=>'guest@example.invalid','phone'=>'000000000',
        'document_type'=>'CPF','document_number'=>'TEST-A','sex'=>'nao_informado','entry_date'=>$d1,'product_id'=>1];
    $payload=['cart'=>[1=>2,2=>1],'terms_accepted'=>'1','biometric_consent'=>'1',
        'buyer_email'=>'guest@example.invalid','buyer_phone'=>'000000000',
        'visitors'=>[$visitor,['product_id'=>1,'entry_date'=>$d2,'holder_ref'=>'0'],array_replace($visitor,['document_number'=>'TEST-B','product_id'=>2])]];
    $photos=['tmp_name'=>[0=>$source,2=>$source],'size'=>[0=>filesize($source),2=>filesize($source)],'error'=>[0=>UPLOAD_ERR_OK,2=>UPLOAD_ERR_OK]];
    $mixed=['cart'=>[1=>2,2=>1],'terms_accepted'=>'1','biometric_consent'=>'1',
        'buyer_email'=>'guest@example.invalid','buyer_phone'=>'000000000',
        'visitors'=>[$visitor,['product_id'=>1,'entry_date'=>$d2,'holder_ref'=>'0'],array_replace($visitor,['document_number'=>'TEST-B','product_id'=>2])]];
    $mixedPhotos=['tmp_name'=>[0=>$source,2=>$source],'size'=>[0=>filesize($source),2=>filesize($source)],'error'=>[0=>UPLOAD_ERR_OK,2=>UPLOAD_ERR_OK]];
    $passed=0;
    function check(bool $ok,string $message): void { global $passed; if (!$ok) throw new RuntimeException($message); $passed++; }
    function rejected(array $payload,array $photos,string $message): void {
        global $reservation;
        $_SESSION=['validated_reservation'=>$reservation];
        try { (new AcquaVale\OrderService())->create($payload,$photos); }
        catch (RuntimeException $e) { check(str_contains($e->getMessage(),$message),$e->getMessage()); return; }
        throw new RuntimeException('Expected rejection: '.$message);
    }
    try {
        rejected(array_replace($payload,['cart'=>[1=>-1,2=>1]]),$photos,'Quantidade');
        rejected(array_replace($payload,['cart'=>[1=>'1.5',2=>1]]),$photos,'Quantidade');
        rejected(array_replace($payload,['cart'=>[1=>5]]),$photos,'excede');
        $wrong=$payload;
        $wrong['visitors'][2]['product_id']=999;
        rejected($wrong,$photos,'não corresponde');
        $_SESSION=['validated_reservation'=>$reservation];
        $created=(new AcquaVale\OrderService())->create($payload,$photos);
        check($created['id']===1,'Order created');
        check((int)$pdo->query('SELECT COUNT(*) FROM acquavale_vendas_visitors')->fetchColumn()===2,'Three tickets must create only two visitors');
        check((int)$pdo->query('SELECT COUNT(*) FROM acquavale_vendas_tickets')->fetchColumn()===3,'Two one-day and one two-day tickets stored');
        check((int)$pdo->query('SELECT COUNT(DISTINCT visitor_id) FROM acquavale_vendas_tickets')->fetchColumn()===2,'Repeated guest reuses visitor ID');
        check(count(glob($directory.'/private/visitors/*'))===2,'One photo per guest, not per ticket');
        check(abs((float)$pdo->query('SELECT total FROM acquavale_vendas_orders')->fetchColumn()-479.70)<0.001,'Correct mixed-duration cart total');
        check($locks===[],'Successful checkout releases quota lock');
        rejected($payload,$photos,'saldo'); // Pending order already consumed all four days.
        check((int)$pdo->query('SELECT COUNT(*) FROM acquavale_vendas_orders')->fetchColumn()===1,'Second checkout cannot oversell');
        check($locks===[] && $lockCalls>=2,'Rejected checkout releases quota lock');
        $pdo->exec("UPDATE acquavale_vendas_orders SET status='cancelled'");
        $_SESSION=['validated_reservation'=>$reservation];
        $retry=(new AcquaVale\OrderService())->create($payload,$photos);
        check($retry['id']===2,'Cancelled order releases quota for a new checkout');
        $pdo->exec('DELETE FROM acquavale_vendas_tickets');
        $pdo->exec('DELETE FROM acquavale_vendas_visitors');
        $pdo->exec('DELETE FROM acquavale_vendas_order_items');
        $pdo->exec('DELETE FROM acquavale_vendas_audit_log');
        $pdo->exec('DELETE FROM acquavale_vendas_orders');
        $doublePayload=['cart'=>[2=>2],'terms_accepted'=>'1','biometric_consent'=>'1',
            'buyer_email'=>'guest@example.invalid','buyer_phone'=>'000000000',
            'visitors'=>[array_replace($visitor,['product_id'=>2]),array_replace($visitor,['document_number'=>'TEST-B','product_id'=>2])]];
        $doublePhotos=['tmp_name'=>[0=>$source,1=>$source],'size'=>[0=>filesize($source),1=>filesize($source)],'error'=>[0=>UPLOAD_ERR_OK,1=>UPLOAD_ERR_OK]];
        $_SESSION=['validated_reservation'=>$reservation];
        (new AcquaVale\OrderService())->create($doublePayload,$doublePhotos);
        check((int)$pdo->query('SELECT COUNT(*) FROM acquavale_vendas_tickets')->fetchColumn()===2,'Two two-day tickets also create a valid order');
        $pdo->exec('DELETE FROM acquavale_vendas_tickets');
        $pdo->exec('DELETE FROM acquavale_vendas_visitors');
        $pdo->exec('DELETE FROM acquavale_vendas_order_items');
        $pdo->exec('DELETE FROM acquavale_vendas_audit_log');
        $pdo->exec('DELETE FROM acquavale_vendas_orders');
        $holderProfiles=[
            ['first_name'=>'Test','last_name'=>'Guest','email'=>'guest@example.invalid','phone'=>'000000000','document_type'=>'CPF','document_number'=>'TEST-A','sex'=>'nao_informado'],
            ['first_name'=>'Test','last_name'=>'Guest','email'=>'guest@example.invalid','phone'=>'000000000','document_type'=>'CPF','document_number'=>'TEST-B','sex'=>'nao_informado'],
        ];
        $mixedForm=['cart'=>[1=>2,2=>1],'terms_accepted'=>'1','biometric_consent'=>'1',
            'buyer_email'=>'guest@example.invalid','buyer_phone'=>'000000000','holders'=>$holderProfiles,
            'assignments'=>[['product_id'=>1,'entry_date'=>$d1,'holder_ref'=>'0'],
                ['product_id'=>1,'entry_date'=>$d2,'holder_ref'=>'0'],
                ['product_id'=>2,'entry_date'=>$d1,'holder_ref'=>'1']]];
        $holderPhotos=['tmp_name'=>[0=>$source,1=>$source],'size'=>[0=>filesize($source),1=>filesize($source)],'error'=>[0=>UPLOAD_ERR_OK,1=>UPLOAD_ERR_OK]];
        $_SESSION=['validated_reservation'=>$reservation];
        $mixedOrder=(new AcquaVale\OrderService())->create($mixedForm,$holderPhotos);
        check($mixedOrder['id']===1,'Mixed one-day and two-day tickets can be purchased together');
        check((int)$pdo->query('SELECT COUNT(*) FROM acquavale_vendas_tickets')->fetchColumn()===3,'Mixed purchase stores all three tickets within four guest-days');
        echo "PASS: {$passed} real OrderService checks with isolated database/storage and simulated uploads/locks.\n";
    } finally {
        // Delete only files generated inside this random, test-owned directory.
        foreach (glob($directory.'/private/visitors/*') as $file) unlink($file);
        unlink($source);
        rmdir($directory.'/private/visitors');
        rmdir($directory.'/private');
        rmdir($directory);
    }
}
