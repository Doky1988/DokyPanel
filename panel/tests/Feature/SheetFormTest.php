<?php

namespace Tests\Feature;

use App\Models\DnsZone;
use App\Models\MailDomain;
use App\Models\Site;
use App\Models\User;
use App\Services\AgentClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Tests\Support\FakeAgent;
use Tests\TestCase;

class SheetFormTest extends TestCase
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
        Process::fake(fn () => Process::result(output: ''));
        $this->agent = new FakeAgent;
        $this->app->instance(AgentClient::class, $this->agent);
        $this->user = User::factory()->create();
    }

    private function site(string $domain = 'pelda.hu'): Site
    {
        return Site::create([
            'domain' => $domain, 'aliases' => [], 'php_version' => '8.4',
            'user' => 'web1', 'uid' => 1001, 'gid' => 1001, 'enabled' => true, 'ssl' => false,
        ]);
    }

    private function zone(string $domain = 'pelda.hu'): DnsZone
    {
        return DnsZone::create([
            'domain' => $domain,
            'nameservers' => ['ns1.'.$domain, 'ns2.'.$domain],
        ]);
    }

    private function mailDomain(string $domain = 'pelda.hu'): MailDomain
    {
        return MailDomain::create([
            'domain' => $domain,
            'dkim_selector' => 'dkim',
            'dkim_public' => 'v=DKIM1; k=rsa; p=TESTPUBLICKEY',
        ]);
    }

    public function test_firewall_dns_ftp_and_mail_creation_forms_live_in_sheets(): void
    {
        $this->site();
        $zone = $this->zone();
        $mailDomain = $this->mailDomain();

        $this->actingAs($this->user)->get('/tuzfal')->assertOk()
            ->assertSee('class="help-details"', false)
            ->assertSee('data-sheet-open="firewall-new"', false)
            ->assertSee('id="firewall-new"', false)
            ->assertSee('class="sheet-panel"', false)
            ->assertSee('Új tűzfalszabály')
            ->assertSee('Mégse')
            ->assertDontSee('class="firewall-layout"', false)
            ->assertDontSee('class="card firewall-form-card"', false);

        $this->actingAs($this->user)->get('/dns/'.$zone->id)->assertOk()
            ->assertSee('class="card fold-card"', false)
            ->assertSee('Delegálás a regisztrátornál')
            ->assertSee('data-sheet-open="dns-record-new"', false)
            ->assertSee('id="dns-record-new"', false)
            ->assertSee('Új DNS rekord')
            ->assertSee('Rekordtípusok súgója')
            ->assertSeeInOrder(['id="dns-record-new"', 'name="name"', 'name="content"', 'data-sheet-close'], false);

        $this->actingAs($this->user)->get('/ftp')->assertOk()
            ->assertSee('data-sheet-open="ftp-new"', false)
            ->assertSee('id="ftp-new"', false)
            ->assertSee('class="card fold-card"', false)
            ->assertSee('Kapcsolódás')
            ->assertSee('name="username"', false)
            ->assertDontSee('class="grid-half top"', false);

        $this->actingAs($this->user)->get('/levelezes/'.$mailDomain->id)->assertOk()
            ->assertSee('data-sheet-open="mail-mailbox-new"', false)
            ->assertSee('id="mail-mailbox-new"', false)
            ->assertSee('data-sheet-open="mail-alias-new"', false)
            ->assertSee('id="mail-alias-new"', false)
            ->assertSeeInOrder(['id="mail-mailbox-new"', 'name="local_part"', 'name="quota_mb"', 'id="mail-alias-new"', 'name="source"', 'name="destination"'], false)
            ->assertSee('placeholder="admin@pelda.hu"', false)
            ->assertSee('&lt;név&gt;@pelda.hu', false)
            ->assertDontSee('{{ $domain->domain }}')
            ->assertDontSee('class="grid-main top"', false)
            ->assertSee('Levelezési domain törlése');
    }

    public function test_site_database_zone_and_mail_domain_creation_forms_live_in_sheets(): void
    {
        $this->site('meglevo.hu');

        $this->actingAs($this->user)->get('/weboldalak')->assertOk()
            ->assertSee('data-sheet-open="site-new"', false)
            ->assertSee('id="site-new"', false)
            ->assertSee('name="php_version"', false)
            ->assertSee('name="aliases"', false)
            ->assertSee('name="ssl"', false)
            ->assertSee('Weboldal létrehozása')
            ->assertSee('Mégse')
            ->assertSee('203.0.113.10')
            ->assertDontSee('/weboldalak/uj', false);

        $this->actingAs($this->user)->get('/adatbazisok')->assertOk()
            ->assertSee('data-sheet-open="database-new"', false)
            ->assertSee('id="database-new"', false)
            ->assertSee('name="username"', false)
            ->assertSee('Adatbázis létrehozása')
            ->assertDontSee('/adatbazisok/uj', false);

        $this->actingAs($this->user)->get('/dns')->assertOk()
            ->assertSee('data-sheet-open="dns-zone-new"', false)
            ->assertSee('id="dns-zone-new"', false)
            ->assertSee('name="domain"', false)
            ->assertSee('Zóna létrehozása')
            ->assertDontSee('/dns/uj', false);

        $this->actingAs($this->user)->get('/levelezes')->assertOk()
            ->assertSee('data-sheet-open="mail-domain-new"', false)
            ->assertSee('id="mail-domain-new"', false)
            ->assertSee('name="domain"', false)
            ->assertSee('meglevo.hu')
            ->assertSee('mail.server.example.com')
            ->assertSee('203.0.113.10')
            ->assertSee('Domain létrehozása')
            ->assertDontSee('/levelezes/uj', false);

        $dashboard = $this->actingAs($this->user)->get('/')->assertOk();
        $dashboard->assertSee('<a class="btn primary" href="'.route('sites.index').'"><svg class="ic"><use href="#i-plus"></use></svg>Új weboldal</a>', false)
            ->assertDontSee(route('sites.index', ['uj' => 'weboldal']), false);
        $this->actingAs($this->user)->get('/weboldalak?uj=weboldal')->assertOk()
            ->assertSee('data-sheet-open="site-new"', false)
            ->assertDontSee('id="site-new" data-sheet data-auto-open', false);
    }

    public function test_legacy_create_pages_return_not_found(): void
    {
        foreach (['/weboldalak/uj', '/adatbazisok/uj', '/dns/uj', '/levelezes/uj'] as $url) {
            $this->actingAs($this->user)->get($url)->assertNotFound();
        }
    }

    public function test_validation_errors_reopen_the_new_entity_sheets(): void
    {
        $this->actingAs($this->user)->from('/weboldalak')->post('/weboldalak', [
            'domain' => 'nem-domain', 'php_version' => '8.4',
        ])->assertSessionHasErrors('domain');
        $this->actingAs($this->user)->get('/weboldalak')->assertOk()
            ->assertSee('id="site-new" data-sheet data-auto-open', false)
            ->assertSee('value="nem-domain"', false);

        $this->actingAs($this->user)->from('/adatbazisok')->post('/adatbazisok', [
            'name' => 'Nagy Betű', 'username' => 'rossz-név', 'password' => "rövid ' jelszó",
        ])->assertSessionHasErrors(['name', 'username', 'password']);
        $this->actingAs($this->user)->get('/adatbazisok')->assertOk()
            ->assertSee('id="database-new" data-sheet data-auto-open', false)
            ->assertSee('value="Nagy Betű"', false)
            ->assertSee('value="rossz-név"', false);

        $this->zone();
        $this->actingAs($this->user)->from('/dns')->post('/dns', ['domain' => 'pelda.hu'])
            ->assertSessionHasErrors('domain');
        $this->actingAs($this->user)->get('/dns')->assertOk()
            ->assertSee('id="dns-zone-new" data-sheet data-auto-open', false)
            ->assertSee('value="pelda.hu"', false);

        $this->mailDomain();
        $this->actingAs($this->user)->from('/levelezes')->post('/levelezes', ['domain' => 'pelda.hu'])
            ->assertSessionHasErrors('domain');
        $this->actingAs($this->user)->get('/levelezes')->assertOk()
            ->assertSee('id="mail-domain-new" data-sheet data-auto-open', false)
            ->assertSee('value="pelda.hu"', false);
    }

    public function test_agent_errors_show_inside_the_new_entity_sheets(): void
    {
        $this->agent->failSites = true;
        $this->actingAs($this->user)->from('/weboldalak')->post('/weboldalak', [
            'domain' => 'hiba.hu', 'php_version' => '8.4',
        ])->assertRedirect('/weboldalak')->assertSessionHas('error');
        $this->actingAs($this->user)->get('/weboldalak')->assertOk()
            ->assertSee('id="site-new" data-sheet data-auto-open', false)
            ->assertSee('A weboldal létrehozása sikertelen: szimulált agent hiba');

        $this->agent->failMail = true;
        $this->actingAs($this->user)->from('/levelezes')->post('/levelezes', [
            'domain' => 'hibamail.hu',
        ])->assertRedirect('/levelezes')->assertSessionHas('error');
        $this->actingAs($this->user)->get('/levelezes')->assertOk()
            ->assertSee('id="mail-domain-new" data-sheet data-auto-open', false)
            ->assertSee('A levelezési domain létrehozása sikertelen: szimulált mail hiba');
    }

    public function test_validation_errors_reopen_only_the_matching_sheet(): void
    {
        $this->actingAs($this->user)->from('/tuzfal')->post('/tuzfal', [
            'action' => 'allow', 'port' => 'abc', 'proto' => 'tcp',
        ])->assertSessionHasErrors('port');
        $this->actingAs($this->user)->get('/tuzfal')->assertOk()
            ->assertSee('id="firewall-new" data-sheet data-auto-open', false)
            ->assertSee('value="abc"', false)
            ->assertSee('A port vagy porttartomány formátuma: 443 vagy 40110:40210.');

        $zone = $this->zone();
        $this->actingAs($this->user)->from('/dns/'.$zone->id)->post('/dns/'.$zone->id.'/rekordok', [
            'name' => '', 'type' => 'A', 'content' => '203.0.113.10', 'ttl' => '300',
        ])->assertSessionHasErrors('name');
        $this->actingAs($this->user)->get('/dns/'.$zone->id)->assertOk()
            ->assertSee('id="dns-record-new" data-sheet data-auto-open', false)
            ->assertSee('value="203.0.113.10"', false);

        $site = $this->site();
        $this->actingAs($this->user)->from('/ftp')->post('/ftp', [
            'site_id' => $site->id, 'username' => 'a', 'password' => '',
        ])->assertSessionHasErrors('username');
        $this->actingAs($this->user)->get('/ftp')->assertOk()
            ->assertSee('id="ftp-new" data-sheet data-auto-open', false)
            ->assertSee('value="a"', false);

        $domain = $this->mailDomain();
        $this->actingAs($this->user)->from('/levelezes/'.$domain->id)->post('/levelezes/'.$domain->id.'/postafiak', [
            'local_part' => '', 'quota_mb' => '1024',
        ])->assertSessionHasErrors('local_part');
        $html = $this->actingAs($this->user)->get('/levelezes/'.$domain->id)->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<dialog[^>]*id="mail-mailbox-new"[^>]*data-auto-open/', $html);
        $this->assertDoesNotMatchRegularExpression('/<dialog[^>]*id="mail-alias-new"[^>]*data-auto-open/', $html);

        $this->actingAs($this->user)->from('/levelezes/'.$domain->id)->post('/levelezes/'.$domain->id.'/aliasok', [
            'source' => 'info', 'destination' => 'nem-email',
        ])->assertSessionHasErrors('destination');
        $html = $this->actingAs($this->user)->get('/levelezes/'.$domain->id)->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<dialog[^>]*id="mail-alias-new"[^>]*data-auto-open/', $html);
        $this->assertDoesNotMatchRegularExpression('/<dialog[^>]*id="mail-mailbox-new"[^>]*data-auto-open/', $html);
        $this->assertStringContainsString('value="info"', $html);
    }

    public function test_agent_error_in_a_sheet_is_visible_inside_the_reopened_sheet(): void
    {
        $this->actingAs($this->user)->from('/tuzfal')->post('/tuzfal', [
            'action' => 'deny', 'port' => '22', 'proto' => 'tcp',
        ])->assertSessionHas('error');

        $this->actingAs($this->user)->get('/tuzfal')->assertOk()
            ->assertSee('id="firewall-new" data-sheet data-auto-open', false)
            ->assertSee('A szabály nem került hozzáadásra: az SSH portjának (22) tiltása nem engedélyezett');
    }

    public function test_sheet_javascript_and_mobile_css_guard_against_overflow(): void
    {
        $js = file_get_contents(public_path('js/dokypanel.js'));
        foreach ([
            'data-sheet-open', 'data-sheet-close', 'dialog[data-sheet]', 'showModal',
            'data-auto-open', 'sheet-open', 'data-sheet-autofocus', 'preventScroll',
        ] as $needle) {
            $this->assertStringContainsString($needle, $js);
        }

        $css = file_get_contents(public_path('css/dokypanel.css'));
        foreach ([
            '.sheet{position:fixed;inset:0;width:100%;max-width:100%;',
            '.sheet[open]{display:flex;justify-content:flex-end;align-items:stretch}',
            '.sheet-panel{width:min(32rem,100%);max-width:100%;min-width:0;',
            '.sheet-body{flex:1 1 auto;min-width:0;min-height:0;overflow-x:hidden;overflow-y:auto;',
            '.sheet-body .form-grid{grid-template-columns:repeat(auto-fit,minmax(min(100%,13rem),1fr));',
            '.sheet-body .field-wide{grid-column:1/-1}',
            '.fold-card > summary{',
            '.help-details-body{',
        ] as $needle) {
            $this->assertStringContainsString($needle, $css);
        }

        $start = strpos($css, '@media (max-width:48em)');
        $end = strpos($css, '@media (max-width:20em)', $start);
        $mobile = substr($css, $start, $end - $start);
        $this->assertStringContainsString('.sheet[open]{align-items:flex-end}', $mobile);
        $this->assertStringContainsString('.sheet-panel{width:100%;height:auto;max-height:92vh;max-height:92dvh;', $mobile);
        $this->assertStringContainsString('.alert > div{min-width:0;overflow-wrap:anywhere}', $css);
        $this->assertStringContainsString('max-height:100vh;max-height:100dvh', $css);
        $this->assertStringContainsString('.card-head > .badge{max-width:100%;white-space:normal;text-align:right}', $css);
        $this->assertStringNotContainsString('.record-form', $css);
        $this->assertStringContainsString('.sheet-body .form-grid{grid-template-columns:minmax(0,1fr)}', $mobile);
        $this->assertStringContainsString('padding:.875rem .875rem calc(1rem + env(safe-area-inset-bottom,0rem))', $mobile);
    }
}
