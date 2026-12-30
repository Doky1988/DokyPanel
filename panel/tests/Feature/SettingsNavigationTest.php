<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Totp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SettingsNavigationTest extends TestCase
{
    use RefreshDatabase;

    public function test_settings_tabs_render_with_the_requested_section_visible(): void
    {
        $user = User::factory()->create();

        $html = $this->actingAs($user)->get('/beallitasok')->assertOk()->getContent();
        foreach (['fiok', 'biztonsag', 'alkalmazas', 'rendszer', 'tamogatas'] as $tab) {
            $this->assertStringContainsString('data-settings-tab="'.$tab.'"', $html);
        }
        $this->assertMatchesRegularExpression('/data-settings-tab="fiok"[^>]*aria-current="page"/s', $html);
        $this->assertDoesNotMatchRegularExpression('/id="settings-fiok"[^>]*\bhidden\b/s', $html);
        $this->assertMatchesRegularExpression('/id="settings-biztonsag"[^>]*\bhidden\b/s', $html);

        $html = $this->actingAs($user)->get('/beallitasok?tab=biztonsag')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/data-settings-tab="biztonsag"[^>]*aria-current="page"/s', $html);
        $this->assertMatchesRegularExpression('/data-settings-tab="fiok"[^>]*href=/s', $html);
        $this->assertMatchesRegularExpression('/id="settings-fiok"[^>]*\bhidden\b/s', $html);
        $this->assertDoesNotMatchRegularExpression('/id="settings-biztonsag"[^>]*\bhidden\b/s', $html);

        $this->actingAs($user)->get('/beallitasok?tab=ismetlen')->assertOk()
            ->assertSee('data-settings-tab="fiok"', false);
    }

    public function test_validation_errors_select_the_relevant_settings_tab(): void
    {
        $user = User::factory()->create([
            'password' => 'correct-horse-battery',
            'totp_secret' => Totp::generateSecret(),
            'totp_enabled_at' => now(),
        ]);
        $session = ['2fa_passed' => true, '2fa_state' => $user->twoFactorSessionState()];

        $this->actingAs($user)->withSession($session)->from('/beallitasok')
            ->post('/beallitasok/2fa/recovery', ['current_password' => 'wrong-password'])
            ->assertSessionHasErrors('current_password', null, 'totp_recovery');

        $html = $this->actingAs($user)->withSession($session)->get('/beallitasok')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/data-settings-tab="biztonsag"[^>]*aria-current="page"/s', $html);
        $this->assertDoesNotMatchRegularExpression('/id="settings-biztonsag"[^>]*\bhidden\b/s', $html);
    }

    public function test_settings_actions_preserve_the_submitted_tab(): void
    {
        $user = User::factory()->create([
            'password' => 'correct-horse-battery',
            'totp_secret' => Totp::generateSecret(),
            'totp_enabled_at' => now(),
        ]);

        $this->actingAs($user)->withSession([
            '2fa_passed' => true,
            '2fa_state' => $user->twoFactorSessionState(),
        ])->post('/beallitasok/2fa/recovery', [
            'current_password' => 'correct-horse-battery',
            'tab' => 'biztonsag',
        ])->assertRedirect('/beallitasok?tab=biztonsag');

        $this->actingAs($user)->post('/beallitasok/email', [
            'email' => 'uj@example.com',
            'current_password' => 'correct-horse-battery',
            'tab' => 'fiok',
        ])->assertRedirect('/beallitasok?tab=fiok');
    }

    public function test_global_search_is_available_in_the_layout(): void
    {
        $user = User::factory()->create();

        $html = $this->actingAs($user)->get('/')->assertOk()->getContent();
        foreach ([
            'data-search-open', 'data-search-dialog', 'data-search-input', 'data-search-results',
            'id="dp-search-index"', 'topbar-search', 'Ctrl K',
        ] as $needle) {
            $this->assertStringContainsString($needle, $html);
        }
        $this->assertStringContainsString('Beállítások – Biztonság', $html);
        $this->assertStringContainsString('?tab=biztonsag', $html);
        $this->assertStringContainsString('Biztonsági mentés', $html);

        $js = file_get_contents(public_path('js/dokypanel.js'));
        $this->assertStringContainsString('function openSearch(', $js);
        $this->assertStringContainsString('function renderSearch(', $js);
        $this->assertStringContainsString("event.key.toLowerCase() === 'k'", $js);
    }
}
