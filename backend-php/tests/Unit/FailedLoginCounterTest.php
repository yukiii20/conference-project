<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Db\Connection;
use App\Db\Db;
use App\Modules\Auth\AuthService;
use PDO;
use PHPUnit\Framework\TestCase;

/** SQLite stand-in for the pool connection: the MySQL session SET statements are skipped. */
final class SqliteWithoutSessionSets extends PDO
{
    public function exec(string $statement): int|false
    {
        return str_starts_with($statement, 'SET ') ? 0 : parent::exec($statement);
    }
}

/**
 * The failed sign-in counter is incremented in the database (final database engineering review, finding DBE-1).
 * Before, each failure wrote back "count read before the password check + 1", so simultaneous wrong passwords that
 * had read the same count were counted once.
 */
final class FailedLoginCounterTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = new SqliteWithoutSessionSets('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('CREATE TABLE users (id TEXT PRIMARY KEY, failed_login_count INTEGER NOT NULL DEFAULT 0, locked_until TEXT NULL)');
        $this->pdo->exec("INSERT INTO users (id) VALUES ('u1')");
        $this->setPool(new Connection($this->pdo));
    }

    protected function tearDown(): void
    {
        $this->setPool(null);
    }

    public function test_simultaneous_failures_that_read_the_same_count_are_all_counted(): void
    {
        // Two requests loaded the user while the count was 0; both passwords were wrong.
        AuthService::recordFailedLogin('u1');
        AuthService::recordFailedLogin('u1');
        self::assertSame([2, null], $this->state());
    }

    public function test_the_fifth_failure_locks_the_account_and_earlier_ones_do_not(): void
    {
        for ($i = 1; $i < AuthService::MAX_FAILED_LOGINS; $i++) {
            AuthService::recordFailedLogin('u1');
        }
        self::assertSame([AuthService::MAX_FAILED_LOGINS - 1, null], $this->state());

        $before = time();
        AuthService::recordFailedLogin('u1');
        [$count, $lockedUntil] = $this->state();
        self::assertSame(AuthService::MAX_FAILED_LOGINS, $count);
        self::assertNotNull($lockedUntil);
        $lockSeconds = strtotime($lockedUntil . ' UTC') - $before;
        self::assertGreaterThanOrEqual(AuthService::LOCK_MINUTES * 60 - 2, $lockSeconds);
        self::assertLessThanOrEqual(AuthService::LOCK_MINUTES * 60 + 2, $lockSeconds);
    }

    public function test_a_failure_after_an_expired_lock_locks_again(): void
    {
        $this->pdo->exec("UPDATE users SET failed_login_count = 5, locked_until = '2000-01-01 00:00:00.000'");
        AuthService::recordFailedLogin('u1');
        [$count, $lockedUntil] = $this->state();
        self::assertSame(6, $count);
        self::assertGreaterThan(time(), strtotime($lockedUntil . ' UTC'));
    }

    public function test_an_existing_lock_is_kept_below_the_threshold(): void
    {
        // An administrator-set lock with a low count (e.g. after a manual change) is not cleared by a failure.
        $this->pdo->exec("UPDATE users SET failed_login_count = 1, locked_until = '2999-01-01 00:00:00.000'");
        AuthService::recordFailedLogin('u1');
        self::assertSame([2, '2999-01-01 00:00:00.000'], $this->state());
    }

    /** @return array{0: int, 1: ?string} */
    private function state(): array
    {
        $row = $this->pdo->query("SELECT failed_login_count, locked_until FROM users WHERE id = 'u1'")->fetch(PDO::FETCH_NUM);
        return [(int) $row[0], $row[1]];
    }

    private function setPool(?Connection $connection): void
    {
        $property = new \ReflectionProperty(Db::class, 'pool');
        $property->setValue(null, $connection);
    }
}
