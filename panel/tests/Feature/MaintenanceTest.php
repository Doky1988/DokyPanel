<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use App\Services\AgentClient;
use App\Support\Format;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeAgent;
use Tests\TestCase;

class MaintenanceTest extends TestCase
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

    private function runResult(array $overrides = []): array
    {
        return array_merge([
            'id' => '20261227-033000', 'started' => now()->subMinutes(2)->toIso8601String(),
            'finished' => now()->subMinute()->toIso8601String(), 'duration_sec' => 42, 'trigger' => 'automatic',
            'ok' => true, 'error' => '', 'backup' => '20261227-033000',
            'pending_before' => 0, 'pending_after' => 0, 'upgraded' => [], 'upgraded_count' => 0, 'added_count' => 0,
            'phpmyadmin' => ['previous' => '5.2.3', 'installed' => '5.2.3', 'changed' => false],
            'held_back' => [], 'reboot_required' => false,
            'health' => ['ok' => true, 'services_active' => 9, 'services_total' => 9, 'problems' => []],
            'problems' => [], 'notices' => [], 'log_path' => '/var/log/dokypanel/updates/x.log',
            'email_sent' => false, 'email_error' => '',
        ], $overrides);
    }

    // ---------- Karbantartás oldal ----------

    public function test_maintenance_page_renders_settings_status_history_and_held_back_packages(): void
    {
        $this->agent->maintenance['config'] = [
            'enabled' => true, 'time' => '03:30', 'phpmyadmin_auto' => true,
            'notify_email' => 'admin@example.com', 'notify_mode' => 'always',
        ];
        $this->agent->maintenance['last'] = $this->runResult([
            'upgraded' => ['php8.4-fpm 8.4.29-1 → 8.4.30-1'], 'upgraded_count' => 1,
            'phpmyadmin' => ['previous' => '5.2.3', 'installed' => '5.2.4', 'changed' => true],
            'email_sent' => true,
        ]);
        $this->agent->maintenance['history'] = [
            $this->agent->maintenance['last'],
            $this->runResult([
                'id' => '20261226-112000', 'trigger' => 'manual', 'ok' => false,
                'error' => 'az apt-get upgrade sikertelen: E: Unable to fetch',
                'phpmyadmin' => null, 'finished' => now()->subDay()->toIso8601String(),
            ]),
        ];
        $this->agent->heldBack = ['mariadb-server', 'linux-image-amd64'];

        $next = Format::nextDaily('03:30');

        $this->actingAs($this->user)->get('/karbantartas')->assertOk()
            ->assertSee('Automatikus karbantartás')
            ->assertSee('Automatikus karbantartás bekapcsolva')
            ->assertSee('value="03:30"', false)
            ->assertSee('admin@example.com')
            ->assertSee('Minden futásról')
            ->assertSee('phpMyAdmin automatikus frissítése (csak 5.x-en belül)')
            ->assertSee('Karbantartás futtatása most')
            ->assertSee('Teszt e-mail küldése')
            ->assertSee('Előzmények')
            ->assertSee('1 csomag frissítve')
            ->assertSee('phpMyAdmin: 5.2.3 → 5.2.4')
            ->assertSee('E-mail értesítés elküldve')
            ->assertSee('Kézi')
            ->assertSee('Hiba')
            ->assertSee('az apt-get upgrade sikertelen: E: Unable to fetch')
            ->assertSee('Rendben')
            ->assertSee('Visszatartott csomagok')
            ->assertSee('mariadb-server')
            ->assertSee('linux-image-amd64')
            ->assertSee('Következő futás')
            ->assertSee($next->format('Y. m. d. H:i'))
            ->assertSee('Ütemező (timer)')
            ->assertSee('Aktív')
            ->assertDontSee('@if', false)
            ->assertDontSee('@endif', false);
    }

    public function test_maintenance_page_shows_empty_states_and_agent_error(): void
    {
        $this->actingAs($this->user)->get('/karbantartas')->assertOk()
            ->assertSee('Még nem futott karbantartás')
            ->assertSee('Még nem futott')
            ->assertSee('Nincs visszatartott csomag');

        $this->agent->failMaintenanceInfo = true;

        $this->actingAs($this->user)->get('/karbantartas')->assertOk()
            ->assertSee('A DokyPanel agent nem érhető el.');
    }

    public function test_running_maintenance_job_shows_polling_marker(): void
    {
        $this->agent->job = [
            'id' => '20261227-103000-maintenance', 'kind' => 'maintenance', 'running' => true,
            'started' => '2026-12-27T10:30:00+01:00', 'ok' => false,
        ];

        $this->actingAs($this->user)->get('/karbantartas')->assertOk()
            ->assertSee('Karbantartás folyamatban…')
            ->assertSee('data-job-poll="'.route('system.updates.status').'"', false);
    }

    public function test_disabled_maintenance_shows_status_and_no_next_run(): void
    {
        $this->agent->maintenance['config'] = [
            'enabled' => false, 'time' => '03:30', 'phpmyadmin_auto' => false,
            'notify_email' => '', 'notify_mode' => 'changes',
        ];

        $this->actingAs($this->user)->get('/karbantartas')->assertOk()
            ->assertSee('Kikapcsolva')
            ->assertSee('Csak változás vagy hiba esetén');
    }

    // ---------- beállítások mentése ----------

    public function test_saving_settings_sends_normalized_config_and_is_audited(): void
    {
        $res = $this->actingAs($this->user)->post('/karbantartas/beallitasok', [
            'enabled' => '1',
            'time' => '04:15',
            'phpmyadmin_auto' => '1',
            'roundcube_auto' => '1',
            'notify_email' => 'admin@example.com',
            'notify_mode' => 'always',
        ]);

        $res->assertRedirect('/karbantartas')->assertSessionHas('success');
        $this->assertSame([
            'enabled' => true, 'time' => '04:15', 'phpmyadmin_auto' => true, 'roundcube_auto' => true,
            'notify_email' => 'admin@example.com', 'notify_mode' => 'always',
        ], $this->agent->savedMaintenanceConfig);
        $this->assertDatabaseHas('audit_logs', ['action' => 'system.maintenance.config', 'subject' => 'Mentve']);

        // kipipálatlan mezők -> false, üres cím
        $this->actingAs($this->user)->post('/karbantartas/beallitasok', [
            'time' => '02:45', 'notify_mode' => 'changes',
        ])->assertRedirect('/karbantartas')->assertSessionHas('success');
        $this->assertSame([
            'enabled' => false, 'time' => '02:45', 'phpmyadmin_auto' => false, 'roundcube_auto' => false,
            'notify_email' => '', 'notify_mode' => 'changes',
        ], $this->agent->savedMaintenanceConfig);
    }

    public function test_invalid_settings_are_rejected_before_calling_the_agent(): void
    {
        $this->actingAs($this->user)->from('/karbantartas')->post('/karbantartas/beallitasok', [
            'time' => '25:00', 'notify_mode' => 'changes', 'notify_email' => '',
        ])->assertSessionHasErrors('time');

        $this->actingAs($this->user)->from('/karbantartas')->post('/karbantartas/beallitasok', [
            'time' => '03:30', 'notify_mode' => 'sometimes',
        ])->assertSessionHasErrors('notify_mode');

        $this->actingAs($this->user)->from('/karbantartas')->post('/karbantartas/beallitasok', [
            'time' => '03:30', 'notify_mode' => 'changes', 'notify_email' => 'nem-email',
        ])->assertSessionHasErrors('notify_email');

        $this->assertNull($this->agent->savedMaintenanceConfig);
        $this->assertSame([], array_column($this->agent->calls, 0));
    }

    public function test_saving_settings_reports_agent_and_timer_errors(): void
    {
        $this->actingAs($this->user)->post('/karbantartas/beallitasok', [
            'time' => '03:30', 'notify_mode' => 'changes',
        ])->assertRedirect('/karbantartas')->assertSessionHas('success');

        $this->agent->maintenanceTimerFail = true;
        $this->actingAs($this->user)->post('/karbantartas/beallitasok', [
            'time' => '03:30', 'notify_mode' => 'changes',
        ])->assertRedirect('/karbantartas')->assertSessionHas('warning');
        $this->assertStringContainsString('systemctl hiba', (string) session('warning'));

        $this->agent->failMaintenance = true;
        $res = $this->actingAs($this->user)->from('/karbantartas')->post('/karbantartas/beallitasok', [
            'time' => '03:30', 'notify_mode' => 'changes',
        ]);
        $res->assertRedirect('/karbantartas')->assertSessionHas('error');
        $this->assertDatabaseHas('audit_logs', ['action' => 'system.maintenance.config', 'subject' => 'Hiba']);
    }

    // ---------- futtatás most / teszt e-mail ----------

    public function test_run_now_starts_the_maintenance_job_and_is_audited(): void
    {
        $res = $this->actingAs($this->user)->post('/karbantartas/futtatas');

        $res->assertRedirect('/karbantartas')->assertSessionHas('success');
        $this->assertContains('systemMaintenanceStart', array_column($this->agent->calls, 0));
        $this->assertSame('maintenance', $this->agent->job['kind']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'system.maintenance.run', 'subject' => 'Elindítva']);

        $this->actingAs($this->user)->get('/karbantartas')->assertOk()
            ->assertSee('Karbantartás folyamatban…')
            ->assertSee('data-job-poll', false);
    }

    public function test_run_now_conflict_is_reported(): void
    {
        $this->agent->failMaintenanceStart = true;

        $res = $this->actingAs($this->user)->post('/karbantartas/futtatas');

        $res->assertSessionHas('error');
        $this->assertStringContainsString('már fut egy karbantartási feladat', (string) session('error'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'system.maintenance.run', 'subject' => 'Megszakítva']);
    }

    public function test_test_email_button_reports_success_and_failure(): void
    {
        $this->actingAs($this->user)->from('/karbantartas')->post('/karbantartas/teszt-email')
            ->assertRedirect('/karbantartas')->assertSessionHas('success');
        $this->assertStringContainsString('admin@example.com', (string) session('success'));

        $this->agent->testEmailResult = ['ok' => false, 'error' => 'a helyi levelező szerver nem érhető el'];
        $this->actingAs($this->user)->from('/karbantartas')->post('/karbantartas/teszt-email')
            ->assertRedirect('/karbantartas')->assertSessionHas('error');
        $this->assertStringContainsString('nem érhető el', (string) session('error'));
        $this->assertStringNotContainsString('mentsd el', (string) session('error'));

        $this->agent->testEmailResult = ['ok' => false, 'error' => 'nincs beállítva értesítési e-mail cím'];
        $this->actingAs($this->user)->from('/karbantartas')->post('/karbantartas/teszt-email')
            ->assertRedirect('/karbantartas')->assertSessionHas('error');
        $this->assertStringContainsString('nincs beállítva értesítési e-mail cím', (string) session('error'));
        $this->assertStringContainsString('Előbb mentsd el az értesítési e-mail címet', (string) session('error'));
    }

    // ---------- befejezett feladat naplózása ----------

    public function test_finished_maintenance_jobs_are_audited_once_with_the_right_level(): void
    {
        // sikeres, változásokkal
        $this->agent->job = [
            'id' => 'job-maint-ok', 'kind' => 'maintenance', 'running' => false,
            'started' => '2026-12-27T03:30:00+01:00', 'finished' => '2026-12-27T03:30:42+01:00', 'ok' => true,
            'details' => [
                'ok' => true, 'backup' => '20261227-033000', 'upgraded_count' => 2, 'problems' => [],
                'phpmyadmin' => ['previous' => '5.2.3', 'installed' => '5.2.4', 'changed' => true],
            ],
        ];
        $this->actingAs($this->user)->getJson('/rendszerallapot/frissites/allapot')->assertOk();
        $this->actingAs($this->user)->getJson('/rendszerallapot/frissites/allapot')->assertOk();
        $logs = AuditLog::where('action', 'system.maintenance.run')->where('subject', 'Kész')->get();
        $this->assertCount(1, $logs);
        $this->assertStringContainsString('2 csomag frissítve', (string) $logs[0]->details);
        $this->assertStringContainsString('phpMyAdmin 5.2.3 → 5.2.4', (string) $logs[0]->details);
        $this->assertStringContainsString('Biztonsági mentés: 20261227-033000', (string) $logs[0]->details);

        // figyelmeztetés
        $this->agent->job = [
            'id' => 'job-maint-warn', 'kind' => 'maintenance', 'running' => false,
            'started' => '2026-12-27T03:30:00+01:00', 'finished' => '2026-12-27T03:31:00+01:00', 'ok' => true,
            'details' => ['ok' => true, 'upgraded_count' => 0, 'problems' => ['phpMyAdmin: hiba – visszaállítva']],
        ];
        $this->actingAs($this->user)->getJson('/rendszerallapot/frissites/allapot')->assertOk();
        $log = AuditLog::where('action', 'system.maintenance.run')->where('subject', 'Figyelmeztetés')->firstOrFail();
        $this->assertStringContainsString('probléma: phpMyAdmin: hiba – visszaállítva', (string) $log->details);

        // hiba
        $this->agent->job = [
            'id' => 'job-maint-fail', 'kind' => 'maintenance', 'running' => false,
            'started' => '2026-12-27T03:30:00+01:00', 'finished' => '2026-12-27T03:31:00+01:00', 'ok' => true,
            'details' => ['ok' => false, 'error' => 'az apt-get upgrade sikertelen'],
        ];
        $this->actingAs($this->user)->getJson('/rendszerallapot/frissites/allapot')->assertOk();
        $log = AuditLog::where('action', 'system.maintenance.run')->where('subject', 'Hiba')->firstOrFail();
        $this->assertStringContainsString('az apt-get upgrade sikertelen', (string) $log->details);
    }

    public function test_maintenance_page_shows_roundcube_auto_option_and_history(): void
    {
        $last = $this->runResult([
            'roundcube' => ['previous' => '1.7.7', 'installed' => '1.7.8', 'changed' => true],
        ]);
        $this->agent->maintenance['last'] = $last;
        $this->agent->maintenance['history'] = [$last];

        $this->actingAs($this->user)->get('/karbantartas')->assertOk()
            ->assertSee('Roundcube automatikus frissítése (csak 1.7.x-en belül)')
            ->assertSee('name="roundcube_auto"', false)
            ->assertSee('Roundcube: 1.7.7 → 1.7.8');
    }

    public function test_maintenance_page_logs_finished_job_on_page_load(): void
    {
        $this->agent->job = [
            'id' => 'job-maint-page', 'kind' => 'maintenance', 'running' => false,
            'started' => now()->subMinutes(3)->toIso8601String(), 'finished' => now()->subMinute()->toIso8601String(), 'ok' => true,
            'details' => ['ok' => true, 'upgraded_count' => 1, 'problems' => []],
        ];

        $this->actingAs($this->user)->get('/karbantartas')->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'system.maintenance.run', 'subject' => 'Kész']);
    }

    public function test_maintenance_job_is_not_shown_as_a_package_update_alert_on_the_system_page(): void
    {
        $this->agent->job = [
            'id' => 'job-maint-sys', 'kind' => 'maintenance', 'running' => false,
            'started' => now()->subMinutes(3)->toIso8601String(), 'finished' => now()->subMinute()->toIso8601String(), 'ok' => true,
            'details' => ['ok' => true, 'upgraded_count' => 0, 'problems' => [], 'health' => ['ok' => true, 'services_active' => 9, 'services_total' => 9]],
        ];

        $this->actingAs($this->user)->get('/rendszerallapot')->assertOk()
            ->assertDontSee('A frissítés elkészült.')
            ->assertSee('Automatikus karbantartás');
        $this->assertDatabaseHas('audit_logs', ['action' => 'system.maintenance.run', 'subject' => 'Kész']);
    }

    // ---------- Rendszerállapot integráció ----------

    public function test_system_page_shows_last_automatic_maintenance_and_held_back_packages(): void
    {
        $this->agent->maintenance['config'] = [
            'enabled' => true, 'time' => '03:30', 'phpmyadmin_auto' => true, 'notify_email' => '', 'notify_mode' => 'changes',
        ];
        $this->agent->maintenance['last'] = $this->runResult();
        $this->agent->heldBack = ['mariadb-server'];

        $this->actingAs($this->user)->get('/rendszerallapot')->assertOk()
            ->assertSee('Automatikus karbantartás')
            ->assertSee('Rendben')
            ->assertSee(route('maintenance.index'), false)
            ->assertSee('Visszatartott csomagok (kézi figyelmet igényelnek):')
            ->assertSee('mariadb-server')
            ->assertDontSee('hibával futott')
            ->assertDontSee('26 órán belül nem futott le');
    }

    public function test_system_page_warns_about_failed_stale_or_warning_maintenance(): void
    {
        $this->agent->maintenance['config'] = [
            'enabled' => true, 'time' => '03:30', 'phpmyadmin_auto' => true, 'notify_email' => '', 'notify_mode' => 'changes',
        ];

        // hibás futás
        $this->agent->maintenance['last'] = $this->runResult(['ok' => false, 'error' => 'az apt-get upgrade sikertelen']);
        $this->actingAs($this->user)->get('/rendszerallapot')->assertOk()
            ->assertSee('Az utolsó automatikus karbantartás hibával futott:')
            ->assertSee('az apt-get upgrade sikertelen');

        // figyelmeztetés
        $this->agent->maintenance['last'] = $this->runResult(['problems' => ['nem aktív szolgáltatás: Apache (apache2)']]);
        $this->actingAs($this->user)->get('/rendszerallapot')->assertOk()
            ->assertSee('Az utolsó automatikus karbantartás figyelmeztetéssel zárult:')
            ->assertSee('nem aktív szolgáltatás: Apache (apache2)');

        // régen futott (26 óránál régebben)
        $this->agent->maintenance['last'] = $this->runResult([
            'finished' => now()->subHours(30)->toIso8601String(), 'started' => now()->subHours(30)->toIso8601String(),
        ]);
        $this->actingAs($this->user)->get('/rendszerallapot')->assertOk()
            ->assertSee('Az automatikus karbantartás be van kapcsolva, de 26 órán belül nem futott le.');

        // kikapcsolva -> nincs figyelmeztetés
        $this->agent->maintenance['config']['enabled'] = false;
        $this->actingAs($this->user)->get('/rendszerallapot')->assertOk()
            ->assertSee('Kikapcsolva')
            ->assertDontSee('26 órán belül nem futott le');
    }

    public function test_fresh_install_does_not_show_false_stale_maintenance_or_backup_warnings(): void
    {
        // Friss telepítés: még nincs karbantartási futás és mentés, de a grace időn belül vagyunk.
        $this->agent->installedAt = now()->subHour()->toIso8601String();

        $this->actingAs($this->user)->get('/rendszerallapot')->assertOk()
            ->assertSee('Még nem futott')
            ->assertSee('az első automatikus mentés a következő ütemezett futáskor')
            ->assertDontSee('26 órán belül nem futott le')
            ->assertDontSee('Még nem készült mentés – indíts egyet');

        // Grace idő után, ha még mindig nincs futás/mentés, már figyelmeztetni kell.
        $this->agent->installedAt = now()->subHours(40)->toIso8601String();

        $this->actingAs($this->user)->get('/rendszerallapot')->assertOk()
            ->assertSee('26 órán belül nem futott le')
            ->assertSee('Még nem készült mentés – indíts egyet');
    }

    public function test_installer_records_install_timestamp_for_fresh_install_grace(): void
    {
        $agent = file_get_contents(base_path('../installer/lib/agent.sh'));
        $system = file_get_contents(base_path('../agent/system.go'));

        $this->assertStringContainsString('installed-at', $agent);
        $this->assertStringContainsString('installed_at', $system);
        $this->assertStringContainsString('readInstalledAt', $system);
    }

    // ---------- jogosultság, navigáció, feliratok ----------

    public function test_guests_cannot_access_maintenance(): void
    {
        $this->get('/karbantartas')->assertRedirect('/login');
        $this->post('/karbantartas/beallitasok', ['time' => '03:30', 'notify_mode' => 'changes'])->assertRedirect('/login');
        $this->post('/karbantartas/futtatas')->assertRedirect('/login');
        $this->post('/karbantartas/teszt-email')->assertRedirect('/login');
        $this->assertSame([], $this->agent->calls);
    }

    public function test_navigation_contains_the_maintenance_entry_and_audit_labels_exist(): void
    {
        $this->actingAs($this->user)->get('/beallitasok')->assertOk()
            ->assertSee('Karbantartás')
            ->assertSee(route('maintenance.index'), false);

        $this->assertSame('Karbantartási beállítások mentése', Format::actionLabel('system.maintenance.config'));
        $this->assertSame('Karbantartás futtatása', Format::actionLabel('system.maintenance.run'));
        $this->assertNotNull(Format::nextDaily('03:30'));
        $this->assertNull(Format::nextDaily('99:99'));
        $later = Format::nextDaily(now('Europe/Budapest')->addMinutes(5)->format('H:i'));
        $this->assertTrue($later->greaterThan(now('Europe/Budapest')));
    }
}
