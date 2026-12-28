<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use App\Services\AgentClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeAgent;
use Tests\TestCase;

class SupportAccessTest extends TestCase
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
        $this->user = User::factory()->create(['password' => 'correct-horse-battery']);
    }

    private function activeSupport(array $overrides = []): array
    {
        $started = now('Europe/Budapest')->subMinutes(5);
        $expires = now('Europe/Budapest')->addHours(2);

        return array_merge([
            'active' => true,
            'id' => 'sess-abc',
            'mode' => 'diagnostics',
            'started_at' => $started->toIso8601String(),
            'expires_at' => $expires->toIso8601String(),
            'remaining_seconds' => 7518,
            'connected' => false,
            'connections' => [],
        ], $overrides);
    }

    private function expiredSupport(string $reason = 'expired', string $id = 'expired-1'): array
    {
        return array_merge($this->agent->support, [
            'active' => false,
            'connected' => false,
            'connections' => [],
            'remaining_seconds' => 0,
            'last_ended' => [
                'id' => $id,
                'mode' => 'diagnostics',
                'started_at' => '2026-12-27T12:00:00+01:00',
                'expires_at' => '2026-12-27T14:00:00+01:00',
                'ended_at' => '2026-12-27T14:00:00+01:00',
                'reason' => $reason,
            ],
        ]);
    }

    public function test_settings_page_shows_support_access_card_off_by_default(): void
    {
        $this->actingAs($this->user)->get('/beallitasok')->assertOk()
            ->assertSee('Támogatási hozzáférés')
            ->assertSee('Kikapcsolva')
            ->assertSee('Csak diagnosztika')
            ->assertSee('Javítás + sudo')
            ->assertSee('1 óra')
            ->assertSee('2 óra')
            ->assertSee('4 óra')
            ->assertSee('8 óra')
            ->assertSee('12 óra')
            ->assertSee('Jelenlegi jelszó')
            ->assertSee(route('settings.support.start'), false)
            ->assertDontSee('-----BEGIN OPENSSH PRIVATE KEY-----')
            ->assertSee('data-support-status-url', false)
            ->assertSee('data-support-card-slot', false);
    }

    public function test_start_requires_current_password_and_does_not_call_agent_on_failure(): void
    {
        $this->actingAs($this->user)
            ->from('/beallitasok')
            ->post(route('settings.support.start'), [
                'mode' => 'diagnostics',
                'duration_hours' => 2,
                'current_password' => 'wrong-password',
            ])
            ->assertRedirect('/beallitasok')
            ->assertSessionHasErrors('current_password', null, 'support_start');

        $this->assertSame([], $this->agent->supportCalls);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'settings.password_failed',
            'subject' => $this->user->email,
        ]);
    }

    public function test_start_validates_mode_duration_and_fix_confirmation(): void
    {
        $this->actingAs($this->user)
            ->from('/beallitasok')
            ->post(route('settings.support.start'), [
                'mode' => 'diagnostics',
                'duration_hours' => 3,
                'current_password' => 'correct-horse-battery',
            ])
            ->assertSessionHasErrors('duration_hours', null, 'support_start');

        $this->actingAs($this->user)
            ->from('/beallitasok')
            ->post(route('settings.support.start'), [
                'mode' => 'fix',
                'duration_hours' => 1,
                'current_password' => 'correct-horse-battery',
            ])
            ->assertSessionHasErrors('confirm_fix', null, 'support_start');

        $this->actingAs($this->user)
            ->from('/beallitasok')
            ->post(route('settings.support.start'), [
                'mode' => 'root',
                'duration_hours' => 1,
                'current_password' => 'correct-horse-battery',
            ])
            ->assertSessionHasErrors('mode', null, 'support_start');

        $this->assertSame([], $this->agent->supportCalls);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_diagnostics_start_shows_private_key_once_and_keeps_it_out_of_storage(): void
    {
        $response = $this->actingAs($this->user)->post(route('settings.support.start'), [
            'mode' => 'diagnostics',
            'duration_hours' => 2,
            'current_password' => 'correct-horse-battery',
        ]);

        $response->assertOk()
            ->assertHeader('Pragma', 'no-cache')
            ->assertSee('-----BEGIN OPENSSH PRIVATE KEY-----')
            ->assertSee('TESTPRIVATEKEYDATA')
            ->assertSee('Egyszeri privát kulcs')
            ->assertSee('Szerver: server.example.com')
            ->assertSee('Panel: panel.example.com')
            ->assertSee('Port: 22')
            ->assertSee('Felhasználó: dokypanel-support')
            ->assertSee('Hostkulcs ujjlenyomat: SHA256:testhostkeyfingerprint')
            ->assertSee('Ismert gazda (mentsd dokypanel-support_known_hosts néven):')
            ->assertSee('server.example.com ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAITestHostKey')
            ->assertSee('StrictHostKeyChecking=yes')
            ->assertSee('UserKnownHostsFile=dokypanel-support_known_hosts')
            ->assertSee('ssh -i dokypanel-support.key -o IdentitiesOnly=yes -o StrictHostKeyChecking=yes -o UserKnownHostsFile=dokypanel-support_known_hosts -p 22 dokypanel-support@server.example.com')
            ->assertSee('data-support-key-card', false)
            ->assertSee('Csomag másolása')
            ->assertSee('Csak most látható')
            ->assertSee('data-support-banner-hidden="1"', false)
            ->assertDontSee('data-support-banner"', false)
            ->assertDontSee('Fiók adatai')
            ->assertDontSee('Kétfaktoros hitelesítés')
            ->assertDontSee('Mobilalkalmazás')
            ->assertDontSee('A támogatási hozzáférés elindult');

        $cacheControl = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringContainsString('no-cache', $cacheControl);
        $this->assertSame(1, substr_count($response->getContent(), 'TESTPRIVATEKEYDATA'));

        $this->assertSame([['supportStart', 'diagnostics', 2]], $this->agent->supportCalls);
        $log = AuditLog::where('action', 'settings.support.start')->firstOrFail();
        $this->assertSame('Csak diagnosztika', $log->subject);
        $this->assertStringContainsString('Időtartam: 2 óra', (string) $log->details);
        $this->assertStringContainsString('Azonosító: support-session-1', (string) $log->details);
        $this->assertStringNotContainsString('TESTPRIVATEKEYDATA', (string) $log->details);
        $this->assertStringNotContainsString('BEGIN OPENSSH PRIVATE KEY', (string) $log->details);

        $sessionData = json_encode(session()->all());
        $this->assertStringNotContainsString('TESTPRIVATEKEYDATA', (string) $sessionData);
        $this->assertStringNotContainsString('BEGIN OPENSSH PRIVATE KEY', (string) $sessionData);

        $this->actingAs($this->user)->get('/beallitasok')->assertOk()
            ->assertDontSee('TESTPRIVATEKEYDATA')
            ->assertDontSee('-----BEGIN OPENSSH PRIVATE KEY-----')
            ->assertDontSee('data-support-key-card', false)
            ->assertSee('Nyitva – nincs kapcsolat');
    }

    public function test_fix_start_requires_explicit_confirmation_and_warns_about_sudo(): void
    {
        $response = $this->actingAs($this->user)->post(route('settings.support.start'), [
            'mode' => 'fix',
            'duration_hours' => 8,
            'confirm_fix' => '1',
            'current_password' => 'correct-horse-battery',
        ]);

        $response->assertOk()
            ->assertSee('Javítás + sudo')
            ->assertSee('Javítási mód:')
            ->assertSee('jelszó nélküli, teljes sudo hozzáféréssel');

        $this->assertSame([['supportStart', 'fix', 8]], $this->agent->supportCalls);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'settings.support.start',
            'subject' => 'Javítás + sudo',
        ]);
    }

    public function test_active_support_shows_connections_countdown_and_banner_on_every_page(): void
    {
        $this->agent->support = $this->activeSupport([
            'mode' => 'fix',
            'connected' => true,
            'remaining_seconds' => 7518,
            'connections' => [[
                'session' => '341',
                'remote_host' => '203.0.113.24',
                'login_at' => '2026-12-27T14:32:10+01:00',
                'state' => 'active',
                'tty' => 'pts/0',
            ]],
        ]);

        $this->actingAs($this->user)->get('/beallitasok')->assertOk()
            ->assertSee('Aktív kapcsolat')
            ->assertSee('Aktív támogatási kapcsolat van bejelentkezve.')
            ->assertSee('<details class="support-details">', false)
            ->assertSee('<summary>Kapcsolat részletei</summary>', false)
            ->assertSee('203.0.113.24')
            ->assertSee('2026. 12. 27. 14:32:10')
            ->assertSee('02:05:18')
            ->assertSee('Támogatás megszakítása')
            ->assertSee(route('settings.support.stop'), false)
            ->assertSee('data-support-countdown', false)
            ->assertDontSee('Hozzáférés indítása');

        $this->actingAs($this->user)->get('/')->assertOk()
            ->assertSee('Aktív támogatási kapcsolat')
            ->assertSee('203.0.113.24')
            ->assertSee('02:05:18')
            ->assertSee('Megszakítás')
            ->assertSee(route('settings.support.stop'), false)
            ->assertSee('data-support-banner', false);

        // Nyitott, de bejelentkezés nélküli munkamenet jelzése.
        $this->agent->support = $this->activeSupport(['connected' => false, 'connections' => [], 'remaining_seconds' => 3600]);
        $this->actingAs($this->user)->get('/')->assertOk()
            ->assertSee('Támogatási hozzáférés nyitva')
            ->assertSee('nincs aktív kapcsolat')
            ->assertSee('01:00:00');

        $this->actingAs($this->user)->get('/beallitasok')->assertOk()
            ->assertSee('Nyitva – nincs kapcsolat')
            ->assertSee('Jelenleg nincs aktív SSH-kapcsolat');
    }

    public function test_failed_support_cleanup_is_shown_while_session_remains_active(): void
    {
        $this->agent->support = $this->activeSupport([
            'cleanup_error' => 'támogatási folyamat még fut',
        ]);

        $this->actingAs($this->user)->get('/beallitasok')->assertOk()
            ->assertSee('A támogatási hozzáférés lezárása nem fejeződött be.')
            ->assertSee('támogatási folyamat még fut')
            ->assertSee('A támogatási hozzáférés nyitva van');
    }

    public function test_stop_does_not_require_password_and_logs_audit_once(): void
    {
        $this->agent->support = $this->activeSupport([
            'mode' => 'fix',
            'connected' => true,
            'connections' => [[
                'session' => '341',
                'remote_host' => '203.0.113.24',
                'login_at' => '2026-12-27T14:32:10+01:00',
                'state' => 'active',
                'tty' => 'pts/0',
            ]],
        ]);

        $this->actingAs($this->user)
            ->from('/beallitasok')
            ->post(route('settings.support.stop'))
            ->assertRedirect('/beallitasok')
            ->assertSessionHas('success');

        $this->assertSame([['supportStop']], $this->agent->supportCalls);
        $this->assertFalse($this->agent->support['active']);
        $log = AuditLog::where('action', 'settings.support.stop')->firstOrFail();
        $this->assertSame('Javítás + sudo', $log->subject);
        $this->assertStringContainsString('Azonnali megszakítás a panelről.', (string) $log->details);
        $this->assertStringContainsString('Azonosító: sess-abc', (string) $log->details);

        $this->actingAs($this->user)->get('/beallitasok')->assertOk()
            ->assertSee('Kikapcsolva')
            ->assertDontSee('Aktív kapcsolat');
    }

    public function test_stop_when_inactive_warns_without_duplicate_audit(): void
    {
        $this->actingAs($this->user)
            ->from('/beallitasok')
            ->post(route('settings.support.stop'))
            ->assertRedirect('/beallitasok')
            ->assertSessionHas('warning');

        $this->assertSame([['supportStop']], $this->agent->supportCalls);
        $this->assertDatabaseCount('audit_logs', 0);

        $this->agent->support = $this->activeSupport();
        $this->actingAs($this->user)->from('/beallitasok')->post(route('settings.support.stop'))
            ->assertSessionHas('success');
        $this->actingAs($this->user)->from('/beallitasok')->post(route('settings.support.stop'))
            ->assertSessionHas('warning');
        $this->assertSame(1, AuditLog::where('action', 'settings.support.stop')->count());
    }

    public function test_stop_redirects_to_settings_even_from_the_post_start_page(): void
    {
        $this->agent->support = $this->activeSupport();

        $this->actingAs($this->user)
            ->from('/beallitasok/tamogatas/inditas')
            ->post(route('settings.support.stop'))
            ->assertRedirect(route('settings.index'))
            ->assertSessionHas('success');

        $this->assertFalse($this->agent->support['active']);
        $this->actingAs($this->user)->get(route('settings.index'))->assertOk()
            ->assertSee('Kikapcsolva');
    }

    public function test_stop_from_banner_redirects_to_settings(): void
    {
        $this->agent->support = $this->activeSupport();

        $this->actingAs($this->user)
            ->from('/weboldalak')
            ->post(route('settings.support.stop'))
            ->assertRedirect(route('settings.index'))
            ->assertSessionHas('success');
    }

    public function test_status_endpoint_returns_live_html_and_logs_expiry_once(): void
    {
        $this->agent->support = $this->activeSupport([
            'connected' => true,
            'connections' => [[
                'session' => '341',
                'remote_host' => '203.0.113.24',
                'login_at' => '2026-12-27T14:32:10+01:00',
                'state' => 'active',
                'tty' => 'pts/0',
            ]],
        ]);

        $res = $this->actingAs($this->user)->getJson(route('settings.support.status'));
        $res->assertOk()
            ->assertJsonPath('active', true)
            ->assertJsonPath('connected', true)
            ->assertJsonPath('remaining_seconds', 7518)
            ->assertJsonStructure(['active', 'connected', 'remaining_seconds', 'fingerprint', 'card_html', 'banner_html']);
        $this->assertStringContainsString('no-store', (string) $res->headers->get('Cache-Control'));
        $this->assertStringContainsString('203.0.113.24', (string) $res->json('card_html'));
        $this->assertStringContainsString('Aktív támogatási kapcsolat', (string) $res->json('banner_html'));
        $this->assertStringNotContainsString('PRIVATE KEY', (string) $res->getContent());

        $this->agent->support = $this->expiredSupport('expired', 'expired-1');
        $res = $this->actingAs($this->user)->getJson(route('settings.support.status'));
        $res->assertOk()
            ->assertJsonPath('active', false)
            ->assertJsonPath('connected', false)
            ->assertJsonPath('banner_html', '');
        $this->assertStringContainsString('Hozzáférés indítása', (string) $res->json('card_html'));
        $this->assertStringContainsString('ki van kapcsolva', (string) $res->json('card_html'));

        $this->actingAs($this->user)->getJson(route('settings.support.status'))->assertOk();
        $logs = AuditLog::where('action', 'settings.support.expire')->get();
        $this->assertCount(1, $logs);
        $this->assertStringContainsString('lejárt', (string) $logs[0]->details);
        $this->assertStringContainsString('Azonosító: expired-1', (string) $logs[0]->details);
    }

    public function test_support_sync_command_logs_panel_automatic_closure_once(): void
    {
        $this->agent->support = $this->expiredSupport('startup', 'closed-1');

        $this->artisan('dokypanel:support-sync')->assertSuccessful();
        $this->artisan('dokypanel:support-sync')->assertSuccessful();

        $logs = AuditLog::where('action', 'settings.support.closed')->get();
        $this->assertCount(1, $logs);
        $this->assertStringContainsString('Az agent újraindult', (string) $logs[0]->details);
        $this->assertStringContainsString('Azonosító: closed-1', (string) $logs[0]->details);
    }

    public function test_support_routes_require_auth_and_handle_agent_errors(): void
    {
        $this->get(route('settings.support.status'))->assertRedirect('/login');
        $this->post(route('settings.support.start'), [])->assertRedirect('/login');
        $this->post(route('settings.support.stop'))->assertRedirect('/login');
        $this->assertSame([], $this->agent->supportCalls);

        $this->agent->failSupport = true;
        $this->actingAs($this->user)->get('/beallitasok')->assertOk()
            ->assertSee('A támogatási állapot nem kérdezhető le.');
        $this->actingAs($this->user)->getJson(route('settings.support.status'))
            ->assertStatus(503)
            ->assertJsonStructure(['error']);

        $this->agent->failSupportStart = true;
        $this->actingAs($this->user)
            ->from('/beallitasok')
            ->post(route('settings.support.start'), [
                'mode' => 'diagnostics',
                'duration_hours' => 1,
                'current_password' => 'correct-horse-battery',
            ])
            ->assertRedirect('/beallitasok')
            ->assertSessionHas('error');
        $this->assertDatabaseCount('audit_logs', 0);
    }
}
