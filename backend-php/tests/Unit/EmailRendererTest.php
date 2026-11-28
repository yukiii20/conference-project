<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Email\EmailRenderer;
use PHPUnit\Framework\TestCase;

final class EmailRendererTest extends TestCase
{
    public function test_escapes_body_values_and_retains_link_targets_in_plain_text(): void
    {
        $body = EmailRenderer::render('<p>Hello {{full_name}}</p><a href="{{accept_url}}">Accept</a>', [
            'full_name' => "Example <Reviewer> & Co.",
            'accept_url' => 'https://example.test/invitation?a=1&b=2',
            'sign_in_url' => 'https://example.test/c/fixture/login',
            'conference_name' => 'Test Conference',
        ]);

        self::assertStringContainsString('Example &lt;Reviewer&gt; &amp; Co.', $body['html']);
        self::assertStringContainsString('Accept (https://example.test/invitation?a=1&b=2)', $body['text']);
        self::assertStringContainsString('Sign in to Test Conference (https://example.test/c/fixture/login)', $body['text']);
    }

    public function test_does_not_append_an_extra_sign_in_link_when_template_includes_one(): void
    {
        $body = EmailRenderer::render('<a href="{{sign_in_url}}">Already present</a>', [
            'sign_in_url' => 'https://example.test/c/fixture/login',
        ]);
        self::assertSame(1, substr_count($body['html'], 'https://example.test/c/fixture/login'));
    }
}
