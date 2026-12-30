<?php

namespace Tests\Unit;

use Ace\RequestContext;
use PHPUnit\Framework\TestCase;

class RequestContextTest extends TestCase
{
    protected function tearDown(): void
    {
        $_SERVER = [];
        RequestContext::reset();
    }

    public function test_it_uses_valid_request_id_header_and_captures_client_metadata(): void
    {
        $_SERVER['HTTP_X_REQUEST_ID'] = 'request-123';
        $_SERVER['REMOTE_ADDR'] = '203.0.113.12';
        $_SERVER['HTTP_USER_AGENT'] = str_repeat('a', 300);

        $context = new RequestContext();

        $this->assertSame('request-123', $context->requestId);
        $this->assertSame('203.0.113.12', $context->ipAddress);
        $this->assertSame(255, strlen((string) $context->userAgent));
    }

    public function test_it_rejects_malformed_request_id_headers(): void
    {
        $_SERVER['HTTP_X_REQUEST_ID'] = 'bad id';

        $context = new RequestContext();

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9._-]{8,64}$/', $context->requestId);
        $this->assertNotSame('bad id', $context->requestId);
    }

    public function test_role_and_ability_helpers_check_context_permissions(): void
    {
        $context = new RequestContext('context-123');
        $context->userId = 42;
        $context->role = 'admin_finance';
        $context->abilities = ['reports.view'];

        $this->assertTrue($context->isAuthenticated());
        $this->assertTrue($context->isAdmin());
        $this->assertFalse($context->isGuest());
        $this->assertTrue($context->hasRole('admin_finance'));
        $this->assertFalse($context->hasRole('editor'));
        $this->assertTrue($context->hasAbility('reports.view'));
        $this->assertFalse($context->hasAbility('users.delete'));

        $context->role = 'super_admin';
        $this->assertTrue($context->hasAbility('users.delete'));

        $context->role = 'editor';
        $context->abilities = ['*'];
        $this->assertTrue($context->hasRole('editor'));
        $this->assertTrue($context->hasAbility('anything'));

        $context->userId = null;
        $context->role = 'guest';
        $this->assertTrue($context->isGuest());
        $this->assertTrue($context->hasRole('guest'));
    }

    public function test_reset_replaces_the_current_context(): void
    {
        $first = RequestContext::reset('first-request');
        $first->userId = 42;

        $second = RequestContext::reset('second-request');

        $this->assertSame($second, RequestContext::current());
        $this->assertNotSame($first, $second);
        $this->assertSame('second-request', $second->requestId);
        $this->assertNull($second->userId);
    }
}