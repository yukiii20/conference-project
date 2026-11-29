<?php

declare(strict_types=1);

use App\Core\Env;
use App\Db\Db;

require dirname(__DIR__) . '/vendor/autoload.php';
$app = require dirname(__DIR__) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

if (Env::get('DB_NAME') !== 'conference_cms_php_test' || Env::get('DB_USER') !== 'cms_php_test') {
    throw new RuntimeException('Refusing fixture setup outside the restricted PHP test database.');
}
$identity = Db::query('SELECT DATABASE() AS db, CURRENT_USER() AS principal')[0] ?? [];
if (($identity['db'] ?? null) !== 'conference_cms_php_test' || !str_starts_with((string) ($identity['principal'] ?? ''), 'cms_php_test@')) {
    throw new RuntimeException('Connected database identity did not match the restricted PHP test principal.');
}

$conference = Db::pool()->first("SELECT id FROM conferences WHERE slug = 'e2e-conf' AND deleted_at IS NULL LIMIT 1");
$author = Db::pool()->first("SELECT id FROM users WHERE email = 'e2e-author@example.com' LIMIT 1");
$admin = Db::pool()->first("SELECT id FROM users WHERE email = 'e2e-admin@example.com' LIMIT 1");
if ($conference === null || $author === null || $admin === null) {
    throw new RuntimeException('The existing synthetic E2E conference and account fixtures are required.');
}
$session = Db::pool()->first(
    "SELECT id FROM conference_sessions WHERE conference_id = ? AND status <> 'draft' ORDER BY starts_at LIMIT 1",
    [$conference['id']],
);
if ($session === null) {
    throw new RuntimeException('A published synthetic session is required.');
}

$markers = [
    ['Synthetic Q&A answered audienceq115', $author['id'], 0, 'answered', 4],
    ['Synthetic Q&A anonymous audienceq115', $author['id'], 1, 'visible', 2],
    ['Synthetic Q&A hidden own audienceq115', $admin['id'], 0, 'hidden', 1],
    ['Synthetic Q&A deleted audienceq115', $author['id'], 0, 'deleted', 9],
];
$existing = Db::query('SELECT id, body FROM session_questions WHERE conference_id = ? AND body IN (?)', [$conference['id'], array_column($markers, 0)]);
if ($existing !== []) {
    if (count($existing) !== count($markers)) {
        throw new RuntimeException('A partial audienceq115 fixture exists; refusing to alter or complete it.');
    }
    echo "Existing uniquely marked Q&A fixture verified; no rows changed.\n";
    Db::closeAll();
    exit(0);
}

Db::tx(null, static function (App\Db\Connection $conn) use ($conference, $session, $markers, $author, $admin): void {
    foreach ($markers as [$body, $userId, $anonymous, $status, $votes]) {
        $id = (string) ($conn->first('SELECT UUID() AS id')['id'] ?? '');
        if ($id === '') throw new RuntimeException('Could not allocate a synthetic question id.');
        $conn->run(
            'INSERT INTO session_questions (id, conference_id, session_id, user_id, body, is_anonymous, status, vote_count) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$id, $conference['id'], $session['id'], $userId, $body, $anonymous, $status, $votes],
        );
        if ($body === 'Synthetic Q&A anonymous audienceq115') {
            $conn->run('INSERT INTO session_question_votes (question_id, user_id) VALUES (?, ?)', [$id, $admin['id']]);
        }
    }
});

echo "Created four uniquely marked synthetic Q&A rows and one synthetic vote in conference_cms_php_test.\n";
Db::closeAll();
