<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Env;
use App\Http\Kernel;
use App\Http\TrustedOrigins;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Tests\TestCase;

/** Stage 3 regression tests: origin allow-list, Fetch Metadata, client IP and test-mode refusal. */
final class OriginAndProxySecurityTest extends TestCase
{
    protected function tearDown(): void
    {
        Env::reset();
        parent::tearDown();
    }

    private function allowLocalOrigins(): void
    {
        Env::override([
            'CLIENT_ORIGIN' => 'http://cms.localhost',
            'CLIENT_ORIGINS' => ['http://cms.localhost', 'http://127.0.0.1:5276'],
        ]);
    }

    private function postRaw(array $server): \Illuminate\Testing\TestResponse
    {
        return $this->call('POST', '/api/no-such-route', [], [], [], $server);
    }

    public function test_every_approved_origin_passes_the_state_changing_check(): void
    {
        $this->allowLocalOrigins();
        foreach (['http://cms.localhost', 'http://127.0.0.1:5276', 'HTTP://CMS.LOCALHOST:80'] as $origin) {
            // Passing the origin check means the request reaches routing: 404, not 403.
            $this->postRaw(['HTTP_ORIGIN' => $origin])->assertNotFound();
        }
    }

    public function test_unapproved_and_lookalike_origins_are_rejected(): void
    {
        $this->allowLocalOrigins();
        foreach ([
            'http://evil.example', 'http://cms.localhost.evil.example', 'https://cms.localhost',
            'http://127.0.0.1:5277', 'http://localhost:5276', 'null', 'http://cms.localhost/',
        ] as $origin) {
            $this->postRaw(['HTTP_ORIGIN' => $origin])->assertForbidden()
                ->assertExactJson(['error' => ['message' => 'Cross-origin request blocked.']]);
        }
    }

    public function test_cross_site_browser_request_without_origin_is_rejected(): void
    {
        $this->allowLocalOrigins();
        $this->postRaw(['HTTP_SEC_FETCH_SITE' => 'cross-site'])->assertForbidden();
        // Same-origin browser requests and non-browser clients (no Fetch Metadata) still work.
        $this->postRaw(['HTTP_SEC_FETCH_SITE' => 'same-origin'])->assertNotFound();
        $this->postRaw([])->assertNotFound();
    }

    public function test_cors_echoes_only_an_approved_request_origin(): void
    {
        $this->allowLocalOrigins();
        $this->call('GET', '/api/no-such-route', [], [], [], ['HTTP_ORIGIN' => 'http://127.0.0.1:5276'])
            ->assertHeader('Access-Control-Allow-Origin', 'http://127.0.0.1:5276')
            ->assertHeader('Access-Control-Allow-Credentials', 'true');
        $this->call('GET', '/api/no-such-route', [], [], [], ['HTTP_ORIGIN' => 'http://evil.example'])
            ->assertHeader('Access-Control-Allow-Origin', 'http://cms.localhost');
    }

    public function test_origin_list_parser_rejects_wildcards_paths_and_http_in_production(): void
    {
        foreach (['*', 'http://*.example.org', 'http://cms.localhost/', 'http://a.test/path', 'null', 'cms.localhost', 'ftp://a.test'] as $raw) {
            [, $error] = TrustedOrigins::parse($raw, false);
            self::assertNotNull($error, "\"$raw\" should be rejected.");
        }
        [, $error] = TrustedOrigins::parse('http://cms.localhost', true);
        self::assertNotNull($error);
        self::assertSame([['http://cms.localhost', 'http://127.0.0.1:5276'], null],
            TrustedOrigins::parse(' http://CMS.localhost:80 ,http://127.0.0.1:5276', false));
    }

    private static function ip(string $remote, ?string $xff, string $trust): string
    {
        Env::override(['TRUST_PROXY' => $trust]);
        $server = ['REMOTE_ADDR' => $remote];
        if ($xff !== null) {
            $server['HTTP_X_FORWARDED_FOR'] = $xff;
        }
        return Kernel::clientIp(new SymfonyRequest([], [], [], [], [], $server));
    }

    public function test_client_ip_ignores_forwarded_headers_unless_a_proxy_is_trusted(): void
    {
        self::assertSame('10.0.0.5', self::ip('10.0.0.5', '1.2.3.4', ''));
        self::assertSame('10.0.0.5', self::ip('10.0.0.5', '1.2.3.4', 'false'));
        // 'true' is refused by Env; if it ever reaches the kernel it must not trust the header.
        self::assertSame('10.0.0.5', self::ip('10.0.0.5', '1.2.3.4', 'true'));
    }

