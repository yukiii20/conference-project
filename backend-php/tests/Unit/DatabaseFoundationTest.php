<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Json;
use App\Db\Connection;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PHPUnit\Framework\TestCase;

final class RecordingPdo extends PDO
{
    /** @var list<string> */
    public array $statements = [];

    public function __construct()
    {
    }

    public function exec(string $statement): int|false
    {
        $this->statements[] = $statement;
        return 0;
    }
}

final class DatabaseFoundationTest extends TestCase
{
    public function test_connection_initializes_mysql_session_with_separate_utc_and_collation_statements(): void
    {
        $pdo = new RecordingPdo;
        new Connection($pdo);

        self::assertSame([
            "SET time_zone = '+00:00'",
            'SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci',
        ], $pdo->statements);
    }

    public function test_json_encoding_matches_javascript_object_and_date_shapes(): void
    {
        $date = new DateTimeImmutable('2026-11-27 05:00:00.123', new DateTimeZone('Asia/Kathmandu'));
        $value = [
            'rows' => [],
            'empty_object' => Json::obj(),
            'amount' => '1500.00',
            'created_at' => $date,
            'omitted' => Json::undef(),
        ];

        self::assertSame(
            '{"rows":[],"empty_object":{},"amount":"1500.00","created_at":"2026-11-26T23:15:00.123Z"}',
            Json::encode($value),
        );
        self::assertSame('[null]', Json::encode([Json::undef()]));
    }
}
