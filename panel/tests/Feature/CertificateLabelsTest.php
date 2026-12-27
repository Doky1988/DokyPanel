<?php

namespace Tests\Feature;

use App\Models\Site;
use App\Models\User;
use App\Services\AgentClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeAgent;
use Tests\TestCase;

class CertificateLabelsTest extends TestCase
{
    use RefreshDatabase;

    private FakeAgent $agent;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'dokypanel.panel_host' => 'server.example.com',
            'dokypanel.server_hostname' => 'example.com',
        ]);
        $this->agent = new FakeAgent;
        $this->app->instance(AgentClient::class, $this->agent);
        $this->user = User::factory()->create();
    }

    public function test_certificate_page_shows_friendly_role_labels_and_distinct_website_domains(): void
    {
        foreach (['example.com', 'masik.hu'] as $i => $domain) {
            Site::create([
                'domain' => $domain,
                'aliases' => [],
                'php_version' => '8.4',
                'user' => 'web'.($i + 1),
                'uid' => 1001 + $i,
                'gid' => 1001 + $i,
                'enabled' => true,
                'ssl' => true,
            ]);
        }

        $base = [
            'valid' => true,
            'issuer' => "Let's Encrypt",
            'not_after' => '2027-03-01T00:00:00+00:00',
            'days_left' => 40,
        ];
        $this->agent->certList = [
            array_merge($base, ['name' => 'dokypanel-ftp', 'domains' => ['example.com']]),
            array_merge($base, ['name' => 'mail.example.com', 'domains' => ['mail.example.com']]),
            array_merge($base, ['name' => 'server.example.com', 'domains' => ['server.example.com']]),
            array_merge($base, ['name' => 'example.com', 'domains' => ['example.com']]),
            array_merge($base, ['name' => 'masik.hu', 'domains' => ['masik.hu']]),
            array_merge($base, ['name' => 'manual.example.net', 'domains' => ['manual.example.net']]),
        ];

        $html = $this->actingAs($this->user)->get('/tanusitvanyok')->assertOk()->getContent();

        foreach ([
            'ProFTPD (FTPS)', 'DokyPanel', 'Levelező szerver / webmail',
            'example.com', 'masik.hu', 'manual.example.net',
            'Weboldal · érvényes', 'server.example.com · érvényes',
            'mail.example.com · érvényes', 'example.com · érvényes',
        ] as $needle) {
            $this->assertStringContainsString($needle, $html);
        }
        $this->assertStringNotContainsString('DokyPanel panel', $html);

        // A weboldal-tanúsítvány fő neve a domain, a szerep pedig a második sorban van.
        $this->assertMatchesRegularExpression('/class="domain-name">example\.com<\/div>\s*<div class="domain-path">\s*Weboldal · érvényes/s', $html);
        $this->assertMatchesRegularExpression('/class="domain-name">masik\.hu<\/div>\s*<div class="domain-path">\s*Weboldal · érvényes/s', $html);
        // A panel cert neve nem tartalmazza duplán a "panel" szót.
        $this->assertMatchesRegularExpression('/class="domain-name">DokyPanel<\/div>\s*<div class="domain-path">\s*server\.example\.com · érvényes/s', $html);
    }

    public function test_unknown_certificate_keeps_its_cert_name_and_only_valid_status(): void
    {
        $this->agent->certList = [[
            'name' => 'manual.example.net',
            'valid' => false,
            'domains' => ['manual.example.net'],
            'issuer' => "Let's Encrypt",
            'not_after' => '2026-01-01T00:00:00+00:00',
            'days_left' => -1,
        ]];

        $this->actingAs($this->user)->get('/tanusitvanyok')->assertOk()
            ->assertSee('manual.example.net')
            ->assertSee('lejárt / nem érvényes')
            ->assertDontSee('Weboldal ·');
    }
}
