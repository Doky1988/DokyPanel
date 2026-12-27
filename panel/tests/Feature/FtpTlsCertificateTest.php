<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AgentClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeAgent;
use Tests\TestCase;

class FtpTlsCertificateTest extends TestCase
{
    use RefreshDatabase;

    private FakeAgent $agent;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'dokypanel.panel_host' => 'panel.example.com',
            'dokypanel.server_hostname' => 'server.example.com',
        ]);
        $this->agent = new FakeAgent;
        $this->app->instance(AgentClient::class, $this->agent);
        $this->user = User::factory()->create();
    }

    public function test_installer_issues_and_deploys_a_letsencrypt_certificate_for_proftpd(): void
    {
        $web = file_get_contents(base_path('../installer/lib/web.sh'));
        $panel = file_get_contents(base_path('../installer/lib/panel.sh'));

        $this->assertStringContainsString('local ftp_cert_name="dokypanel-ftp"', $web);
        $this->assertStringContainsString('-d "$SERVER_HOSTNAME" --cert-name "$ftp_cert_name"', $web);
        $this->assertStringContainsString('--key-type rsa', $web);
        $this->assertStringContainsString('/etc/letsencrypt/renewal-hooks/deploy/reload-proftpd.sh', $web);
        $this->assertStringContainsString('/etc/letsencrypt/live/dokypanel-ftp', $web);
        $this->assertStringContainsString('systemctl try-restart proftpd', $web);
        $this->assertStringContainsString('certbot.timer', $web);
        $this->assertStringContainsString('TLSRSACertificateFile /etc/proftpd/tls/ftp.crt', $panel);
    }

    public function test_certificate_page_shows_proftpd_certificate_and_renew_uses_the_service_cert_name(): void
    {
        $cert = [
            'name' => 'dokypanel-ftp',
            'valid' => true,
            'domains' => ['server.example.com'],
            'issuer' => "Let's Encrypt",
            'not_after' => '2027-03-01T00:00:00+00:00',
            'days_left' => 40,
        ];
        $this->agent->certList = [$cert];

        $this->actingAs($this->user)->get('/tanusitvanyok')->assertOk()
            ->assertSee('ProFTPD (FTPS)')
            ->assertSee('dokypanel-ftp');

        $this->actingAs($this->user)->post('/tanusitvanyok/dokypanel-ftp/ujrageneralas')
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertContains(
            ['issueCert', 'server.example.com', [], 'dokypanel-ftp'],
            $this->agent->calls
        );
        $this->assertDatabaseHas('audit_logs', ['action' => 'cert.renew', 'subject' => 'dokypanel-ftp']);
    }
}
