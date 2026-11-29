<?php

declare(strict_types=1);

use App\Core\Env;
use App\Db\Connection;
use App\Db\Db;

require dirname(__DIR__) . '/vendor/autoload.php';
$app = require dirname(__DIR__) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$marker = $argv[1] ?? '';
if (preg_match('/^[a-z0-9]{6,12}$/i', $marker) !== 1) {
    throw new InvalidArgumentException('Provide a fresh synthetic fixture marker.');
}
$env = Env::all();
if ($env['DB_NAME'] !== 'conference_cms_php_test' || $env['DB_USER'] !== 'cms_php_test' || !in_array($env['DB_HOST'], ['127.0.0.1', 'localhost'], true)) {
    throw new RuntimeException('Refusing fixture setup outside the isolated loopback PHP test database.');
}
$db = Db::pool();
$grants = $db->pdo()->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN);
if ($db->first('SELECT DATABASE() AS db')['db'] !== 'conference_cms_php_test' || count($grants) !== 2 || !str_contains(implode("\n", $grants), '`conference_cms_php_test`.*')) {
    throw new RuntimeException('Isolated database identity or restricted grant check failed.');
}
$admin = $db->first("SELECT id FROM users WHERE email = 'e2e-admin@example.com' AND status = 'active' LIMIT 1");
if ($admin === null || $db->first("SELECT code FROM deadline_types WHERE code = 'certificate_release' LIMIT 1") === null) {
    throw new RuntimeException('Required synthetic admin or canonical certificate_release reference row is unavailable.');
}

Db::tx($admin['id'], static function (Connection $conn) use ($marker, $admin): void {
    foreach (['zn', 'zp'] as $backend) {
        $suffix = $backend . $marker . '0';
        $slug = 'cert-' . $suffix;
        $code = strtoupper('C' . $suffix);
        $number = strtoupper('T' . $suffix . '-R0001');
        if ($conn->first('SELECT id FROM conferences WHERE slug = ? OR code = ? LIMIT 1', [$slug, $code]) !== null
            || $conn->first('SELECT id FROM registrations WHERE registration_number = ? LIMIT 1', [$number]) !== null) {
            throw new RuntimeException('Fixture marker already exists; choose a fresh marker.');
        }
        $conn->run(
            "INSERT INTO conferences (slug, code, name, start_date, end_date, status, timezone, created_by)
             VALUES (?, ?, ?, '2027-01-01', '2027-01-03', 'published', 'Asia/Kathmandu', ?)",
            [$slug, $code, 'Synthetic certificate progress conference ' . $suffix, $admin['id']],
        );
        $conferenceId = (string) $conn->first('SELECT id FROM conferences WHERE slug = ?', [$slug])['id'];
        $conn->run('INSERT INTO conference_settings (conference_id, registration_requires_payment, certificate_min_sessions) VALUES (?, FALSE, 0)', [$conferenceId]);
        $conn->run("INSERT INTO conference_deadlines (conference_id, deadline_type, opens_at, is_public) VALUES (?, 'certificate_release', DATE_ADD(UTC_TIMESTAMP(3), INTERVAL 1 DAY), TRUE)", [$conferenceId]);
        $conn->run("INSERT INTO registration_categories (conference_id, code, name) VALUES (?, 'general', 'General admission')", [$conferenceId]);
        $categoryId = (string) $conn->first('SELECT id FROM registration_categories WHERE conference_id = ? AND code = ?', [$conferenceId, 'general'])['id'];
        $conn->run(
            "INSERT INTO registrations (conference_id, user_id, category_id, registration_number, status, amount_due, currency, qr_token, confirmed_at)
             VALUES (?, ?, ?, ?, 'confirmed', 0, 'NPR', ?, UTC_TIMESTAMP(3))",
            [$conferenceId, $admin['id'], $categoryId, $number, bin2hex(random_bytes(24))],
        );
        $registrationId = (string) $conn->first('SELECT id FROM registrations WHERE registration_number = ?', [$number])['id'];
        $conn->run(
            "INSERT INTO conference_attendance (conference_id, registration_id, user_id, attendance_date, method, checked_in_by)
             VALUES (?, ?, ?, UTC_DATE(), 'manual', ?)",
            [$conferenceId, $registrationId, $admin['id'], $admin['id']],
        );
    }
});
echo "Seeded isolated synthetic certificate-progress fixture pair in conference_cms_php_test.\n";
