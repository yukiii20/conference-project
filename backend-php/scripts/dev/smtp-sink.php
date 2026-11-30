<?php

declare(strict_types=1);

/**
 * Local SMTP mail catcher for development and tests. It never relays anything: every message is
 * written to a folder as an .eml file and goes nowhere else. Loopback only.
 *
 *   php scripts/dev/smtp-sink.php [--port=1025] [--dir=storage/mail-sink] [--mode=accept] [--once]
 *
 * Point the backend at it with EMAIL_MODE=smtp, SMTP_HOST=127.0.0.1, SMTP_PORT=1025,
 * SMTP_SECURE=false, SMTP_REQUIRE_TLS=false, MAIL_FROM=..., and list the test recipients in
 * EMAIL_ALLOWED_RECIPIENTS (the recipient guard still applies).
 *
 * --mode injects failures, for testing how the queue classifies them:
 *   accept (default) | tempfail-rcpt (451) | reject-rcpt (550) | drop-after-data | tempfail-data (451 after DATA)
 */

$opts = getopt('', ['port::', 'dir::', 'mode::', 'once']);
$port = (int) ($opts['port'] ?? 1025);
$dir = $opts['dir'] ?? (dirname(__DIR__, 2) . '/storage/mail-sink');
$mode = $opts['mode'] ?? 'accept';
$once = array_key_exists('once', $opts);
$modes = ['accept', 'tempfail-rcpt', 'reject-rcpt', 'drop-after-data', 'tempfail-data'];
if (!in_array($mode, $modes, true)) {
    fwrite(STDERR, "Unknown --mode. Use one of: " . implode(', ', $modes) . "\n");
    exit(2);
}
if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
    fwrite(STDERR, "Cannot create $dir\n");
    exit(1);
}

$server = @stream_socket_server("tcp://127.0.0.1:$port", $errno, $errstr);
if ($server === false) {
    fwrite(STDERR, "Cannot listen on 127.0.0.1:$port ($errstr)\n");
    exit(1);
}
fwrite(STDOUT, "smtp-sink listening on 127.0.0.1:$port mode=$mode dir=$dir\n");
fflush(STDOUT);

while (true) {
    $conn = @stream_socket_accept($server, -1);
    if ($conn === false) {
        continue;
    }
    stream_set_timeout($conn, 30);
    $say = static function (string $line) use ($conn): void {
        fwrite($conn, $line . "\r\n");
    };
    $say('220 cms-smtp-sink ready');
    $from = '';
    $rcpts = [];
    while (($line = fgets($conn)) !== false) {
        $cmd = strtoupper(substr(trim($line), 0, 4));
        if ($cmd === 'EHLO') {
            $say('250-cms-smtp-sink');
            $say('250 8BITMIME');
        } elseif ($cmd === 'HELO') {
            $say('250 cms-smtp-sink');
        } elseif ($cmd === 'MAIL') {
            $from = trim(substr(trim($line), 10));
            $rcpts = [];
            $say('250 OK');
        } elseif ($cmd === 'RCPT') {
            if ($mode === 'tempfail-rcpt') {
                $say('451 4.3.0 Try again later');
            } elseif ($mode === 'reject-rcpt') {
                $say('550 5.1.1 No such user');
            } else {
                $rcpts[] = trim(substr(trim($line), 8));
                $say('250 OK');
            }
        } elseif ($cmd === 'DATA') {
            $say('354 End data with <CR><LF>.<CR><LF>');
            $data = '';
            while (($d = fgets($conn)) !== false && rtrim($d, "\r\n") !== '.') {
                $data .= str_starts_with($d, '..') ? substr($d, 1) : $d;
            }
            if ($mode === 'drop-after-data') {
                break; // the client handed the message over and never hears back
            }
            if ($mode === 'tempfail-data') {
                $say('451 4.3.0 Message deferred');
                continue;
            }
            $name = gmdate('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.eml';
            file_put_contents("$dir/$name", "X-Sink-From: $from\r\nX-Sink-To: " . implode(', ', $rcpts) . "\r\n" . $data);
            $say('250 OK queued as ' . $name);
        } elseif ($cmd === 'RSET' || $cmd === 'NOOP') {
            $say('250 OK');
        } elseif ($cmd === 'QUIT') {
            $say('221 Bye');
            break;
        } else {
            $say('502 Command not implemented');
        }
    }
    fclose($conn);
    if ($once) {
        break;
    }
}
