<?php

namespace Tests\Unit;

use App\Support\DomainRules;
use Tests\TestCase;

class DomainRulesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'dokypanel.panel_host' => 'panel.example.com',
            'dokypanel.server_hostname' => 'server.example.com',
        ]);
    }

    public function test_normalize_strips_scheme_path_and_trailing_dot(): void
    {
        $this->assertSame('example.com', DomainRules::normalize(' HTTPS://Example.COM./ '));
        $this->assertSame('sub.example.com', DomainRules::normalize('sub.example.com/'));
    }

    public function test_validation(): void
    {
        foreach (['example.com', 'sub.example.co.uk', 'a-b.example.org', 'xn--bcher-kva.example'] as $valid) {
            $this->assertTrue(DomainRules::isValid($valid), $valid);
        }
        foreach (['', 'localhost', 'a..b.com', '-bad.com', 'bad-.com', 'bad_domain.com', 'example.c', 'példa.hu', 'example.com:80'] as $invalid) {
            $this->assertFalse(DomainRules::isValid($invalid), $invalid);
        }
    }

    public function test_reserved_hosts_cannot_be_used(): void
    {
        foreach (['panel.example.com', 'www.panel.example.com', 'mail.server.example.com', 'webmail.server.example.com', 'ns1.server.example.com', 'ns2.server.example.com'] as $reserved) {
            $this->assertTrue(DomainRules::isReserved($reserved), $reserved);
        }
        $this->assertFalse(DomainRules::isReserved('server.example.com'));
        $this->assertFalse(DomainRules::isReserved('example.com'));
        $this->assertFalse(DomainRules::isReserved('www.example.com'));
    }
}
