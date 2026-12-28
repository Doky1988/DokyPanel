<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AgentClient;
use App\Support\Format;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Support\FakeAgent;
use Tests\TestCase;

class UpdateManagementTest extends TestCase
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

    private function pmaWith(array $overrides): array
    {
        return array_merge($this->agent->pmaInfo, $overrides);
    }

    private function rcWith(array $overrides): array
    {
        return array_merge($this->agent->rcInfo, $overrides);
    }

    // ---------- Rendszerállapot oldal ----------

    public function test_system_page_shows_update_button_and_phpmyadmin_block(): void
    {
        $this->actingAs($this->user)->get('/rendszerallapot')->assertOk()
            ->assertSee('Összes frissítése most')
            ->assertSee(route('system.updates.apply'), false)
            ->assertSee('phpMyAdmin')
            ->assertSee('Telepített verzió')
            ->assertSee('5.2.3')
            ->assertSee('Legújabb elérhető')
            ->assertSee('Naprakész')
            ->assertSee('a rendszer soha nem indul újra magától', false)
            ->assertDontSee('phpMyAdmin frissítése (')
            ->assertDontSee('Újraindítás most');
    }

    public function test_updates_card_uses_grouped_blocks_and_collapsible_help(): void
    {
        $html = $this->actingAs($this->user)->get('/rendszerallapot')->assertOk()->getContent();

        $this->assertStringContainsString('class="upd-block"', $html);
        $this->assertStringContainsString('Csomagfrissítések', $html);
        $this->assertStringContainsString('Alkalmazások és panel', $html);
        $this->assertSame(4, substr_count($html, 'class="upd-app '));
        $this->assertStringContainsString('Frissíthető csomagok (2)', $html);
        $this->assertStringContainsString('Hogyan működik az automatikus frissítés?', $html);
        $this->assertMatchesRegularExpression('/<details class="upd-details">\s*<summary>Hogyan működik az automatikus frissítés\?<\/summary>/', $html);
        $this->assertStringNotContainsString('<details class="upd-details" open', $html);
    }

    public function test_updates_card_shows_clean_all_up_to_date_state(): void
    {
        $this->agent->updates = ['total' => 0, 'security' => 0, 'list' => []];

        $this->actingAs($this->user)->get('/rendszerallapot')->assertOk()
            ->assertSee('Minden csomag naprakész.')
            ->assertDontSee('Összes frissítése most')
            ->assertDontSee('Frissíthető csomagok (');
    }

    public function test_system_page_shows_go_agent_build_status_and_update_guide(): void
    {
        $this->actingAs($this->user)->get('/rendszerallapot')->assertOk()
            ->assertSee('Agent (Go)')
            ->assertSee('Go 1.27.5')
            ->assertSee('Támogatott Go')
            ->assertSee('Támogatott: 1.27.5, 1.26.12')
            ->assertSee('Naprakész')
            ->assertDontSee('Go frissítés kell')
            ->assertSee('Frissítési útmutató')
            ->assertSee('Automatikus')
            ->assertSee('A panelről indítható')
            ->assertSee('Kézi teendő')
            ->assertSee('A DokyPanel frissítése hozza a Laravelt és a panel függőségeit is.')
            ->assertSee('A szerver soha nem indul újra magától');

        $this->assertContains('goInfo', array_column($this->agent->calls, 0));
    }

    public function test_go_card_warns_when_agent_go_version_is_outdated(): void
    {
        $this->agent->goInfo = array_merge($this->agent->goInfo, [
            'installed' => '1.24.4', 'latest' => '1.27.5',
            'supported' => ['1.27.5', '1.26.12'], 'outdated' => true,
        ]);

        $this->actingAs($this->user)->get('/rendszerallapot')->assertOk()
            ->assertSee('Go frissítés kell')
            ->assertSee('Go 1.24.4')
            ->assertSee('frissítsd a Go-t a szerveren, majd fordítsd újra az agentet')
            ->assertSee('A panel ezt nem frissíti automatikusan.')
            ->assertDontSee('Go frissítése (');
    }

    public function test_go_card_handles_unreachable_go_dev_and_agent_errors(): void
    {
        $this->agent->goInfo = array_merge($this->agent->goInfo, [
            'reachable' => false, 'latest' => '', 'supported' => [], 'error' => 'a go.dev kiadáslista nem érhető el',
        ]);

        $this->actingAs($this->user)->get('/rendszerallapot')->assertOk()
            ->assertSee('Agent (Go)')
            ->assertSee('Go 1.27.5')
            ->assertSee('nem ellenőrizhető')
            ->assertDontSee('Go frissítés kell');

        $this->agent->failGoInfo = true;
        $this->actingAs($this->user)->get('/rendszerallapot')->assertOk()
            ->assertSee('A Go állapota nem kérdezhető le');
    }

    public function test_phpmyadmin_update_button_only_appears_for_a_newer_same_major_release(): void
    {
        $this->agent->pmaInfo = $this->pmaWith([
            'latest' => '5.2.4', 'update_available' => true, 'can_update' => true,
        ]);

        $this->actingAs($this->user)->get('/rendszerallapot')->assertOk()
            ->assertSee('Új verzió érhető el: 5.2.4')
            ->assertSee('phpMyAdmin frissítése (5.2.4)')
            ->assertSee(route('system.phpmyadmin.update'), false);

        $this->agent->pmaInfo = $this->pmaWith([
            'latest' => '6.0.0', 'update_available' => true, 'can_update' => false, 'major_update' => true,
        ]);

        $this->actingAs($this->user)->get('/rendszerallapot')->assertOk()
            ->assertSee('Újabb főverzió (6.0.0) – kézi frissítés')
            ->assertDontSee('phpMyAdmin frissítése (');
    }

    public function test_phpmyadmin_block_handles_unreachable_version_info(): void
    {
        $this->agent->pmaInfo = $this->pmaWith(['reachable' => false, 'latest' => '', 'date' => '']);

        $this->actingAs($this->user)->get('/rendszerallapot')->assertOk()
            ->assertSee('nem ellenőrizhető')
            ->assertSee('Nem ellenőrizhető')
            ->assertDontSee('phpMyAdmin frissítése (');

        $this->agent->failPmaInfo = true;

        $this->actingAs($this->user)->get('/rendszerallapot')->assertOk()
            ->assertSee('A phpMyAdmin állapota nem kérdezhető le');
    }

    public function test_panel_update_check_button_forces_agent_refresh(): void
    {
        $this->actingAs($this->user)->get('/rendszerallapot')->assertOk()
            ->assertSee('Frissítés keresése')
            ->assertSee('data-async-panel-check', false)
            ->assertSee(route('system.update_check'), false);

        $this->agent->panelInfo = array_merge($this->agent->panelInfo, [
            'latest' => '0.16.0', 'update_available' => true, 'reachable' => true,
        ]);

        $res = $this->actingAs($this->user)->post('/rendszerallapot/frissites-kereses');
        $res->assertRedirect('/rendszerallapot')
            ->assertSessionHas('success', 'A frissítéskeresés kész.');
        $this->assertContains('refreshPanelInfo', array_column($this->agent->calls, 0));
        $this->assertDatabaseHas('audit_logs', ['action' => 'system.update_check', 'subject' => 'Új verzió']);

        $this->agent->failPanelInfo = true;
        $this->actingAs($this->user)->post('/rendszerallapot/frissites-kereses')
            ->assertRedirect('/rendszerallapot')
            ->assertSessionHas('error');
        $this->assertDatabaseHas('audit_logs', ['action' => 'system.update_check', 'subject' => 'Hiba']);
    }

    public function test_panel_update_check_returns_json_with_updated_card_without_redirect(): void
    {
        $this->agent->panelInfo = array_merge($this->agent->panelInfo, [
            'latest' => '0.16.0', 'update_available' => true, 'reachable' => true,
        ]);

        $res = $this->actingAs($this->user)->postJson('/rendszerallapot/frissites-kereses');

        $res->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('level', 'success')
            ->assertJsonPath('update_available', true)
            ->assertJsonPath('latest', '0.16.0')
            ->assertJsonPath('message', '');
        $card = (string) $res->json('card_html');
        $this->assertStringContainsString('data-panel-update-card', $card);
        $this->assertStringContainsString('data-async-panel-check', $card);
        $this->assertStringContainsString('Új verzió érhető el: v0.16.0', $card);
        $this->assertStringContainsString('Panel frissítése (v0.16.0)', $card);
        $this->assertStringNotContainsString('Új DokyPanel kiadás érhető el', $card);
        $this->assertStringNotContainsString('DokyPanel panel', $card);
        $this->assertDatabaseHas('audit_logs', ['action' => 'system.update_check', 'subject' => 'Új verzió']);
    }

    public function test_panel_update_check_json_reports_up_to_date_and_unreachable_states(): void
    {
        $res = $this->actingAs($this->user)->postJson('/rendszerallapot/frissites-kereses');
        $res->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('update_available', false)
            ->assertJsonPath('message', 'A keresés kész – nincs új kiadás.');
        $card = (string) $res->json('card_html');
        $this->assertStringContainsString('Naprakész', $card);
        $this->assertStringNotContainsString('Panel frissítése (', $card);

        $this->agent->panelInfo = array_merge($this->agent->panelInfo, [
            'reachable' => false, 'latest' => '', 'update_available' => false,
        ]);
        $res = $this->actingAs($this->user)->postJson('/rendszerallapot/frissites-kereses');
        $res->assertOk()
            ->assertJsonPath('ok', false)
            ->assertJsonPath('level', 'warning')
            ->assertJsonPath('update_available', false);
        $this->assertStringContainsString('Nem ellenőrizhető', (string) $res->json('card_html'));
        $this->assertStringContainsString('A frissítések keresése nem sikerült:', (string) $res->json('message'));

        $this->agent->failPanelInfo = true;
        $res = $this->actingAs($this->user)->postJson('/rendszerallapot/frissites-kereses');
        $res->assertOk()
            ->assertJsonPath('ok', false)
            ->assertJsonPath('level', 'error');
        $this->assertStringContainsString('A frissítések keresése sikertelen:', (string) $res->json('message'));
        $this->assertNull($res->json('card_html'));
    }

    public function test_panel_check_and_alert_dismiss_frontend_is_wired(): void
    {
        $js = file_get_contents(public_path('js/dokypanel.js'));
        $this->assertStringContainsString('data-async-panel-check', $js);
        $this->assertStringContainsString('data-panel-update-card', $js);
        $this->assertStringContainsString("'Accept': 'application/json'", $js);
        $this->assertStringContainsString('sessionStorage.setItem', $js);
        $this->assertStringContainsString('data-dismissible-alert', $js);

        $css = file_get_contents(public_path('css/dokypanel.css'));
        $this->assertStringContainsString('.alert-close{', $css);
    }

    public function test_finished_job_banner_hides_after_five_minutes_and_has_dismiss_button(): void
    {
        $this->agent->job = [
            'id' => '20261227-101500-panel', 'kind' => 'panel', 'running' => false,
            'started' => now()->subSeconds(310)->toIso8601String(),
            'finished' => now()->subSeconds(301)->toIso8601String(), 'ok' => true,
            'details' => ['previous' => '0.17.29', 'installed' => '0.17.30'],
        ];

        $this->actingAs($this->user)->get('/rendszerallapot')->assertOk()
            ->assertDontSee('A DokyPanel frissítése elkészült.');

        $this->agent->job['finished'] = now()->subSeconds(299)->toIso8601String();
        $this->actingAs($this->user)->get('/rendszerallapot')->assertOk()
            ->assertSee('A DokyPanel frissítése elkészült.')
            ->assertSee('data-dismissible-alert', false)
            ->assertSee('data-dismiss-alert', false)
            ->assertSee('aria-label="Értesítés bezárása"', false);
    }

    public function test_reboot_button_only_appears_when_a_reboot_is_required(): void
    {
        $this->actingAs($this->user)->get('/rendszerallapot')->assertOk()
            ->assertDontSee('Újraindítás most');

        $this->agent->rebootRequired = true;

        $this->actingAs($this->user)->get('/rendszerallapot')->assertOk()
            ->assertSee('Újraindítás szükséges')
            ->assertSee('Újraindítás most')
            ->assertSee(route('system.reboot'), false);
    }

    public function test_finished_and_failed_jobs_are_reported_on_the_page(): void
    {
        $ts = fn (int $secondsAgo): string => now()->subSeconds($secondsAgo)->toIso8601String();
        $this->agent->job = [
            'id' => '20261227-101500-updates', 'kind' => 'updates', 'running' => false,
            'started' => $ts(60), 'finished' => $ts(30), 'ok' => true,
            'details' => [
                'upgraded' => ['php8.4-fpm 8.4.29-1 → 8.4.30-1'], 'upgraded_count' => 1, 'added_count' => 0,
                'health' => ['ok' => true, 'services_active' => 9, 'services_total' => 9, 'problems' => []],
            ],
        ];

        $this->actingAs($this->user)->get('/rendszerallapot')->assertOk()
            ->assertSee('A frissítés elkészült.')
            ->assertSee('1 csomag frissítve')
            ->assertSee('9/9 szolgáltatás aktív')
            ->assertSee('Frissített csomagok (1)')
            ->assertDontSee('@if', false)
            ->assertDontSee('@endif', false);

        // egészségügyi ellenőrzés hibával -> figyelmeztetés, nem "elkészült"
        $this->agent->job['details']['health'] = [
            'ok' => false, 'services_active' => 8, 'services_total' => 9,
            'problems' => ['nem aktív szolgáltatás: Apache (apache2)'],
        ];

        $this->actingAs($this->user)->get('/rendszerallapot')->assertOk()
            ->assertSee('A frissítés lefutott, de az ellenőrzés problémát talált:')
            ->assertSee('nem aktív szolgáltatás: Apache (apache2)')
            ->assertSee('Biztonsági mentés oldalon');

        // sikertelen frissítés
        $this->agent->job = [
            'id' => '20261227-102000-updates', 'kind' => 'updates', 'running' => false,
            'started' => $ts(20), 'finished' => $ts(15), 'ok' => false,
            'error' => 'az apt-get upgrade sikertelen: E: Unable to fetch', 'details' => ['output_tail' => 'E: Unable to fetch'],
        ];

        $this->actingAs($this->user)->get('/rendszerallapot')->assertOk()
            ->assertSee('Csomagfrissítés – hiba:')
            ->assertSee('az apt-get upgrade sikertelen: E: Unable to fetch');

        // phpMyAdmin eredmény
        $this->agent->job = [
            'id' => '20261227-102500-phpmyadmin', 'kind' => 'phpmyadmin', 'running' => false,
            'started' => $ts(10), 'finished' => $ts(5), 'ok' => true,
            'details' => ['previous' => '5.2.3', 'installed' => '5.2.4', 'backup' => '/var/backups/dokypanel/phpmyadmin-5.2.3-20261227-102500.tar.gz'],
        ];

        $this->actingAs($this->user)->get('/rendszerallapot')->assertOk()
            ->assertSee('A phpMyAdmin frissítése elkészült.')
            ->assertSee('5.2.3 → 5.2.4')
            ->assertSee('phpmyadmin-5.2.3-20261227-102500.tar.gz')
            ->assertDontSee('@if', false)
            ->assertDontSee('@endif', false);
    }

    public function test_running_job_shows_polling_marker(): void
    {
        $this->agent->job = [
            'id' => '20261227-101500-updates', 'kind' => 'updates', 'running' => true,
            'started' => '2026-12-27T10:15:00+01:00', 'ok' => false,
        ];

        $this->actingAs($this->user)->get('/rendszerallapot')->assertOk()
            ->assertSee('Csomagfrissítés folyamatban…')
            ->assertSee('data-job-poll="'.route('system.updates.status').'"', false)
            ->assertSee('data-job-elapsed', false);
    }

    // ---------- csomagfrissítés indítása ----------

    public function test_applying_updates_takes_a_backup_first_and_starts_the_agent_job(): void
    {
        $res = $this->actingAs($this->user)->post('/rendszerallapot/frissites');

        $res->assertRedirect('/rendszerallapot')->assertSessionHas('success');
        $calls = array_column($this->agent->calls, 0);
        $this->assertContains('backupRun', $calls);
        $this->assertContains('systemUpdatesStart', $calls);
        $this->assertLessThan(array_search('systemUpdatesStart', $calls, true), array_search('backupRun', $calls, true), 'a biztonsági mentésnek a frissítés előtt kell futnia');
        $this->assertSame('20261227-020000', Cache::get('update_job_backup_20261227-101500-updates'));
        $this->assertSame('updates', $this->agent->job['kind']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'system.updates.apply', 'subject' => 'Elindítva']);
    }

    public function test_updates_are_not_started_when_the_safety_backup_fails(): void
    {
        $this->agent->failBackupRun = true;

        $res = $this->actingAs($this->user)->post('/rendszerallapot/frissites');

        $res->assertSessionHas('error');
        $calls = array_column($this->agent->calls, 0);
        $this->assertContains('backupRun', $calls);
        $this->assertNotContains('systemUpdatesStart', $calls);
        $this->assertDatabaseHas('audit_logs', ['action' => 'system.updates.apply', 'subject' => 'Megszakítva']);
    }

    public function test_updates_start_failure_is_reported(): void
    {
        $this->agent->failUpdatesStart = true;

        $res = $this->actingAs($this->user)->post('/rendszerallapot/frissites');

        $res->assertSessionHas('error');
        $this->assertStringContainsString('már fut egy karbantartási feladat', (string) session('error'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'system.updates.apply', 'subject' => 'Megszakítva']);
    }

    public function test_system_page_shows_roundcube_block_and_update_button(): void
    {
        $this->actingAs($this->user)->get('/rendszerallapot')->assertOk()
            ->assertSee('Roundcube')
            ->assertSee('1.7.7')
            ->assertSee('Naprakész')
            ->assertDontSee('Roundcube frissítése (');

        $this->agent->rcInfo = $this->rcWith([
            'latest' => '1.7.8', 'update_available' => true, 'can_update' => true,
        ]);
        $this->actingAs($this->user)->get('/rendszerallapot')->assertOk()
            ->assertSee('Új verzió érhető el: 1.7.8')
            ->assertSee('Roundcube frissítése (1.7.8)')
            ->assertSee(route('system.roundcube.update'), false);

        // újabb főág (1.8) csak jelzés, nem automatikus frissítés
        $this->agent->rcInfo = $this->rcWith([
            'latest' => '1.8.0', 'update_available' => true, 'can_update' => false, 'major_update' => true,
        ]);
        $this->actingAs($this->user)->get('/rendszerallapot')->assertOk()
            ->assertSee('Újabb főverzió (1.8.0) – kézi frissítés')
            ->assertDontSee('Roundcube frissítése (1.8.0)');

        // elérhetetlen kiadáslista
        $this->agent->rcInfo = $this->rcWith(['reachable' => false, 'latest' => '', 'date' => '']);
        $this->actingAs($this->user)->get('/rendszerallapot')->assertOk()
            ->assertSee('nem ellenőrizhető');

        $this->agent->failRcInfo = true;
        $this->actingAs($this->user)->get('/rendszerallapot')->assertOk()
            ->assertSee('A Roundcube állapota nem kérdezhető le');
    }

    public function test_system_page_shows_filesystem_paths_card(): void
    {
        $this->actingAs($this->user)->get('/rendszerallapot')->assertOk()
            ->assertSee('Fájlrendszer és útvonalak')
            ->assertSee('/var/www/&lt;domain&gt;/public', false)
            ->assertSee('/var/www/&lt;domain&gt;/logs', false)
            ->assertSee('/etc/dokypanel')
            ->assertSee('/var/log/dokypanel')
            ->assertSee('/opt/roundcube')
            ->assertSee('/var/vmail/&lt;domain&gt;/&lt;postafiók&gt;', false)
            ->assertSee('/var/backups/dokypanel')
            ->assertSee('/etc/letsencrypt/live/&lt;domain&gt;', false)
            ->assertSee('/var/lib/acme')
            ->assertSee('/var/www/html');
    }

    public function test_system_page_shows_panel_update_block_and_button(): void
    {
        $this->actingAs($this->user)->get('/rendszerallapot')->assertOk()
            ->assertSee('data-panel-update-card', false)
            ->assertSee('data-async-panel-check', false)
            ->assertSee('>DokyPanel</div>', false)
            ->assertDontSee('DokyPanel panel')
            ->assertSee('Telepített verzió')
            ->assertSee('v0.15.0')
            ->assertSee('Naprakész')
            ->assertDontSee('Panel frissítése (');

        $this->agent->panelInfo = array_merge($this->agent->panelInfo, [
            'latest' => '0.15.1', 'update_available' => true,
        ]);
        $this->actingAs($this->user)->get('/rendszerallapot')->assertOk()
            ->assertSee('Új verzió érhető el: v0.15.1')
            ->assertSee('Panel frissítése (v0.15.1)')
            ->assertSee(route('system.panel.update'), false);

        $this->agent->panelInfo = array_merge($this->agent->panelInfo, [
            'running' => true, 'state' => ['error' => 'szimulált hiba', 'rolled_back' => true],
        ]);
        $this->actingAs($this->user)->get('/rendszerallapot')->assertOk()
            ->assertDontSee('Panel frissítése (v0.15.1)')
            ->assertSee('A legutóbbi panel-frissítés sikertelen:')
            ->assertSee('a korábbi verzió visszaállítva');

        $this->agent->failPanelInfo = true;
        $this->actingAs($this->user)->get('/rendszerallapot')->assertOk()
            ->assertSee('A DokyPanel frissítési állapota nem kérdezhető le');
    }

    public function test_panel_update_starts_the_job_and_is_audited(): void
    {
        $this->agent->panelInfo = array_merge($this->agent->panelInfo, [
            'latest' => '0.15.1', 'update_available' => true,
        ]);

        $res = $this->actingAs($this->user)->post('/rendszerallapot/panel/frissites');

        $res->assertRedirect('/rendszerallapot')->assertSessionHas('success');
        $this->assertContains('panelUpdateStart', array_column($this->agent->calls, 0));
        $this->assertSame('panel', $this->agent->job['kind']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'system.panel.update', 'subject' => 'Elindítva']);

        $this->agent->failPanelUpdateStart = true;
        $res = $this->actingAs($this->user)->post('/rendszerallapot/panel/frissites');
        $res->assertSessionHas('error');
        $this->assertDatabaseHas('audit_logs', ['action' => 'system.panel.update', 'subject' => 'Megszakítva']);
    }

    public function test_finished_panel_job_is_displayed_and_audited(): void
    {
        $this->agent->job = [
            'id' => '20261227-103000-panel', 'kind' => 'panel', 'running' => false,
            'started' => now()->subSeconds(20)->toIso8601String(), 'finished' => now()->subSeconds(5)->toIso8601String(), 'ok' => true,
            'details' => [
                'previous' => '0.15.0', 'installed' => '0.15.1',
                'backup' => '/var/backups/dokypanel/panel-old-0.15.0-20261227-103000.tar.gz',
            ],
        ];

        $this->actingAs($this->user)->get('/rendszerallapot')->assertOk()
            ->assertSee('A DokyPanel frissítése elkészült.')
            ->assertSee('v0.15.0 → v0.15.1')
            ->assertSee('panel-old-0.15.0-20261227-103000.tar.gz');

        $log = \App\Models\AuditLog::where('action', 'system.panel.update')->where('subject', 'Kész')->firstOrFail();
        $this->assertStringContainsString('0.15.0 → v0.15.1', (string) $log->details);
    }

    // ---------- phpMyAdmin frissítés ----------

    public function test_phpmyadmin_update_starts_the_job_and_is_audited(): void
    {
        $this->agent->pmaInfo = $this->pmaWith(['latest' => '5.2.4', 'update_available' => true, 'can_update' => true]);

        $res = $this->actingAs($this->user)->post('/rendszerallapot/phpmyadmin/frissites');

        $res->assertRedirect('/rendszerallapot')->assertSessionHas('success');
        $this->assertContains('phpMyAdminUpdateStart', array_column($this->agent->calls, 0));
        $this->assertSame('phpmyadmin', $this->agent->job['kind']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'system.phpmyadmin.update', 'subject' => 'Elindítva']);
    }

    public function test_phpmyadmin_update_start_failure_is_reported(): void
    {
        $this->agent->failPmaUpdateStart = true;

        $res = $this->actingAs($this->user)->post('/rendszerallapot/phpmyadmin/frissites');

        $res->assertSessionHas('error');
        $this->assertStringContainsString('naprakész', (string) session('error'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'system.phpmyadmin.update', 'subject' => 'Megszakítva']);
    }

    // ---------- Roundcube frissítés ----------

    public function test_roundcube_update_starts_the_job_and_is_audited(): void
    {
        $this->agent->rcInfo = $this->rcWith(['latest' => '1.7.8', 'update_available' => true, 'can_update' => true]);

        $res = $this->actingAs($this->user)->post('/rendszerallapot/roundcube/frissites');

        $res->assertRedirect('/rendszerallapot')->assertSessionHas('success');
        $this->assertContains('roundcubeUpdateStart', array_column($this->agent->calls, 0));
        $this->assertSame('roundcube', $this->agent->job['kind']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'system.roundcube.update', 'subject' => 'Elindítva']);
    }

    public function test_roundcube_update_start_failure_is_reported(): void
    {
        $this->agent->failRcUpdateStart = true;

        $res = $this->actingAs($this->user)->post('/rendszerallapot/roundcube/frissites');

        $res->assertSessionHas('error');
        $this->assertStringContainsString('naprakész', (string) session('error'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'system.roundcube.update', 'subject' => 'Megszakítva']);
    }

    public function test_finished_roundcube_job_is_displayed_and_audited(): void
    {
        $this->agent->job = [
            'id' => '20261227-102000-roundcube', 'kind' => 'roundcube', 'running' => false,
            'started' => now()->subSeconds(10)->toIso8601String(), 'finished' => now()->subSeconds(5)->toIso8601String(), 'ok' => true,
            'details' => [
                'previous' => '1.7.7', 'installed' => '1.7.8',
                'backup' => '/var/backups/dokypanel/roundcube-1.7.7-20261227-102000.tar.gz',
                'db_backup' => '/var/backups/dokypanel/roundcube-db-1.7.7-20261227-102000.sql.gz',
            ],
        ];

        $this->actingAs($this->user)->get('/rendszerallapot')->assertOk()
            ->assertSee('A Roundcube frissítése elkészült.')
            ->assertSee('1.7.7 → 1.7.8')
            ->assertSee('roundcube-1.7.7-20261227-102000.tar.gz')
            ->assertSee('roundcube-db-1.7.7-20261227-102000.sql.gz');

        $log = \App\Models\AuditLog::where('action', 'system.roundcube.update')->where('subject', 'Kész')->firstOrFail();
        $this->assertStringContainsString('1.7.7 → 1.7.8', (string) $log->details);

        $this->agent->job = [
            'id' => '20261227-102100-roundcube', 'kind' => 'roundcube', 'running' => false,
            'started' => now()->subSeconds(5)->toIso8601String(), 'finished' => now()->toIso8601String(), 'ok' => false,
            'error' => 'SHA256 ellenőrzés sikertelen',
        ];
        $this->actingAs($this->user)->get('/rendszerallapot')->assertOk()
            ->assertSee('Roundcube frissítés – hiba:')
            ->assertDontSee('A Roundcube frissítése elkészült.');
        $this->assertDatabaseHas('audit_logs', ['action' => 'system.roundcube.update', 'subject' => 'Hiba']);
    }

    // ---------- állapotlekérdezés és audit ----------

    public function test_status_endpoint_returns_the_running_job(): void
    {
        $this->agent->job = [
            'id' => '20261227-101500-updates', 'kind' => 'updates', 'running' => true,
            'started' => now()->subSeconds(5)->toIso8601String(), 'ok' => false,
        ];

        $this->actingAs($this->user)->getJson('/rendszerallapot/frissites/allapot')->assertOk()
            ->assertJsonPath('job.running', true)
            ->assertJsonPath('job.kind', 'updates');
        $this->assertGreaterThanOrEqual(4, (int) $this->actingAs($this->user)->getJson('/rendszerallapot/frissites/allapot')->json('elapsed'));
    }

    public function test_finished_job_is_audited_exactly_once(): void
    {
        $this->agent->job = [
            'id' => '20261227-101500-updates', 'kind' => 'updates', 'running' => false,
            'started' => '2026-12-27T10:15:00+01:00', 'finished' => '2026-12-27T10:15:30+01:00', 'ok' => true,
            'details' => [
                'upgraded' => ['php8.4-fpm 8.4.29-1 → 8.4.30-1', 'php8.5-fpm 8.5.14-1 → 8.5.15-1'],
                'upgraded_count' => 2, 'added_count' => 1,
                'health' => ['ok' => true, 'problems' => []],
            ],
        ];
        Cache::put('update_job_backup_20261227-101500-updates', '20261227-020000', 3600);

        $this->actingAs($this->user)->getJson('/rendszerallapot/frissites/allapot')->assertOk()
            ->assertJsonPath('job.ok', true);
        $this->actingAs($this->user)->getJson('/rendszerallapot/frissites/allapot')->assertOk();

        $logs = \App\Models\AuditLog::where('action', 'system.updates.apply')->where('subject', 'Kész')->get();
        $this->assertCount(1, $logs);
        $this->assertStringContainsString('2 csomag frissítve', (string) $logs[0]->details);
        $this->assertStringContainsString('Biztonsági mentés: 20261227-020000', (string) $logs[0]->details);
        $this->assertStringContainsString('ellenőrzés: rendben', (string) $logs[0]->details);
    }

    public function test_starting_update_clears_stale_agent_caches(): void
    {
        Cache::put('dokypanel.agent.status', ['stale' => true], 60);
        Cache::put('dokypanel.agent.appinfo', ['stale' => true], 300);
        Cache::put('dokypanel.topbar', ['stale' => true], 30);

        $this->actingAs($this->user)->post('/rendszerallapot/frissites')->assertRedirect('/rendszerallapot');

        $this->assertFalse(Cache::has('dokypanel.agent.status'));
        $this->assertFalse(Cache::has('dokypanel.agent.appinfo'));
        $this->assertFalse(Cache::has('dokypanel.topbar'));
    }

    public function test_finished_job_clears_stale_agent_caches(): void
    {
        $this->agent->job = [
            'id' => '20261227-101500-updates', 'kind' => 'updates', 'running' => false,
            'started' => '2026-12-27T10:15:00+01:00', 'finished' => '2026-12-27T10:15:30+01:00', 'ok' => true,
            'details' => [
                'upgraded_count' => 1, 'added_count' => 0,
                'health' => ['ok' => true, 'problems' => []],
            ],
        ];
        Cache::put('dokypanel.agent.status', ['stale' => true], 60);
        Cache::put('dokypanel.agent.appinfo', ['stale' => true], 300);
        Cache::put('dokypanel.agent.panel', ['stale' => true], 60);
        Cache::put('dokypanel.topbar', ['stale' => true], 30);

        $this->actingAs($this->user)->getJson('/rendszerallapot/frissites/allapot')->assertOk()
            ->assertJsonPath('job.ok', true);

        $this->assertFalse(Cache::has('dokypanel.agent.status'));
        $this->assertFalse(Cache::has('dokypanel.agent.appinfo'));
        $this->assertFalse(Cache::has('dokypanel.agent.panel'));
        $this->assertFalse(Cache::has('dokypanel.topbar'));
    }

    public function test_failed_and_health_flagged_jobs_are_audited_with_details(): void
    {
        $ts = fn (int $secondsAgo): string => now()->subSeconds($secondsAgo)->toIso8601String();
        $this->agent->job = [
            'id' => '20261227-102000-updates', 'kind' => 'updates', 'running' => false,
            'started' => $ts(20), 'finished' => $ts(15), 'ok' => false,
            'error' => 'az apt-get upgrade sikertelen: E: Unable to fetch',
        ];
        $this->actingAs($this->user)->getJson('/rendszerallapot/frissites/allapot')->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'system.updates.apply', 'subject' => 'Hiba']);

        $this->agent->job = [
            'id' => '20261227-102100-updates', 'kind' => 'updates', 'running' => false,
            'started' => $ts(15), 'finished' => $ts(10), 'ok' => true,
            'details' => [
                'upgraded_count' => 1, 'added_count' => 0,
                'health' => ['ok' => false, 'problems' => ['nem aktív szolgáltatás: Apache (apache2)']],
            ],
        ];
        $this->actingAs($this->user)->getJson('/rendszerallapot/frissites/allapot')->assertOk();
        $log = \App\Models\AuditLog::where('action', 'system.updates.apply')->where('subject', 'Kész')->firstOrFail();
        $this->assertStringContainsString('probléma: nem aktív szolgáltatás: Apache (apache2)', (string) $log->details);

        $this->agent->job = [
            'id' => '20261227-102500-phpmyadmin', 'kind' => 'phpmyadmin', 'running' => false,
            'started' => $ts(10), 'finished' => $ts(5), 'ok' => true,
            'details' => ['previous' => '5.2.3', 'installed' => '5.2.4', 'backup' => '/var/backups/dokypanel/phpmyadmin-5.2.3-20261227-102500.tar.gz'],
        ];
        $this->actingAs($this->user)->getJson('/rendszerallapot/frissites/allapot')->assertOk();
        $pmaLog = \App\Models\AuditLog::where('action', 'system.phpmyadmin.update')->where('subject', 'Kész')->firstOrFail();
        $this->assertStringContainsString('5.2.3 → 5.2.4', (string) $pmaLog->details);

        $this->agent->job = [
            'id' => '20261227-103000-phpmyadmin', 'kind' => 'phpmyadmin', 'running' => false,
            'started' => '2026-12-27T10:30:00+01:00', 'finished' => '2026-12-27T10:30:05+01:00', 'ok' => false,
            'error' => 'a frissítés utáni ellenőrzés sikertelen – a korábbi verzió (5.2.3) visszaállítva',
        ];
        $this->actingAs($this->user)->getJson('/rendszerallapot/frissites/allapot')->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'system.phpmyadmin.update', 'subject' => 'Hiba']);
    }

    // ---------- újraindítás ----------

    public function test_reboot_is_explicit_and_audited(): void
    {
        $res = $this->actingAs($this->user)->post('/rendszerallapot/ujrainditas');

        $res->assertRedirect('/rendszerallapot')->assertSessionHas('success');
        $this->assertContains('systemReboot', array_column($this->agent->calls, 0));
        $this->assertDatabaseHas('audit_logs', ['action' => 'system.reboot', 'subject' => 'Elindítva']);
    }

    public function test_reboot_failure_is_reported(): void
    {
        $this->agent->failReboot = true;

        $res = $this->actingAs($this->user)->post('/rendszerallapot/ujrainditas');

        $res->assertSessionHas('error');
        $this->assertDatabaseHas('audit_logs', ['action' => 'system.reboot', 'subject' => 'Hiba']);
    }

    // ---------- jogosultság és feliratok ----------

    public function test_guests_cannot_trigger_maintenance_actions(): void
    {
        $this->post('/rendszerallapot/frissites')->assertRedirect('/login');
        $this->post('/rendszerallapot/phpmyadmin/frissites')->assertRedirect('/login');
        $this->post('/rendszerallapot/roundcube/frissites')->assertRedirect('/login');
        $this->post('/rendszerallapot/panel/frissites')->assertRedirect('/login');
        $this->post('/rendszerallapot/ujrainditas')->assertRedirect('/login');
        $this->getJson('/rendszerallapot/frissites/allapot')->assertUnauthorized();
        $this->assertSame([], $this->agent->calls);
    }

    public function test_new_audit_actions_have_hungarian_labels(): void
    {
        $this->assertSame('Csomagfrissítések telepítése', Format::actionLabel('system.updates.apply'));
        $this->assertSame('phpMyAdmin frissítése', Format::actionLabel('system.phpmyadmin.update'));
        $this->assertSame('Roundcube frissítése', Format::actionLabel('system.roundcube.update'));
        $this->assertSame('DokyPanel frissítése', Format::actionLabel('system.panel.update'));
        $this->assertSame('Frissítések keresése', Format::actionLabel('system.update_check'));
        $this->assertSame('Szerver újraindítása', Format::actionLabel('system.reboot'));
        $this->assertSame('i-refresh', Format::actionIcon('system.updates.apply'));
        $this->assertSame('amber', Format::actionTone('system.reboot'));
        $this->assertSame('blue', Format::actionTone('system.updates.apply'));
    }
}
