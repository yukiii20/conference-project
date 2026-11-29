<?php

declare(strict_types=1);

use App\Core\Env;
use App\Db\Connection;
use App\Db\Db;
use App\Modules\Auth\AuthService;
use App\Support\Crypto;

require dirname(__DIR__) . '/vendor/autoload.php';
$app = require dirname(__DIR__) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$marker = $argv[1] ?? '';
if (preg_match('/^[a-z0-9]{3,9}$/i', $marker) !== 1) {
    throw new InvalidArgumentException('Provide a fresh alphanumeric fixture marker.');
}
$env = Env::all();
if (($env['DB_NAME'] ?? null) !== 'conference_cms_php_test' || ($env['DB_USER'] ?? null) !== 'cms_php_test' || !in_array($env['DB_HOST'] ?? null, ['127.0.0.1', 'localhost'], true)) {
    throw new RuntimeException('Refusing Q&A fixture setup outside the restricted loopback PHP test database.');
}
$db = Db::pool();
$identity = $db->first('SELECT DATABASE() AS db, CURRENT_USER() AS principal');
$grants = $db->pdo()->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN);
if (($identity['db'] ?? null) !== 'conference_cms_php_test' || !str_starts_with((string) ($identity['principal'] ?? ''), 'cms_php_test@') || count($grants) !== 2 || !str_contains(implode("\n", $grants), '`conference_cms_php_test`.*')) {
    throw new RuntimeException('The isolated test database identity or restricted grant check failed.');
}
$convenor = $db->first("SELECT id FROM users WHERE email = 'e2e-convenor@example.com' AND status = 'active' LIMIT 1");
if ($convenor === null) throw new RuntimeException('The existing synthetic convenor account is required.');
$passwordHash = AuthService::hashPassword('Str0ng!Pass1');
$rows = [];

foreach (['zn', 'zp'] as $backend) {
    $run = $backend . $marker . '0';
    $slug = 'qa-' . $run;
    if ($db->first('SELECT id FROM conferences WHERE slug = ? LIMIT 1', [$slug]) !== null) {
        throw new RuntimeException('A fixture conference already exists; choose a fresh marker.');
    }
    $rows[] = ['run' => $run, 'slug' => $slug];
}

Db::tx(null, static function (Connection $conn) use ($rows, $convenor, $passwordHash): void {
    foreach ($rows as $fixture) {
        $run = $fixture['run'];
        $slug = $fixture['slug'];
        $code = strtoupper(preg_replace('/[^a-z0-9]/i', '', 'QA' . $run));
        $conn->run(
            "INSERT INTO conferences (slug, code, name, start_date, end_date, status, country, timezone, social_links, created_by)
             VALUES (?, ?, ?, CURDATE(), DATE_ADD(CURDATE(), INTERVAL 10 DAY), 'published', 'NP', 'Asia/Kathmandu', JSON_OBJECT(), ?)",
            [$slug, $code, 'Synthetic Q&A ' . $run, $convenor['id']],
        );
        $conference = $conn->first('SELECT id FROM conferences WHERE slug = ? LIMIT 1', [$slug]);
        $conferenceId = (string) $conference['id'];
        $conn->run('INSERT INTO conference_settings (conference_id, registration_requires_payment, qa_minutes_after_end) VALUES (?, FALSE, 30)', [$conferenceId]);
        $conn->run('INSERT INTO conference_members (conference_id, user_id, role_code, status, added_by) VALUES (?, ?, \'convenor\', \'active\', ?)', [$conferenceId, $convenor['id'], $convenor['id']]);

        $conn->run("INSERT INTO registration_categories (conference_id, code, name, is_active, display_order) VALUES (?, 'general', 'General', TRUE, 0)", [$conferenceId]);
        $categoryId = (string) $conn->first('SELECT id FROM registration_categories WHERE conference_id = ? AND code = ?', [$conferenceId, 'general'])['id'];
        $users = [];
        foreach (['a', 'b'] as $index => $letter) {
            $email = 'qa-' . $letter . '-' . $run . '@example.test';
            $conn->run('INSERT INTO users (email, password_hash, full_name, phone) VALUES (?, ?, ?, ?)', [$email, $passwordHash, 'Synthetic Q&A ' . strtoupper($letter), '+97798000000' . ($index + 1)]);
            $userId = (string) $conn->first('SELECT id FROM users WHERE email = ?', [$email])['id'];
            $users[$letter] = $userId;
            $conn->run('INSERT INTO conference_members (conference_id, user_id, role_code, status, added_by) VALUES (?, ?, \'attendee\', \'active\', ?)', [$conferenceId, $userId, $convenor['id']]);
            $conn->run(
                "INSERT INTO registrations (conference_id, user_id, category_id, registration_number, status, amount_due, currency, qr_token, confirmed_at)
                 VALUES (?, ?, ?, ?, 'confirmed', 0.00, 'NPR', ?, NOW(3))",
                [$conferenceId, $userId, $categoryId, $code . '-R' . ($index + 1), Crypto::generateUrlSafeToken(48)],
            );
        }

        $conn->run('INSERT INTO rooms (conference_id, name, capacity, equipment, status) VALUES (?, ?, 30, JSON_ARRAY(), \'active\')', [$conferenceId, 'Synthetic Q&A Hall ' . $run]);
        $roomId = (string) $conn->first('SELECT id FROM rooms WHERE conference_id = ? LIMIT 1', [$conferenceId])['id'];
        $starts = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $starts = $starts->modify('-5 minutes');
        $ends = $starts->modify('+3 hours');
        $conn->run(
            "INSERT INTO conference_sessions (conference_id, room_id, title, session_type, starts_at, ends_at, status, delivery_mode)
             VALUES (?, ?, ?, 'paper', ?, ?, 'published', 'in_person')",
            [$conferenceId, $roomId, 'Synthetic Q&A Live ' . $run, $starts, $ends],
        );
        $sessionId = (string) $conn->first('SELECT id FROM conference_sessions WHERE conference_id = ? LIMIT 1', [$conferenceId])['id'];
        foreach ([['visible', 'Synthetic vote target'], ['hidden', 'Synthetic hidden target']] as [$status, $body]) {
            $questionId = (string) $conn->first('SELECT UUID() AS id')['id'];
            $conn->run(
                'INSERT INTO session_questions (id, conference_id, session_id, user_id, body, is_anonymous, status, vote_count) VALUES (?, ?, ?, ?, ?, FALSE, ?, 0)',
                [$questionId, $conferenceId, $sessionId, $users['b'], $body, $status],
            );
        }
    }
});

echo "Seeded two independently marked synthetic attendee/convenor Q&A fixtures in conference_cms_php_test.\n";
Db::closeAll();
