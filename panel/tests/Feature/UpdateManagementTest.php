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
        $this->agent->job = [
            'id' => '20261227-101500-updates', 'kind' => 'updates', 'running' => false,
            'started' => '2026-12-27T10:15:00+01:00', 'finished' => '2026-12-27T10:15:30+01:00', 'ok' => true,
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
            'started' => '2026-12-27T10:20:00+01:00', 'finished' => '2026-12-27T10:20:05+01:00', 'ok' => false,
            'error' => 'az apt-get upgrade sikertelen: E: Unable to fetch', 'details' => ['output_tail' => 'E: Unable to fetch'],
        ];

        $this->actingAs($this->user)->get('/rendszerallapot')->assertOk()
            ->assertSee('Csomagfrissítés – hiba:')
            ->assertSee('az apt-get upgrade sikertelen: E: Unable to fetch');

        // phpMyAdmin eredmény
        $this->agent->job = [
            'id' => '20261227-102500-phpmyadmin', 'kind' => 'phpmyadmin', 'running' => false,
            'started' => '2026-12-27T10:25:00+01:00', 'finished' => '2026-12-27T10:25:10+01:00', 'ok' => true,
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

    public function test_failed_and_health_flagged_jobs_are_audited_with_details(): void
    {
        $this->agent->job = [
            'id' => '20261227-102000-updates', 'kind' => 'updates', 'running' => false,
            'started' => '2026-12-27T10:20:00+01:00', 'finished' => '2026-12-27T10:20:05+01:00', 'ok' => false,
            'error' => 'az apt-get upgrade sikertelen: E: Unable to fetch',
        ];
        $this->actingAs($this->user)->getJson('/rendszerallapot/frissites/allapot')->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'system.updates.apply', 'subject' => 'Hiba']);

        $this->agent->job = [
            'id' => '20261227-102100-updates', 'kind' => 'updates', 'running' => false,
            'started' => '2026-12-27T10:21:00+01:00', 'finished' => '2026-12-27T10:21:20+01:00', 'ok' => true,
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
            'started' => '2026-12-27T10:25:00+01:00', 'finished' => '2026-12-27T10:25:10+01:00', 'ok' => true,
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
        $this->post('/rendszerallapot/ujrainditas')->assertRedirect('/login');
        $this->getJson('/rendszerallapot/frissites/allapot')->assertUnauthorized();
        $this->assertSame([], $this->agent->calls);
    }

    public function test_new_audit_actions_have_hungarian_labels(): void
    {
        $this->assertSame('Csomagfrissítések telepítése', Format::actionLabel('system.updates.apply'));
        $this->assertSame('phpMyAdmin frissítése', Format::actionLabel('system.phpmyadmin.update'));
        $this->assertSame('Szerver újraindítása', Format::actionLabel('system.reboot'));
        $this->assertSame('i-refresh', Format::actionIcon('system.updates.apply'));
        $this->assertSame('amber', Format::actionTone('system.reboot'));
        $this->assertSame('blue', Format::actionTone('system.updates.apply'));
    }
}
