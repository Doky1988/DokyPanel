<?php

namespace Tests\Feature;

use App\Models\MailDomain;
use App\Models\User;
use App\Services\AgentClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Tests\Support\FakeAgent;
use Tests\TestCase;

class DesktopLayoutTest extends TestCase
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

    public function test_desktop_css_breakpoints_tables_and_centered_form_cards(): void
    {
        $css = file_get_contents(public_path('css/dokypanel.css'));

        $this->assertStringContainsString(
            '.grid-main{display:grid;grid-template-columns:minmax(0,2fr) minmax(0,1fr);gap:var(--gap);align-items:start}',
            $css
        );
        $this->assertStringContainsString('.cap-md{width:100%;max-width:52rem;margin-inline:auto;min-width:0}', $css);
        $this->assertStringContainsString('.firewall-layout{display:grid;grid-template-columns:minmax(0,1.6fr) minmax(0,1fr);gap:var(--gap);align-items:start}', $css);
        $this->assertStringContainsString('@media (max-width:90em)', $css);
        $this->assertStringContainsString('.firewall-layout{grid-template-columns:minmax(0,1fr)}', $css);
        $this->assertStringContainsString('@media (max-width:80em)', $css);
        $this->assertStringNotContainsString('.table-card table,table.table-wide{min-width:45rem}', $css);
        $this->assertStringContainsString('table-wide{min-width:45rem}', $css);
        $this->assertStringContainsString('.upd-apps{display:grid;grid-template-columns:repeat(3,minmax(0,1fr))', $css);

        $mobileStart = strpos($css, '@media (max-width:48em)');
        $mobileEnd = strpos($css, '@media (max-width:20em)', $mobileStart);
        $mobileBlock = substr($css, $mobileStart, $mobileEnd - $mobileStart);
        $this->assertStringContainsString('.upd-apps{grid-template-columns:minmax(0,1fr)}', $mobileBlock);

        // a 64em-es blokkban esnek össze a fő grid-ek (nem 76em-nél, hogy 1280 px-en maradjon 2 oszlop)
        $start = strpos($css, '@media (max-width:64em)');
        $end = strpos($css, '@media (max-width:48em)', $start);
        $block = substr($css, $start, $end - $start);
        $this->assertStringContainsString('.grid-main,.grid-half,.settings-grid{grid-template-columns:minmax(0,1fr)}', $block);
    }

    public function test_layout_views_use_full_width_history_and_balanced_forms(): void
    {
        $this->actingAs($this->user)->get('/karbantartas')->assertOk()
            ->assertSeeInOrder(['Automatikus karbantartás', 'Állapot', 'Visszatartott csomagok', 'Előzmények'])
            ->assertSee('Előzmények');

        $this->actingAs($this->user)->get('/ftp')->assertOk()
            ->assertSeeInOrder(['FTP fiókok', 'class="grid-half top"', 'Új FTP fiók', 'Kapcsolódás'], false);

        Process::fake(fn () => Process::result(output: ''));
        $domain = MailDomain::create(['domain' => 'pelda.hu', 'dkim_selector' => 'dkim', 'dkim_public' => 'v=DKIM1; p=abc']);
        $this->actingAs($this->user)->get('/levelezes/'.$domain->id)->assertOk()
            ->assertSeeInOrder(['DNS ellenőrzés', 'Postafiókok', 'class="grid-main top"', 'Aliasok és továbbítások', 'Új postafiók'], false)
            ->assertSee('Levelezési domain törlése');
    }
}