    public function test_hop_count_cannot_be_spoofed_by_prepending_addresses(): void
    {
        // One trusted proxy appends the real client (203.0.113.7); the client forged 6.6.6.6.
        self::assertSame('203.0.113.7', self::ip('10.0.0.1', '6.6.6.6, 203.0.113.7', '1'));
        self::assertSame('6.6.6.6', self::ip('10.0.0.1', '6.6.6.6, 203.0.113.7', '2'));
        self::assertSame('203.0.113.7', self::ip('10.0.0.1', '203.0.113.7', '5'));
        self::assertSame('10.0.0.1', self::ip('10.0.0.1', null, '1'));
    }

    public function test_named_ranges_walk_only_through_trusted_hops_and_stop_at_garbage(): void
    {
        self::assertSame('203.0.113.7', self::ip('127.0.0.1', '6.6.6.6, 203.0.113.7', 'loopback'));
        self::assertSame('203.0.113.7', self::ip('127.0.0.1', '6.6.6.6, 203.0.113.7, 10.1.1.1', 'loopback, uniquelocal'));
        self::assertSame('127.0.0.1', self::ip('127.0.0.1', 'not-an-ip', 'loopback'));
        self::assertSame('10.0.0.1', self::ip('10.0.0.1', 'garbage', '1'));
    }

    public function test_trust_proxy_validation(): void
    {
        self::assertNotNull(Kernel::trustProxyError('true'));
        self::assertNotNull(Kernel::trustProxyError('11'));
        self::assertNotNull(Kernel::trustProxyError('anything'));
        self::assertNotNull(Kernel::trustProxyError('10.0.0.0/99'));
        foreach (['', 'false', '0', '1', 'loopback', 'loopback, uniquelocal', '10.0.0.0/8', '::1'] as $ok) {
            self::assertNull(Kernel::trustProxyError($ok), "\"$ok\" should be accepted.");
        }
    }

    public function test_http_server_in_test_mode_requires_explicit_opt_in(): void
    {
        $saved = $_SERVER['CMS_TEST_SERVER'] ?? null;
        try {
            unset($_SERVER['CMS_TEST_SERVER']);
            putenv('CMS_TEST_SERVER');
            Env::override(['NODE_ENV' => 'test']);
            $refusal = Kernel::testModeRefusal(false);
            self::assertNotNull($refusal);
            self::assertSame(503, $refusal->getStatusCode());
            self::assertNull(Kernel::testModeRefusal(true), 'PHPUnit itself is exempt.');
            $_SERVER['CMS_TEST_SERVER'] = '1';
            self::assertNull(Kernel::testModeRefusal(false));
            Env::override(['NODE_ENV' => 'development']);
            unset($_SERVER['CMS_TEST_SERVER']);
            self::assertNull(Kernel::testModeRefusal(false));
        } finally {
            if ($saved === null) {
                unset($_SERVER['CMS_TEST_SERVER']);
            } else {
                $_SERVER['CMS_TEST_SERVER'] = $saved;
            }
        }
    }

    public function test_env_refuses_node_reference_databases_and_untrusted_proxy_settings(): void
    {
        $keys = ['NODE_ENV', 'DB_NAME', 'TRUST_PROXY', 'CLIENT_ORIGINS'];
        $saved = array_map(static fn ($k) => $_SERVER[$k] ?? null, array_combine($keys, $keys));
        try {
            $_SERVER['NODE_ENV'] = 'development';
            foreach (['conference_cms_test', 'conference_cms'] as $db) {
                $_SERVER['DB_NAME'] = $db;
                self::assertContains('DB_NAME', array_column(Env::parse()[1], 0), $db);
            }
            // The working database is fine in development but refused in test mode.
            $_SERVER['DB_NAME'] = 'conference_cms_local';
            self::assertNotContains('DB_NAME', array_column(Env::parse()[1], 0));
            $_SERVER['NODE_ENV'] = 'test';
            self::assertContains('DB_NAME', array_column(Env::parse()[1], 0));
            $_SERVER['NODE_ENV'] = 'development';
            $_SERVER['DB_NAME'] = 'conference_cms_php_test';
            $_SERVER['TRUST_PROXY'] = 'true';
            $_SERVER['CLIENT_ORIGINS'] = 'http://*.localhost';
            $fields = array_column(Env::parse()[1], 0);
            self::assertContains('TRUST_PROXY', $fields);
            self::assertContains('CLIENT_ORIGINS', $fields);
            self::assertNotContains('DB_NAME', $fields);
        } finally {
            foreach ($saved as $k => $v) {
                if ($v === null) {
                    unset($_SERVER[$k]);
                } else {
                    $_SERVER[$k] = $v;
                }
            }
        }
    }
}
