<?php

declare(strict_types=1);

// Writes the 96 px list thumbnail (App\Storage\AvatarThumbnail) for profile photos uploaded before thumbnails
// existed. Safe to repeat: a photo that already has its thumbnail, or whose file is missing, is left alone. Reads
// users.photo_path only; never changes the database. Without it those photos still show (the full photo is used).
//   php scripts/avatar-thumbnails.php            dry run: counts what would be written
//   php scripts/avatar-thumbnails.php --write    writes the missing thumbnails
// In Docker: docker compose exec app php scripts/avatar-thumbnails.php --write

use App\Db\Db;
use App\Storage\AvatarThumbnail;
use App\Storage\Storage;

require dirname(__DIR__) . '/vendor/autoload.php';
$app = require dirname(__DIR__) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$write = in_array('--write', $argv, true);
$driver = Storage::driver();
$counts = ['photos' => 0, 'already' => 0, 'missing_photo' => 0, 'written' => 0, 'would_write' => 0, 'failed' => 0];
foreach (Db::query("SELECT photo_path FROM users WHERE photo_path LIKE 'avatars/%'") as $row) {
    $path = (string) $row['photo_path'];
    $thumb = AvatarThumbnail::key($path);
    if ($thumb === null) {
        continue;
    }
    $counts['photos']++;
    if ($driver->get('public', $thumb) !== null) {
        $counts['already']++;
        continue;
    }
    $bytes = $driver->get('public', $path);
    if ($bytes === null) {
        $counts['missing_photo']++;
        continue;
    }
    if (!$write) {
        $counts['would_write']++;
        continue;
    }
    try {
        $counts[AvatarThumbnail::storeFromBytes($path, $bytes) ? 'written' : 'failed']++;
    } catch (Throwable) {
        $counts['failed']++;
    }
}
echo json_encode($counts + ['mode' => $write ? 'write' : 'dry-run']), "\n";
exit($counts['failed'] > 0 ? 1 : 0);
