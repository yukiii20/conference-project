<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\LiveCache;
use App\Support\MemoryLiveCacheStore;
use PHPUnit\Framework\TestCase;

final class LiveCacheTest extends TestCase
{
    private MemoryLiveCacheStore $store;

    protected function setUp(): void
    {
        $this->store = new MemoryLiveCacheStore();
        LiveCache::$store = $this->store;
    }

    protected function tearDown(): void
    {
        LiveCache::$store = null;
    }

    public function testMissComputesThenHitServesWithoutComputing(): void
    {
        $calls = 0;
        $compute = static function () use (&$calls): array { $calls++; return ['votes' => 3]; };
        self::assertSame(['votes' => 3], LiveCache::remember('k', 1000, $compute));
        self::assertSame(['votes' => 3], LiveCache::remember('k', 1000, $compute));
        self::assertSame(1, $calls);
        self::assertArrayNotHasKey('k:lock', $this->store->data, 'the rebuild lock is released');
    }

    public function testHitAndMissReturnTheSameShape(): void
    {
        $value = ['at' => new \DateTimeImmutable('2026-12-15T10:00:00Z'), 'n' => 1];
        $miss = LiveCache::remember('d', 1000, static fn () => $value);
        $hit = LiveCache::remember('d', 1000, static fn () => $value);
        self::assertSame($miss, $hit);
        self::assertIsString($miss['at']);
    }

    public function testExpiryAndForget(): void
    {
        $n = 0;
        LiveCache::remember('t', 1, static function () use (&$n) { return ++$n; });
        usleep(5000);
        self::assertSame(2, LiveCache::remember('t', 1000, static function () use (&$n) { return ++$n; }), 'expired after its TTL');
        LiveCache::forget('t');
        self::assertSame(3, LiveCache::remember('t', 1000, static function () use (&$n) { return ++$n; }), 'recomputed after forget');
    }

    public function testStampedeOnlyOneRebuilderOthersWaitThenFallBack(): void
    {
        // Another process holds the rebuild lock and never delivers: this caller waits briefly, then computes
        // itself (it does not wait for ever and does not overwrite the other process's work).
        $this->store->setNx('s:lock', '1', 3000);
        $start = microtime(true);
        self::assertSame('fresh', LiveCache::remember('s', 1000, static fn () => 'fresh'));
        $waited = microtime(true) - $start;
        self::assertGreaterThan(0.12, $waited);
        self::assertLessThan(1.0, $waited);
        self::assertArrayNotHasKey('s', $this->store->data, 'a waiter does not write: only the lock holder does');
    }

    public function testWaiterUsesTheValueTheRebuilderStores(): void
    {
        $this->store->setNx('w:lock', '1', 3000);
        $this->store->set('w', json_encode(['from' => 'rebuilder']), 1000);
        self::assertSame(['from' => 'rebuilder'], LiveCache::remember('w', 1000, static fn () => ['from' => 'me']));
    }

    public function testUnavailableStoreFallsBackToTheDatabaseValue(): void
    {
        $this->store->broken = true;
        self::assertSame(42, LiveCache::remember('x', 1000, static fn () => 42));
        LiveCache::forget('x'); // never throws
        self::assertTrue(true);
    }

    public function testAFailedComputationReleasesTheLockAndPropagates(): void
    {
        try {
            LiveCache::remember('e', 1000, static fn () => throw new \RuntimeException('db down'));
            self::fail('expected the exception');
        } catch (\RuntimeException $e) {
            self::assertSame('db down', $e->getMessage());
        }
        self::assertArrayNotHasKey('e:lock', $this->store->data);
        self::assertArrayNotHasKey('e', $this->store->data, 'nothing cached on failure');
    }

    public function testKeysAreConferenceScopedAndCarryNoSecrets(): void
    {
        $poll = LiveCache::pollKey('conf-a', 'poll-1');
        self::assertStringStartsWith('live:conf-a:', $poll);
        self::assertNotSame($poll, LiveCache::pollKey('conf-b', 'poll-1'));
        self::assertSame(['live:conf-a:session:s1:questions:votes', 'live:conf-a:session:s1:questions:recent'], LiveCache::questionKeys('conf-a', 's1'));
        self::assertSame('live:conf-a:session:s1:questions:votes', LiveCache::questionsKey('conf-a', 's1', 'anything-else'));
    }
}
