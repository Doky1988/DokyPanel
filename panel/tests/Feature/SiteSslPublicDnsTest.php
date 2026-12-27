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
