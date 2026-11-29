<?php

declare(strict_types=1);

use App\Core\Env;
use App\Db\Db;

require dirname(__DIR__).'/vendor/autoload.php';
$app=require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$stamp=$argv[1]??'';
if(preg_match('/^[a-z0-9]{4,12}$/i',$stamp)!==1)throw new InvalidArgumentException('Provide the exact fresh contract stamp.');
$env=Env::all();
if($env['DB_NAME']!=='conference_cms_php_test'||$env['DB_USER']!=='cms_php_test'||!in_array($env['DB_HOST'],['127.0.0.1','localhost'],true))throw new RuntimeException('Refusing verification outside the isolated loopback PHP test database.');
$db=Db::pool();
$grants=$db->pdo()->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN);
if($db->first('SELECT DATABASE() db')['db']!=='conference_cms_php_test'||count($grants)!==2||!str_contains(implode("\n",$grants),'`conference_cms_php_test`.*'))throw new RuntimeException('Isolated database target/grant check failed.');
$convenor=$db->first("SELECT id FROM users WHERE email='e2e-convenor@example.com' LIMIT 1");
foreach(['zn'.$stamp.'0','zp'.$stamp.'0'] as $run){
    $conference=$db->first('SELECT id FROM conferences WHERE slug=?',['notif-'.$run.'-open']);
    if(!$conference||!$convenor)throw new RuntimeException("Synthetic fixture missing for {$run}.");
    $setting=$db->first('SELECT payment_instructions,payment_qr_path FROM conference_settings WHERE conference_id=?',[$conference['id']]);
    if(!$setting||$setting['payment_instructions']!=='Pay by bank transfer'||$setting['payment_qr_path']!==null)throw new RuntimeException("Payment setting differs for {$run}.");
    $audits=$db->query("SELECT actor_user_id,action,new_values FROM audit_logs WHERE conference_id=? AND entity_type='conference_settings' AND entity_id=? AND action IN ('payment_settings.update','payment_settings.upload_qr','payment_settings.remove_qr') ORDER BY occurred_at,id",[$conference['id'],$conference['id']]);
    if(count($audits)!==3||array_column($audits,'action')!==['payment_settings.update','payment_settings.upload_qr','payment_settings.remove_qr'])throw new RuntimeException("Payment settings audit sequence differs for {$run}.");
    foreach($audits as $audit)if((string)$audit['actor_user_id']!==(string)$convenor['id'])throw new RuntimeException("Payment settings audit actor differs for {$run}.");
    $values=$audits[0]['new_values'];
    if(!is_object($values)||(int)($values->payment_instructions_length??-1)!==20)throw new RuntimeException("Sanitized settings audit payload differs for {$run}.");
    $uploaded=is_string($audits[1]['new_values'])?json_decode($audits[1]['new_values']):$audits[1]['new_values'];
    if(!is_object($uploaded)||(int)($uploaded->size_bytes??0)<=0)throw new RuntimeException("QR upload audit payload differs for {$run}.");
    $leftover=glob(\App\Storage\Storage::root().DIRECTORY_SEPARATOR.'private'.DIRECTORY_SEPARATOR.'conferences'.DIRECTORY_SEPARATOR.$conference['id'].DIRECTORY_SEPARATOR.'payment'.DIRECTORY_SEPARATOR.'payment-qr-*')?:[];
    if($leftover!==[])throw new RuntimeException("A removed synthetic QR file remains in PHP private storage for {$run}.");
}
Db::closeAll();
echo "Paired synthetic settings, QR upload/removal, audit effects and PHP private-file cleanup match in conference_cms_php_test.\n";
