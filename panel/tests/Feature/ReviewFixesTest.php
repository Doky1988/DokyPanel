<?php

namespace Tests\Feature;

use App\Models\MailDomain;
use App\Models\Site;
use App\Models\User;
use App\Services\AgentClient;
use App\Support\Totp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Tests\Support\FakeAgent;
use Tests\TestCase;

class ReviewFixesTest extends TestCase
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

    public function test_default_validation_messages_are_hungarian(): void
    {
        $this->app->setLocale('hu');
        $user = User::factory()->create(['password' => 'correct-horse-battery']);

        $this->actingAs($user)->from('/adatbazisok')->post('/adatbazisok', [
            'name' => '', 'username' => '', 'password' => 'x',
        ])->assertSessionHasErrors(['name', 'username', 'password']);

        $errors = session('errors');
        $this->assertSame('A(z) név mező kötelező.', $errors->first('name'));
        $this->assertSame('A(z) felhasználónév mező kötelező.', $errors->first('username'));

        $this->actingAs($user)->from('/beallitasok')->post('/beallitasok/email', [
            'email' => 'nem-email', 'current_password' => 'correct-horse-battery',
        ])->assertSessionHasErrors('email', null, 'email_form');
        $this->assertStringContainsString('érvényes e-mail címnek kell lennie', session('errors')->getBag('email_form')->first('email'));
    }

    public function test_backup_restore_validation_error_is_visible_and_opens_the_matching_row(): void
    {
        $backup = [
            'id' => '20261227-020000', 'created_at' => '2026-12-27T02:00:00+01:00',
            'size_bytes' => 123456, 'parts' => ['databases', 'www', 'mail', 'etc'],
        ];
        $this->agent->backups = [$backup];

        $this->actingAs($this->user)->from('/biztonsagi-mentes')
            ->post('/biztonsagi-mentes/20261227-020000/visszaallas', [
                'backup_id' => '20261227-020000',
                'parts' => [],
            ])->assertSessionHasErrors('parts');

        $html = $this->actingAs($this->user)->get('/biztonsagi-mentes')->assertOk()->getContent();
        $this->assertStringContainsString('<details class="restore" open>', $html);
        $this->assertStringContainsString('Jelölj ki legalább egy visszaállítandó részt.', $html);
        $this->assertStringContainsString('name="backup_id" value="20261227-020000"', $html);
    }

    public function test_current_password_attempts_are_rate_limited_and_logged(): void
    {
        $user = User::factory()->create(['password' => 'correct-horse-battery']);

        for ($i = 0; $i < 5; $i++) {
            $this->actingAs($user)->from('/beallitasok')->post('/beallitasok/email', [
                'email' => 'uj@example.com',
                'current_password' => 'wrong-password',
            ])->assertSessionHasErrors('current_password', null, 'email_form');
        }

        $this->actingAs($user)->from('/beallitasok')->post('/beallitasok/email', [
            'email' => 'uj@example.com',
            'current_password' => 'correct-horse-battery',
        ])->assertSessionHasErrors('current_password', null, 'email_form');

        $errors = session('errors')->getBag('email_form')->get('current_password');
        $this->assertStringContainsString('Túl sok hibás jelszópróbálkozás', $errors[0]);
        $this->assertSame($user->email, $user->fresh()->email);
        $this->assertSame(5, \App\Models\AuditLog::where('action', 'settings.password_failed')->count());
    }

    public function test_current_password_errors_render_only_under_the_submitted_settings_form(): void
    {
        $user = User::factory()->create(['password' => 'correct-horse-battery']);

        $this->actingAs($user)->from('/beallitasok')->post('/beallitasok/email', [
            'email' => 'uj-cim@example.com', 'current_password' => 'wrong-password',
        ])->assertSessionHasErrors('current_password', null, 'email_form');

        $html = $this->actingAs($user)->get('/beallitasok')->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'A jelenlegi jelszó nem megfelelő.'));
        $this->assertMatchesRegularExpression('/id="email_current_password".*?A jelenlegi jelszó nem megfelelő\./s', $html);
        $this->assertDoesNotMatchRegularExpression('/id="current_password".*?A jelenlegi jelszó nem megfelelő\./s', $html);
    }

    public function test_two_factor_current_password_errors_render_in_their_forms(): void
    {
        $twoFa = User::factory()->create(['password' => 'correct-horse-battery']);
        $twoFa->forceFill([
            'totp_secret' => Totp::generateSecret(),
            'totp_enabled_at' => now(),
        ])->save();

        $twoFaSession = ['2fa_passed' => true, '2fa_state' => $twoFa->twoFactorSessionState()];

        $this->actingAs($twoFa)->withSession($twoFaSession)->from('/beallitasok')->post('/beallitasok/2fa/recovery', [
            'current_password' => 'wrong-password',
        ])->assertSessionHasErrors('current_password', null, 'totp_recovery');
        $html = $this->actingAs($twoFa)->withSession($twoFaSession)->get('/beallitasok')->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'A jelenlegi jelszó nem megfelelő.'));
        $this->assertMatchesRegularExpression('/id="rc_current_password".*?A jelenlegi jelszó nem megfelelő\./s', $html);

        $this->actingAs($twoFa)->withSession($twoFaSession)->from('/beallitasok')->post('/beallitasok/2fa/disable', [
            'current_password' => 'wrong-password',
        ])->assertSessionHasErrors('current_password', null, 'totp_disable');
        $html = $this->actingAs($twoFa)->withSession($twoFaSession)->get('/beallitasok')->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'A jelenlegi jelszó nem megfelelő.'));
        $this->assertMatchesRegularExpression('/id="d_current_password".*?A jelenlegi jelszó nem megfelelő\./s', $html);
    }

    public function test_two_factor_action_buttons_use_filled_primary_and_danger_styles(): void
    {
        $twoFa = User::factory()->create(['password' => 'correct-horse-battery']);
        $twoFa->forceFill([
            'totp_secret' => Totp::generateSecret(),
            'totp_enabled_at' => now(),
        ])->save();

        $html = $this->actingAs($twoFa)
            ->withSession([
                '2fa_passed' => true,
                '2fa_state' => $twoFa->twoFactorSessionState(),
            ])
            ->get('/beallitasok')
            ->assertOk()
            ->assertSee('<button type="submit" class="btn primary">Új helyreállítási kódok</button>', false)
            ->assertSee('<button type="submit" class="btn danger-solid">2FA kikapcsolása</button>', false)
            ->assertDontSee('<button type="submit" class="btn">Új helyreállítási kódok</button>', false)
            ->assertDontSee('<button type="submit" class="btn danger">2FA kikapcsolása</button>', false)
            ->getContent();

        $this->assertStringContainsString('data-confirm="Biztosan kikapcsolod a kétfaktoros hitelesítést?"', $html);
        $css = file_get_contents(public_path('css/dokypanel.css'));
        $this->assertStringContainsString(
            '.btn.danger-solid{background:linear-gradient(135deg,#dc2626,#b91c1c);color:#fff;border-color:transparent;box-shadow:0 .75rem 1.375rem -.625rem rgba(185,28,28,.55)}',
            $css
        );
    }

    public function test_two_factor_enable_button_uses_primary_style_without_grid_layout(): void
    {
        $user = User::factory()->create();

        $html = $this->actingAs($user)->get('/beallitasok')->assertOk()->getContent();
        $this->assertStringContainsString(
            '<button type="submit" class="btn primary">2FA bekapcsolása</button>',
            $html
        );
        $this->assertDoesNotMatchRegularExpression(
            '/<button type="submit" class="btn primary">2FA bekapcsolása<\/button>\s*<\/div>\s*<\/div>\s*<\/form>/s',
            $html
        );
    }

    public function test_system_health_handles_unknown_ssh_and_missing_fail2ban_jails(): void
    {
        $this->agent->systemCheckOverride = [
            'time' => '2026-12-27T10:00:00+01:00',
            'installed_at' => '2026-01-01T00:00:00+00:00',
            'reboot_required' => false,
            'ssh' => [],
            'updates' => ['total' => 0, 'security' => 0, 'list' => [], 'held_back' => []],
            'firewall' => ['enabled' => true, 'rules' => 0],
            'fail2ban' => ['jails' => [], 'banned' => 0],
            'backups' => ['count' => 0, 'last' => null],
        ];

        $html = $this->actingAs($this->user)->get('/rendszerallapot')->assertOk()->getContent();
        $this->assertStringContainsString('fail2ban · 0 jail', $html);
        $this->assertStringContainsString('A fail2ban állapota nem ellenőrizhető, vagy nincs aktív jail.', $html);
        $this->assertStringContainsString('SSH root belépés: ismeretlen', $html);
        $this->assertStringContainsString('Az SSH beállítás nem ellenőrizhető (az sshd -T nem adott értéket).', $html);
        $this->assertStringContainsString('SSH jelszavas belépés: ismeretlen', $html);
        $this->assertStringContainsString('Az SSH jelszavas belépés állapota nem ellenőrizhető.', $html);
        $this->assertStringNotContainsString('A root belépés korlátozott.', $html);
        $this->assertStringNotContainsString('Csak kulcsos belépés lehetséges.', $html);
    }

    public function test_mail_page_uses_current_table_wording_and_support_state_is_translated(): void
    {
        $domain = MailDomain::create([
            'domain' => 'pelda.hu', 'dkim_selector' => 'dkim', 'dkim_public' => 'v=DKIM1; k=rsa; p=TEST',
        ]);
        $this->actingAs($this->user)->get('/levelezes/'.$domain->id)->assertOk()
            ->assertSee('Az alábbi táblázatban látható rekordokat')
            ->assertDontSee('A jobb oldali táblázatban');

        $this->agent->support = [
            'active' => true,
            'connected' => true,
            'mode' => 'diagnostics',
            'expires_at' => now()->addHour()->toIso8601String(),
            'started_at' => now()->toIso8601String(),
            'connections' => [[
                'remote_host' => '203.0.113.7',
                'login_at' => now()->toIso8601String(),
                'state' => 'online',
                'tty' => 'pts/0',
            ]],
        ];
        $this->actingAs($this->user)->get('/beallitasok')->assertOk()
            ->assertSee('csatlakozva')
            ->assertDontSee('>online<', false);
    }

    public function test_site_edit_page_renders_without_the_removed_create_branch(): void
    {
        $site = Site::create([
            'domain' => 'pelda.hu', 'aliases' => ['www.pelda.hu'], 'php_version' => '8.4',
            'user' => 'web1', 'uid' => 1001, 'gid' => 1001, 'enabled' => true, 'ssl' => false,
        ]);

        $this->actingAs($this->user)->get('/weboldalak/'.$site->id.'/szerkesztes')->assertOk()
            ->assertSee('Alapbeállítások')
            ->assertSee('Változások mentése')
            ->assertSee('Weboldal törlése')
            ->assertSee('Rendszeradatok')
            ->assertSee('HTTPS / Let’s Encrypt')
            ->assertDontSee('Weboldal létrehozása');
    }

    public function test_site_form_php_version_error_is_visible_in_the_sheet(): void
    {
        $this->app->setLocale('hu');
        $this->actingAs($this->user)->from('/weboldalak')->post('/weboldalak', [
            'domain' => 'pelda.hu', 'php_version' => '7.4',
        ])->assertSessionHasErrors('php_version', null, 'default');

        $this->actingAs($this->user)->get('/weboldalak')->assertOk()
            ->assertSee('id="site-new" data-sheet data-auto-open', false)
            ->assertSee('A kiválasztott PHP verzió érvénytelen.');
    }
}
