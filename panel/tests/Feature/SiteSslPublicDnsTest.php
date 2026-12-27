<?php

namespace Tests\Feature;

use App\Models\Site;
use App\Models\User;
use App\Services\AgentClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Tests\Support\FakeAgent;
use Tests\TestCase;

class SiteSslPublicDnsTest extends TestCase
{
    use RefreshDatabase;

    private FakeAgent $agent;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'dokypanel.panel_host' => 'server.example.com',
            'dokypanel.server_hostname' => 'server.example.com',
        ]);
        $this->agent = new FakeAgent;
        $this->agent->publicIpv4 = '203.0.113.10';
        $this->app->instance(AgentClient::class, $this->agent);
        $this->user = User::factory()->create();
    }

    private function fakeDig(string $answer, bool $fail = false): void
    {
        Process::fake(function ($process) use ($answer, $fail) {
            $cmd = is_array($process->command) ? $process->command : preg_split('/\s+/', (string) $process->command);
            $name = $cmd[count($cmd) - 2] ?? '';
            $type = $cmd[count($cmd) - 1] ?? '';
            if ($name === 'example.com' && $type === 'A') {
                return $fail ? Process::result(output: '', exitCode: 9) : Process::result(output: $answer);
            }

            return Process::result(output: '', exitCode: 1);
        });
    }

    public function test_site_ssl_check_uses_public_dns_and_ignores_local_hosts(): void
    {
        $this->fakeDig("203.0.113.10\n");

        $this->actingAs($this->user)->post('/weboldalak', [
            'domain' => 'example.com',
            'php_version' => '8.4',
            'ssl' => '1',
        ])->assertRedirect('/weboldalak')
            ->assertSessionHas('success');

        $site = Site::firstOrFail();
        $this->assertTrue($site->ssl);
        $this->assertContains('issueCert', array_column($this->agent->calls, 0));
        Process::assertRan(fn ($process) => is_array($process->command)
            && in_array('@1.1.1.1', $process->command, true)
            && in_array('example.com', $process->command, true)
            && in_array('A', $process->command, true));
    }

    public function test_site_ssl_warns_when_public_dns_points_elsewhere(): void
    {
        $this->fakeDig("127.0.1.1\n");

        $response = $this->actingAs($this->user)->post('/weboldalak', [
            'domain' => 'example.com',
            'php_version' => '8.4',
            'ssl' => '1',
        ])->assertRedirect('/weboldalak')
            ->assertSessionHas('warning');

        $warning = session('warning');
        $this->assertIsString($warning);
        $this->assertStringContainsString('A DNS még nem mutat erre a szerverre', $warning);
        $this->assertFalse(Site::firstOrFail()->ssl);
        $this->assertNotContains('issueCert', array_column($this->agent->calls, 0));
    }

    public function test_sites_page_syncs_stale_ssl_flag_when_valid_certificate_exists(): void
    {
        $site = Site::create([
            'domain' => 'example.com',
            'aliases' => [],
            'php_version' => '8.4',
            'user' => 'web1',
            'uid' => 1001,
            'gid' => 1001,
            'enabled' => true,
            'ssl' => false,
        ]);

        $this->agent->certList = [[
            'name' => 'example.com',
            'valid' => true,
            'domains' => ['example.com'],
            'issuer' => "Let's Encrypt",
            'not_after' => '2027-03-01T00:00:00+00:00',
            'days_left' => 40,
        ]];

        $this->actingAs($this->user)->get('/weboldalak')->assertOk()
            ->assertSee('Let’s Encrypt · 40 nap')
            ->assertDontSee('Nincs (HTTP)');

        $this->assertTrue($site->fresh()->ssl);
        $call = collect($this->agent->calls)->firstWhere(0, 'applySite');
        $this->assertIsArray($call);
        $this->assertTrue($call[1]['ssl']);
        $this->assertSame('example.com', $call[1]['domain']);
    }

    public function test_sites_page_does_not_enable_https_without_a_valid_certificate(): void
    {
        $site = Site::create([
            'domain' => 'example.com',
            'aliases' => [],
            'php_version' => '8.4',
            'user' => 'web1',
            'uid' => 1001,
            'gid' => 1001,
            'enabled' => true,
            'ssl' => false,
        ]);

        $this->agent->certList = [[
            'name' => 'example.com',
            'valid' => false,
            'domains' => ['example.com'],
            'issuer' => "Let's Encrypt",
            'not_after' => '2026-01-01T00:00:00+00:00',
            'days_left' => -1,
        ]];

        $this->actingAs($this->user)->get('/weboldalak')->assertOk()
            ->assertSee('Nincs (HTTP)');

        $this->assertFalse($site->fresh()->ssl);
        $this->assertNotContains('applySite', array_column($this->agent->calls, 0));
    }

    public function test_sites_page_reports_sync_failure_without_breaking(): void
    {
        $site = Site::create([
            'domain' => 'example.com',
            'aliases' => [],
            'php_version' => '8.4',
            'user' => 'web1',
            'uid' => 1001,
            'gid' => 1001,
            'enabled' => true,
            'ssl' => false,
        ]);

        $this->agent->failSites = true;
        $this->agent->certList = [[
            'name' => 'example.com',
            'valid' => true,
            'domains' => ['example.com'],
            'issuer' => "Let's Encrypt",
            'not_after' => '2027-03-01T00:00:00+00:00',
            'days_left' => 40,
        ]];

        $this->actingAs($this->user)->get('/weboldalak')->assertOk()
            ->assertSee('HTTPS állapot szinkronizálása:')
            ->assertSee('szimulált agent hiba')
            ->assertSee('Nincs (HTTP)');

        $this->assertFalse($site->fresh()->ssl);
    }

    public function test_site_ssl_reports_unreachable_public_dns_clearly(): void
    {
        $this->fakeDig('', true);

        $this->actingAs($this->user)->post('/weboldalak', [
            'domain' => 'example.com',
            'php_version' => '8.4',
            'ssl' => '1',
        ])->assertRedirect('/weboldalak')
            ->assertSessionHas('warning');

        $warning = session('warning');
        $this->assertIsString($warning);
        $this->assertStringContainsString('nyilvános DNS-lekérdezés nem érhető el', $warning);
        $this->assertFalse(Site::firstOrFail()->ssl);
        $this->assertNotContains('issueCert', array_column($this->agent->calls, 0));
    }
}
