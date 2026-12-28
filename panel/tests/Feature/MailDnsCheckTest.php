<?php

namespace Tests\Feature;

use App\Models\DnsZone;
use App\Models\MailDomain;
use App\Models\User;
use App\Services\AgentClient;
use App\Support\MailDns;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Tests\Support\FakeAgent;
use Tests\TestCase;

class MailDnsCheckTest extends TestCase
{
    use RefreshDatabase;

    private FakeAgent $agent;

    private User $user;

    private string $dkimPublic = 'v=DKIM1; k=rsa; p=ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789abcdefghijklmnopqrstuvwxyz';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'dokypanel.panel_host' => 'panel.example.com',
            'dokypanel.server_hostname' => 'server.example.com',
            'dokypanel.dmarc_rua' => 'dmarc@example.net',
        ]);
        $this->agent = new FakeAgent;
        $this->agent->publicIpv4 = '';
        $this->app->instance(AgentClient::class, $this->agent);
        $this->user = User::factory()->create();
    }

    /**
     * Fake the dig lookups. Answers are keyed by "<name> <type>"; false means a failed dig run.
     */
    private function fakeDns(array $overrides = []): void
    {
        $answers = array_merge([
            'pelda.example MX' => "10 mail.pelda.example.\n",
            '_dmarc.pelda.example TXT' => "\"v=DMARC1; p=none;\"\n",
            'dkim._domainkey.pelda.example TXT' => "\"v=DKIM1; k=rsa; p=ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789abcdefghijkl\" \"mnopqrstuvwxyz\"\n",
            'pelda.example TXT' => "\"v=spf1 mx -all\"\n",
            'pelda.example NS' => "hydrogen.ns.hetzner.com.\noxygen.ns.hetzner.com.\n",
        ], $overrides);

        Process::fake(function ($process) use ($answers) {
            $cmd = is_array($process->command) ? $process->command : preg_split('/\s+/', (string) $process->command);
            $key = ($cmd[count($cmd) - 2] ?? '').' '.($cmd[count($cmd) - 1] ?? '');
            $answer = $answers[$key] ?? '';
            if ($answer === false) {
                return Process::result(output: '', exitCode: 1);
            }

            return Process::result(output: $answer);
        });
    }

    private function model(): MailDomain
    {
        return new MailDomain(['domain' => 'pelda.example', 'dkim_selector' => 'dkim', 'dkim_public' => $this->dkimPublic]);
    }

    public function test_check_reads_public_dns_with_dig_including_split_dkim_txt_chunks(): void
    {
        $this->fakeDns();

        $checks = MailDns::check($this->model(), '');

        $this->assertSame(['mx' => true, 'spf' => true, 'dmarc' => true, 'dkim' => true, 'ptr' => false], $checks);
        Process::assertRan(fn ($process) => is_array($process->command) && in_array('@1.1.1.1', $process->command, true) && in_array('MX', $process->command, true));
    }

    public function test_check_reads_ptr_from_public_dns_with_dig(): void
    {
        $this->fakeDns([
            '10.113.0.203.in-addr.arpa PTR' => "server.example.com.\n",
        ]);

        $checks = MailDns::check($this->model(), '203.0.113.10');

        $this->assertTrue($checks['ptr']);
        Process::assertRan(fn ($process) => is_array($process->command)
            && in_array('@1.1.1.1', $process->command, true)
            && in_array('PTR', $process->command, true)
            && in_array('10.113.0.203.in-addr.arpa', $process->command, true));
    }

    public function test_check_reports_wrong_ptr_from_public_dns(): void
    {
        $this->fakeDns([
            '10.113.0.203.in-addr.arpa PTR' => "wrong.example.com.\n",
        ]);

        $checks = MailDns::check($this->model(), '203.0.113.10');

        $this->assertFalse($checks['ptr']);
    }

    public function test_check_reports_missing_spf_and_wrong_mx_target(): void
    {
        // konkurens (más domainre mutató) MX és hiányzó SPF
        $this->fakeDns([
            'pelda.example MX' => "10 mail.mas-domain.example.\n",
            'pelda.example TXT' => "\"google-site-verification=abc\"\n",
        ]);

        $checks = MailDns::check($this->model(), '');

        $this->assertFalse($checks['mx']);
        $this->assertFalse($checks['spf']);
        $this->assertTrue($checks['dmarc']);
        $this->assertTrue($checks['dkim']);
    }

    public function test_dig_parsers_and_failure_fallback(): void
    {
        $this->assertSame(
            ['mail.pelda.example', 'backup.pelda.example'],
            MailDns::parseMxLines(["10 mail.pelda.example.", "20 backup.pelda.example."])
        );
        $this->assertSame([], MailDns::parseMxLines(['nonsense']));

        $this->assertSame(
            ['v=spf1 mx -all', 'v=DKIM1; k=rsa; p=ABCDEFGH'],
            MailDns::parseTxtLines(["\"v=spf1 mx -all\"", "\"v=DKIM1; k=rsa; p=ABCD\" \"EFGH\""])
        );

        $this->fakeDns(['pelda.example MX' => false]);
        $this->assertNull(MailDns::dig('pelda.example', 'MX'), 'sikertelen dig esetén null (fallback a dns_get_record-ra)');
        $this->assertNull(MailDns::dig('pelda.example', 'NOTATYPE'));
        $this->assertNull(MailDns::dig('pelda.example; rm -rf /', 'MX'));
    }

    public function test_public_nameservers_are_parsed_and_sorted(): void
    {
        $this->fakeDns([
            'pelda.example NS' => "oxygen.ns.hetzner.com.\nhydrogen.ns.hetzner.com.\noxygen.ns.hetzner.com.\n",
        ]);

        $this->assertSame(['hydrogen.ns.hetzner.com', 'oxygen.ns.hetzner.com'], MailDns::publicNameservers('pelda.example'));
    }

    public function test_domain_page_points_to_the_external_dns_provider_when_not_delegated_to_bind(): void
    {
        $this->fakeDns();
        $domain = MailDomain::create(['domain' => 'pelda.example', 'dkim_selector' => 'dkim', 'dkim_public' => $this->dkimPublic]);
        DnsZone::create(['domain' => 'pelda.example']);

        $this->actingAs($this->user)->get('/levelezes/'.$domain->id)->assertOk()
            ->assertSee('külső DNS-szolgáltatónál')
            ->assertSee('hydrogen.ns.hetzner.com')
            ->assertSee('oxygen.ns.hetzner.com')
            ->assertSee('BIND zóna frissítése')
            ->assertSeeInOrder(['MX rekord (pelda.example)', 'Rendben'])
            ->assertSeeInOrder(['SPF (TXT)', 'Rendben'])
            ->assertSeeInOrder(['DKIM (dkim._domainkey)', 'Rendben'])
            ->assertDontSee('nyilvános névkiszolgálói is a szerverre mutatnak');
    }

    public function test_domain_page_recommends_the_bind_sync_when_nameservers_point_to_the_server(): void
    {
        $this->fakeDns([
            'pelda.example NS' => "ns1.pelda.example.\nns2.pelda.example.\n",
        ]);
        $domain = MailDomain::create(['domain' => 'pelda.example', 'dkim_selector' => 'dkim', 'dkim_public' => $this->dkimPublic]);
        DnsZone::create(['domain' => 'pelda.example']);

        $this->actingAs($this->user)->get('/levelezes/'.$domain->id)->assertOk()
            ->assertSee('BIND zónájában')
            ->assertSee('nyilvános névkiszolgálói is a szerverre mutatnak')
            ->assertSee('ns1.pelda.example')
            ->assertDontSee('külső DNS-szolgáltatónál');
    }
}
