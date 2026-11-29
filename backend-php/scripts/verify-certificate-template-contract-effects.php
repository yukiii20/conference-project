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
    $slug = 'notif-' . $marker . '-open';
    $conference = $db->first('SELECT id FROM conferences WHERE slug=? AND deleted_at IS NULL', [$slug]);
    if ($conference === null) throw new RuntimeException("Synthetic conference {$slug} is missing.");
    $rows = $db->query('SELECT id,name,layout,signatories,is_active FROM certificate_templates WHERE conference_id=? AND certificate_type=? ORDER BY name', [$conference['id'], 'participation']);
    if (count($rows) !== 2) throw new RuntimeException("Expected exactly two participation templates for {$marker}.");
    $byName = []; foreach ($rows as $row) $byName[$row['name']] = $row;
    $first = $byName['Synthetic certificate template'] ?? null;
    $second = $byName['Updated second template'] ?? null;
    if ($first === null || (int) $first['is_active'] !== 1 || $second === null || (int) $second['is_active'] !== 0) {
        throw new RuntimeException("Template edit/active uniqueness state differs for {$marker}.");
    }
    $audit = $db->query("SELECT action,actor_user_id,entity_id FROM audit_logs WHERE conference_id=? AND entity_type='certificate_templates' ORDER BY id", [$conference['id']]);
    if (array_column($audit, 'action') !== ['certificate_template.create','certificate_template.create','certificate_template.update','certificate_template.update']) {
        throw new RuntimeException("Certificate template audit sequence differs for {$marker}.");
    }
    $actor = (string) $audit[0]['actor_user_id'];
    foreach ($audit as $row) if ((string) $row['actor_user_id'] !== $actor) throw new RuntimeException("Template audit actor differs for {$marker}.");
    if (count(array_unique(array_column($audit, 'entity_id'))) !== 2) throw new RuntimeException("Template audit entity IDs differ for {$marker}.");
}
Db::closeAll();
echo "Both synthetic fixture pairs have matching template defaults, active uniqueness, updates and actor-attributed audit history.\n";
