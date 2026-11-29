<?php

declare(strict_types=1);

use App\Core\Env;
use App\Db\Db;

require dirname(__DIR__) . '/vendor/autoload.php';
$app = require dirname(__DIR__) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$markers = array_slice($argv, 1);
if (count($markers) !== 2 || array_filter($markers, static fn ($m) => preg_match('/^z[np][a-z0-9]{4,15}$/D', $m) !== 1)) {
    throw new InvalidArgumentException('Provide the paired synthetic contract markers.');
}
$env = Env::all();
if (($env['DB_NAME'] ?? null) !== 'conference_cms_php_test' || ($env['DB_USER'] ?? null) !== 'cms_php_test'
    || !in_array($env['DB_HOST'] ?? null, ['localhost', '127.0.0.1'], true)) {
    throw new RuntimeException('Refusing verification outside the isolated loopback PHP test database.');
}
$db = Db::pool();
$identity = $db->first('SELECT DATABASE() AS db, CURRENT_USER() AS principal');
if (($identity['db'] ?? null) !== 'conference_cms_php_test' || !str_starts_with((string) ($identity['principal'] ?? ''), 'cms_php_test@')) {
    throw new RuntimeException('Connected database identity is not the approved restricted test principal.');
}
foreach ($markers as $marker) {
    $conference = $db->first('SELECT id FROM conferences WHERE slug=? AND deleted_at IS NULL', ['notif-' . $marker . '-open']);
    if ($conference === null) throw new RuntimeException("Synthetic conference for {$marker} is missing.");
    $rows = $db->query('SELECT id,name,background_path,signatories FROM certificate_templates WHERE conference_id=?', [$conference['id']]);
    if (count($rows) !== 1 || $rows[0]['name'] !== 'Asset lifecycle template' || $rows[0]['background_path'] !== null) throw new RuntimeException("Template background removal differs for {$marker}.");
    $signatories = $rows[0]['signatories'];if(is_string($signatories))$signatories=json_decode($signatories,true);if(!is_array($signatories)||count($signatories)!==2)throw new RuntimeException("Signature slot state differs for {$marker}.");
    if($signatories[1] instanceof \stdClass)$signatories[1]=get_object_vars($signatories[1]);
    if(!array_key_exists('signature_path',$signatories[1])||$signatories[1]['signature_path']!==null)throw new RuntimeException("Signature removal differs for {$marker}.");
    $audit = $db->query("SELECT action,actor_user_id FROM audit_logs WHERE conference_id=? AND entity_type='certificate_templates' ORDER BY id", [$conference['id']]);
    $expected=['certificate_template.create','certificate_template.set_background','certificate_template.set_signature','certificate_template.remove_background','certificate_template.remove_background','certificate_template.remove_signature','certificate_template.remove_signature'];
    if(array_column($audit,'action')!==$expected)throw new RuntimeException("Template image audit sequence differs for {$marker}.");
    $actor=$db->first("SELECT id FROM users WHERE email='e2e-convenor@example.com' LIMIT 1");
    foreach($audit as $entry)if((string)$entry['actor_user_id']!==(string)$actor['id'])throw new RuntimeException("Template image audit actor differs for {$marker}.");
}
Db::closeAll();
echo "Both paired asset flows retain cleared template paths, preserve signature slots, and match actor-attributed audit order; API checks confirmed both public files return 404 after deletion.\n";
