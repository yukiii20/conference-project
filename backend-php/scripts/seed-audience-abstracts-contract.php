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
if ($admin === null) {
    throw new RuntimeException('Synthetic conference owner fixture is unavailable.');
}

Db::tx($admin['id'], static function (Connection $conn) use ($marker, $admin): void {
    foreach (['zn', 'zp', 'web'] as $backend) {
        $suffix = $backend === 'web' ? $backend . $marker : $backend . $marker . '0';
        $slug = 'abstract-' . $suffix;
        $conferenceCode = strtoupper('A' . $suffix);
        $trackName = 'Abstract track ' . $suffix;
        $submissionCode = strtoupper('P' . $suffix);
        if ($conn->first('SELECT id FROM conferences WHERE slug = ? OR code = ? LIMIT 1', [$slug, $conferenceCode]) !== null
            || $conn->first('SELECT id FROM submissions WHERE submission_code = ? LIMIT 1', [$submissionCode]) !== null) {
            throw new RuntimeException('Fixture marker already exists; use a fresh marker.');
        }
        $conn->run(
            "INSERT INTO conferences (slug, code, name, start_date, end_date, status, timezone, created_by)
             VALUES (?, ?, ?, '2027-01-01', '2027-01-03', 'published', 'Asia/Kathmandu', ?)",
            [$slug, $conferenceCode, 'Synthetic abstract conference ' . $suffix, $admin['id']],
        );
        $conferenceId = (string) $conn->first('SELECT id FROM conferences WHERE slug = ?', [$slug])['id'];
        $conn->run('INSERT INTO conference_settings (conference_id, audience_abstracts_enabled, public_abstracts_enabled) VALUES (?, TRUE, TRUE)', [$conferenceId]);
        $conn->run('INSERT INTO conference_tracks (conference_id, name) VALUES (?, ?)', [$conferenceId, $trackName]);
        $trackId = (string) $conn->first('SELECT id FROM conference_tracks WHERE conference_id = ? AND name = ?', [$conferenceId, $trackName])['id'];
        $title = 'Synthetic accepted abstract ' . $suffix;
        $conn->run(
            "INSERT INTO submissions (conference_id, track_id, submission_code, title, abstract, keywords, presentation_preference, status, created_by)
             VALUES (?, ?, ?, ?, ?, JSON_ARRAY('synthetic', 'abstract'), 'oral', 'accepted', ?)",
            [$conferenceId, $trackId, $submissionCode, $title, 'Approved public abstract fixture ' . $suffix, $admin['id']],
        );
        $submissionId = (string) $conn->first('SELECT id FROM submissions WHERE submission_code = ?', [$submissionCode])['id'];
        $conn->run(
            'INSERT INTO submission_authors (submission_id, author_order, full_name, email, affiliation) VALUES (?, 1, ?, ?, ?)',
            [$submissionId, 'Synthetic Person ' . $suffix, 'abstract-' . $suffix . '@example.invalid', 'Synthetic Test Institute'],
        );
    }
});
echo "Seeded isolated synthetic accepted-abstract conferences in conference_cms_php_test.\n";
