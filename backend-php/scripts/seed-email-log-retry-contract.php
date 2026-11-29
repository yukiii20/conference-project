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
$convenor = $db->first("SELECT id FROM users WHERE email = 'e2e-convenor@example.com' LIMIT 1");
if ($convenor === null) {
    throw new RuntimeException('The existing synthetic convenor fixture is required.');
}

Db::tx(null, static function (Connection $conn) use ($marker, $convenor): void {
    foreach (['zn', 'zp'] as $backend) {
        $suffix = $backend . $marker . '0';
        $slug = 'retry-' . $suffix;
        $code = strtoupper('R' . $suffix);
        if ($conn->first('SELECT id FROM conferences WHERE slug = ? OR code = ? LIMIT 1', [$slug, $code]) !== null) {
            throw new RuntimeException('Fixture marker already exists; use a fresh marker.');
        }
        $conn->run(
            "INSERT INTO conferences (slug, code, name, start_date, end_date, status, timezone, created_by)
             VALUES (?, ?, ?, '2027-01-01', '2027-01-03', 'published', 'Asia/Kathmandu', ?)",
            [$slug, $code, 'Synthetic email retry conference ' . $suffix, $convenor['id']],
        );
        $conferenceId = (string) $conn->first('SELECT id FROM conferences WHERE slug = ?', [$slug])['id'];
        $conn->run('INSERT INTO conference_members (conference_id, user_id, role_code) VALUES (?, ?, ?)',
            [$conferenceId, $convenor['id'], 'convenor']);

        // Conference-scoped: one failed row (retryable) and one already-sent row (409 case).
        $conn->run(
            "INSERT INTO email_logs (conference_id, recipient_email, template_key, subject, status, attempts, error_message)
             VALUES (?, ?, 'synthetic.retry', 'Synthetic retry fixture', 'failed', 1, 'Synthetic delivery failure')",
            [$conferenceId, 'retry-target-' . $suffix . '@example.com'],
        );
        $conn->run(
            "INSERT INTO email_logs (conference_id, recipient_email, template_key, subject, status, attempts, sent_at)
             VALUES (?, ?, 'synthetic.retry', 'Synthetic already-sent fixture', 'sent', 1, NOW(3))",
            [$conferenceId, 'retry-sent-' . $suffix . '@example.com'],
        );

        // Platform-admin-scoped: one failed row with no conference_id.
        $conn->run(
            "INSERT INTO email_logs (conference_id, recipient_email, template_key, subject, status, attempts, error_message)
             VALUES (NULL, ?, 'synthetic.retry', 'Synthetic platform retry fixture', 'failed', 2, 'Synthetic delivery failure')",
            ['retry-platform-' . $suffix . '@example.com'],
        );
    }
});

echo "seeded\n";
