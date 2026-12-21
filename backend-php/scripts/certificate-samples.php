<?php

declare(strict_types=1);

// Synthetic certificate samples for visual inspection (no database, no storage, nothing issued):
//   php scripts/certificate-samples.php <output-folder> [APP_URL]
// One PDF per name below, plus <output-folder>/manifest.json (file, name, SHA-256, verification ID).
// Run inside the application image to include HarfBuzz shaping (docker run ... --entrypoint php).

use App\Modules\Certificates\CertificatePdf;
use App\Modules\Certificates\UnicodePdf;

require dirname(__DIR__) . '/vendor/autoload.php';
// As bootstrap/app.php: the bundled font definitions.
defined('K_PATH_FONTS') || define('K_PATH_FONTS', dirname(__DIR__) . '/resources/pdf-fonts/');

$out = rtrim($argv[1] ?? '', '/\\');
if ($out === '' || !is_dir($out)) {
    fwrite(STDERR, "usage: php scripts/certificate-samples.php <existing output folder> [APP_URL]\n");
    exit(2);
}
putenv('APP_URL=' . ($argv[2] ?? 'http://localhost:5274'));
// Env::get validates the whole configuration; this offline tool uses no database or session, so placeholders do.
foreach (['APP_ENV' => 'testing', 'NODE_ENV' => 'test', 'DB_HOST' => 'unused', 'DB_USER' => 'unused', 'DB_PASSWORD' => 'unused', 'DB_NAME' => 'unused',
    'SESSION_SECRET' => 'certificate-samples-offline-0123456789abcdef', 'CLIENT_ORIGIN' => 'http://localhost:5274'] as $key => $value) {
    if (getenv($key) === false) putenv("$key=$value");
}

$samples = [
    ['english', 'Chandan Bikram Silwal', 'participation', 'times'],
    ['romanised-nepali', 'Ānanda Śrī', 'participation', 'times'],
    ['nepali-devanagari', 'चन्दन विक्रम सिलवाल', 'participation', 'times'],
    ['hindi-devanagari', 'श्रीमती प्रियंका त्रिपाठी', 'reviewer', 'times'],
    ['spanish', 'José García', 'presentation', 'times'],
    ['vietnamese', 'Nguyễn Văn An', 'participation', 'times'],
    ['german', 'Zoë Müller', 'participation', 'times'],
    ['greek-cyrillic', 'Γιώργος Παπαδόπουλος · Анна Иванова', 'participation', 'times'],
    ['long-name', 'Ānanda Śrī Maharjan-Bhattarai de la Peña Müller Shrestha Rajbhandari Joshi', 'reviewer', 'times'],
    ['mixed-script', 'Chandan Silwal (चन्दन सिलवाल)', 'participation', 'times'],
    ['sans-devanagari', 'चन्दन विक्रम सिलवाल', 'participation', 'sans'],
];
$manifest = ['shaper' => UnicodePdf::shaper(), 'app_url' => getenv('APP_URL'), 'files' => []];
foreach ($samples as $i => [$slug, $name, $type, $font]) {
    $number = sprintf('SAMPLE-%03d', $i + 1);
    $token = substr(strtr(base64_encode(hash('sha256', $slug, true)), '+/', '-_'), 0, 32);
    $signatories = [['name' => 'डा. सीता शर्मा', 'title' => 'Convenor'], ['name' => 'Prof. Zoë Ångström', 'title' => 'Programme Chair']];
    $pdf = CertificatePdf::render($name, 'अन्तर्राष्ट्रिय सम्मेलन 2026 · International Conference', $type, $number, $token, '2026-12-21 06:00:00', null, null, null, ['font' => $font === 'sans' ? 'sans' : 'serif'], $signatories);
    $file = sprintf('%02d-%s.pdf', $i + 1, $slug);
    file_put_contents("$out/$file", $pdf);
    $manifest['files'][] = ['file' => $file, 'name' => $name, 'type' => $type, 'number' => $number, 'verification_id' => $token, 'sha256' => hash('sha256', $pdf), 'bytes' => strlen($pdf)];
}
file_put_contents("$out/manifest.json", json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
echo count($manifest['files']), ' samples in ', $out, '; shaper: ', $manifest['shaper'] ?? 'none (Devanagari unshaped)', PHP_EOL;
