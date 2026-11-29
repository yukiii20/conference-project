<?php

declare(strict_types=1);

use App\Core\Env;
use App\Db\Db;

require dirname(__DIR__) . '/vendor/autoload.php';
$app = require dirname(__DIR__) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$env = Env::all();
if (($env['DB_NAME'] ?? null) !== 'conference_cms_php_test') {
    throw new RuntimeException('Refusing test-state inspection outside conference_cms_php_test.');
}
$db = Db::pool();
$identity = $db->first('SELECT DATABASE() AS db');
if (($identity['db'] ?? null) !== 'conference_cms_php_test') {
    throw new RuntimeException('Connected database identity mismatch.');
}
$setting = $db->first("SELECT setting_key, JSON_UNQUOTE(JSON_EXTRACT(setting_value, '$.platform_name')) AS platform_name FROM platform_settings WHERE setting_key = 'platform'");
$serviceName = App\Modules\PlatformSettings\PlatformSettingsService::get()['platform_name'] ?? null;
echo json_encode([
    'database' => $identity['db'],
    'platform_setting_present' => $setting !== null,
    'platform_name' => $setting['platform_name'] ?? null,
    'service_platform_name' => $serviceName,
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), PHP_EOL;
