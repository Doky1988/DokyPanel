<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AgentClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeAgent;
use Tests\TestCase;

class DashboardAppsTest extends TestCase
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

    public function test_dashboard_replaces_the_services_card_with_the_applications_card(): void
    {
        $response = $this->actingAs($this->user)->get('/');
        $html = $response->assertOk()
            ->assertSee('Alkalmazások')
            ->assertSee('A szerveren lévő szoftverek aktuális verziói')
            ->assertSee('<details class="card app-details" open>', false)
            ->assertSee('Operációs rendszer')
            ->assertSee('Debian 13 · 64-bit')
            ->assertSee('app-role">Panel<', false)
            ->assertSee('app-role">Agent (Go)<', false)
            ->assertSee('Go 1.27.5')
            ->assertSee('Mag (Kernel)')
            ->assertSee('6.12.122')
            ->assertSee('Apache 2.4.72')
            ->assertSee('BIND 9.20.30')
            ->assertSee('PHP 8.4.29')
            ->assertSee('MariaDB 11.8.9')
            ->assertSee('ProFTPD 1.3.8c')
            ->assertSee('Postfix 3.10.13')
            ->assertSee('Dovecot 2.4.1')
            ->assertSee('Rspamd 4.3.4')
            ->assertSee('ClamAV 1.4.6')
            ->assertSee('phpMyAdmin 5.2.3')
            ->assertSee('Roundcube 1.7.7')
            ->assertSee('OpenSSL 3.5.10')
            ->assertSee('curl 8.14.1')
            ->assertSee('Redis 8.0.2')
            ->assertSee('Certbot 4.0.0')
            ->assertSee('DokyPanel '.config('dokypanel.version'))
            ->assertDontSee('DokyPanel panel')
            ->assertSee('Tanúsítványkezelés')
            ->assertDontSee('Webmail megnyitása')
            ->assertDontSee('phpMyAdmin megnyitása')
            ->assertDontSee('restic')
            ->assertDontSee('rclone')
            ->assertDontSee('Rclone')
            ->getContent();

        // a sorok a KeyHelp-példa szerinti sorrendben jelennek meg
        $response->assertSeeInOrder([
            'Debian 13 · 64-bit',
            'DokyPanel '.config('dokypanel.version'),
            'Go 1.27.5',
            '6.12.122',
            'Apache 2.4.72',
            'BIND 9.20.30',
            'PHP 8.4.29',
            'MariaDB 11.8.9',
            'ProFTPD 1.3.8c',
            'Postfix 3.10.13',
            'Dovecot 2.4.1',
            'Rspamd 4.3.4',
            'ClamAV 1.4.6',
            'phpMyAdmin 5.2.3',
            'Roundcube 1.7.7',
            'OpenSSL 3.5.10',
            'curl 8.14.1',
            'Certbot 4.0.0',
            'Redis 8.0.2',
        ]);

        // a régi dashboard Szolgáltatások kártya (svc lista) eltűnt
        $this->assertStringNotContainsString('Nincs elérhető szolgáltatáslista.', $html);
        $this->assertStringNotContainsString('class="svc-ic"', $html);
        // az Alkalmazások kártyán belül nincs megnyitó link
        $this->assertMatchesRegularExpression('/<details class="card app-details" open>.*?<\/details>/s', $html);
        preg_match('/<details class="card app-details" open>(.*?)<\/details>/s', $html, $m);
        $card = $m[1] ?? '';
        $this->assertStringContainsString('Alkalmazások', $card);
        $this->assertStringNotContainsString('Webmail megnyitása', $card);
        $this->assertStringNotContainsString('phpMyAdmin megnyitása', $card);
        $this->assertStringNotContainsString('Megnyitás', $card);
        $this->assertStringNotContainsString('8.5.14', $card);
        $this->assertStringNotContainsString('(trixie)', $card);
        $this->assertStringNotContainsString('GNU/Linux', $card);
        $this->assertStringNotContainsString('Rendszer-szolgáltatások', $card);
        $this->assertStringNotContainsString('Kezelés', $card);
        $this->assertStringNotContainsString(route('services.index'), $card);
    }

    public function test_dashboard_handles_unavailable_app_info_gracefully(): void
    {
        $this->agent->failAppInfo = true;

        $this->actingAs($this->user)->get('/')->assertOk()
            ->assertSee('Az alkalmazásverziók jelenleg nem érhetők el.')
            ->assertDontSee('Rendszer-szolgáltatások');
    }

    public function test_update_available_badge_is_shown_for_phpmyadmin_and_roundcube(): void
    {
        $this->agent->pmaInfo = array_merge($this->agent->pmaInfo, [
            'latest' => '5.2.4', 'update_available' => true, 'can_update' => true,
        ]);
        $this->agent->rcInfo = array_merge($this->agent->rcInfo, [
            'latest' => '1.7.8', 'update_available' => true, 'can_update' => true,
        ]);

        $html = $this->actingAs($this->user)->get('/')->assertOk()
            ->assertSee('Frissíthető')
            ->getContent();
        $this->assertSame(2, substr_count($html, 'Frissíthető</span>'));
        $this->assertMatchesRegularExpression('/phpMyAdmin 5\.2\.3 <span class="badge amber"[^>]*>Frissíthető<\/span>/', $html);
        $this->assertMatchesRegularExpression('/Roundcube 1\.7\.7 <span class="badge amber"[^>]*>Frissíthető<\/span>/', $html);
    }

    public function test_panel_update_available_badge_is_shown_on_the_panel_row(): void
    {
        $this->agent->panelInfo = array_merge($this->agent->panelInfo, [
            'latest' => '0.15.1', 'update_available' => true,
        ]);
        $html = $this->actingAs($this->user)->get('/')->assertOk()
            ->assertSee('DokyPanel '.config('dokypanel.version'))
            ->assertSee('Frissíthető')
            ->getContent();
        $this->assertMatchesRegularExpression('/DokyPanel [0-9.]+ <span class="badge amber"[^>]*>Frissíthető<\/span>/', $html);
    }

    public function test_dashboard_marks_outdated_go_agent_build(): void
    {
        $this->agent->appInfo['go'] = '1.24.4';
        $this->agent->goInfo = array_merge($this->agent->goInfo, [
            'installed' => '1.24.4', 'latest' => '1.27.5',
            'supported' => ['1.27.5', '1.26.12'], 'outdated' => true,
        ]);

        $html = $this->actingAs($this->user)->get('/')->assertOk()
            ->assertSee('Go 1.24.4')
            ->assertSee('Frissítés kell')
            ->getContent();

        $this->assertMatchesRegularExpression(
            '/Agent \(Go\).*?Go 1\.24\.4 <span class="badge amber"[^>]*>Frissítés kell<\/span>/s',
            $html
        );
    }

    public function test_dashboard_card_titles_carry_icons(): void
    {
        $this->actingAs($this->user)->get('/')->assertOk()
            ->assertSee('<div class="card-title"><svg class="ic"><use href="#i-dashboard"></use></svg>Alkalmazások</div>', false)
            ->assertSee('<div class="card-title"><svg class="ic"><use href="#i-activity"></use></svg>Rendszer terhelés</div>', false)
            ->assertSee('<div class="card-title"><svg class="ic"><use href="#i-clock"></use></svg>Legutóbbi műveletek</div>', false)
            ->assertSee('<div class="card-title"><svg class="ic"><use href="#i-shield-check"></use></svg>Tanúsítványok</div>', false);
    }

    public function test_dashboard_uses_one_balanced_grid_with_stacked_left_cards(): void
    {
        $html = $this->actingAs($this->user)->get('/')->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'class="grid-main"'));
        $this->assertSame(2, substr_count($html, '<div class="stack">'));
        $this->assertStringContainsString('class="kpi-foot">MariaDB 11.8.9</div>', $html);
        $this->assertMatchesRegularExpression(
            '/<div class="grid-main">\s*<div class="stack">.*?Rendszer terhelés.*?Legutóbbi műveletek.*?Tanúsítványok.*?<\/div>\s*<div class="stack">.*?Alkalmazások.*?<\/div>\s*<\/div>/s',
            $html
        );
    }

    public function test_services_page_remains_unchanged(): void
    {
        $this->actingAs($this->user)->get('/szolgaltatasok')->assertOk()
            ->assertSee('Szolgáltatások')
            ->assertSee('Verzió')
            ->assertSee('2.4.62')
            ->assertDontSee('A szerveren lévő szoftverek aktuális verziói');
    }

    public function test_services_page_requests_fresh_agent_data(): void
    {
        $this->actingAs($this->user)->get('/szolgaltatasok')->assertOk();

        $serviceCalls = array_values(array_filter(
            $this->agent->calls,
            fn (array $call): bool => ($call[0] ?? '') === 'services'
        ));
        $this->assertSame([['services', true]], $serviceCalls);
    }

    public function test_dashboard_uses_fresh_agent_data_after_updates(): void
    {
        $this->agent->pmaInfo = array_merge($this->agent->pmaInfo, [
            'latest' => '5.2.4', 'update_available' => true, 'can_update' => true,
        ]);
        $this->agent->panelInfo = array_merge($this->agent->panelInfo, [
            'latest' => '0.17.29', 'update_available' => true,
        ]);

        $this->actingAs($this->user)->get('/')->assertOk()
            ->assertSee('Rspamd 4.3.4')
            ->assertSee('phpMyAdmin 5.2.3')
            ->assertSee('Frissíthető');

        // Az agent válasza frissítés után azonnal változik: a panel nem tarthat
        // hosszú életű másolatot a régi verziókról vagy a „Frissíthető” jelzésről.
        $this->agent->appInfo['rspamd'] = '4.3.5';
        $this->agent->appInfo['phpmyadmin'] = '5.2.4';
        $this->agent->pmaInfo = array_merge($this->agent->pmaInfo, [
            'installed' => '5.2.4', 'latest' => '5.2.4', 'update_available' => false, 'can_update' => false,
        ]);
        $this->agent->panelInfo = array_merge($this->agent->panelInfo, [
            'installed' => config('dokypanel.version'), 'latest' => config('dokypanel.version'),
            'update_available' => false,
        ]);

        $this->actingAs($this->user)->get('/')->assertOk()
            ->assertSee('Rspamd 4.3.5')
            ->assertSee('phpMyAdmin 5.2.4')
            ->assertDontSee('Frissíthető');
    }
}
