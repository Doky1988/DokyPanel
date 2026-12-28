<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AgentClient;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeAgent;
use Tests\TestCase;

class ResponsiveUiTest extends TestCase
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

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_layout_exposes_the_mobile_navigation_hooks(): void
    {
        $this->actingAs($this->user)->get('/beallitasok')->assertOk()
            ->assertSee('viewport-fit=cover', false)
            ->assertSee('id="nav-toggle"', false)
            ->assertSee('aria-controls="sidebar"', false)
            ->assertSee('id="sidebar"', false)
            ->assertSee('id="nav-close"', false)
            ->assertSee('id="nav-backdrop"', false)
            ->assertSee('class="topbar-title"', false);
    }

    public function test_sidebar_is_grouped_into_clear_menu_sections(): void
    {
        $html = $this->actingAs($this->user)->get('/beallitasok')->assertOk()->getContent();
        $start = strpos($html, '<nav aria-label="Fő navigáció">');
        $end = strpos($html, '</nav>', $start);
        $this->assertNotFalse($start);
        $this->assertNotFalse($end);
        $nav = substr($html, $start, $end - $start);

        preg_match_all('/<(?:div|span) class="(?:nav-label|nav-text)">([^<]+)<\/(?:div|span)>/', $nav, $matches);

        $this->assertSame([
            'Áttekintés',
            'Tárhely', 'Weboldalak', 'Adatbázisok', 'DNS zónák', 'Levelezés', 'FTP fiókok',
            'Biztonság', 'Tűzfal', 'Tanúsítványok',
            'Üzemeltetés', 'Rendszerállapot', 'Szolgáltatások', 'Biztonsági mentés', 'Karbantartás', 'Naplók',
            'Fiók', 'Beállítások',
        ], $matches[1]);
    }

    public function test_certificates_page_renders_a_real_apostrophe_and_mobile_labels(): void
    {
        $this->agent->certList = [[
            'name' => 'panel.example.com',
            'valid' => true,
            'domains' => ['panel.example.com'],
            'issuer' => "Let's Encrypt",
            'not_after' => '2027-03-01T00:00:00+00:00',
            'days_left' => 40,
        ]];

        $html = $this->actingAs($this->user)->get('/tanusitvanyok')->assertOk()->getContent();

        $this->assertStringContainsString('1 Let’s Encrypt tanúsítvány · automatikus megújítás', $html);
        $this->assertStringNotContainsString('&rsquo;', $html);
        $this->assertStringNotContainsString('&amp;rsquo;', $html);
        foreach (['class="cell-main"', 'data-label="Domainek"', 'data-label="Kibocsátó"', 'data-label="Lejárat"', 'data-label="Hátralévő"'] as $needle) {
            $this->assertStringContainsString($needle, $html);
        }
    }

    public function test_system_page_shows_a_rounded_relative_backup_age(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-27T10:00:00+01:00'));
        $this->agent->backups = [[
            'id' => '20261227-020000', 'created_at' => '2026-12-27T02:00:00+01:00',
            'size_bytes' => 123456, 'parts' => ['databases', 'www', 'mail', 'etc'],
        ]];

        $html = $this->actingAs($this->user)->get('/rendszerallapot')->assertOk()->getContent();

        $this->assertStringContainsString('8 órával ezelőtt', $html);
        $this->assertStringNotContainsString('órával ezelőtt', str_replace('8 órával ezelőtt', '', $html));
        $this->assertStringContainsString('unattended-upgrades naponta automatikusan telepíti', $html);
        $this->assertStringNotContainsString('rootkánt', $html);
    }

    public function test_tables_carry_mobile_card_labels(): void
    {
        $this->actingAs($this->user)->get('/szolgaltatasok')->assertOk()
            ->assertSee('class="cell-main"', false)
            ->assertSee('data-label="Verzió"', false)
            ->assertSee('data-label="Állapot"', false)
            ->assertSee('data-label="Induláskor"', false);

        $this->actingAs($this->user)->get('/tuzfal')->assertOk()
            ->assertSee('data-label="Port / cél"', false)
            ->assertSee('data-label="Művelet"', false)
            ->assertSee('data-label="Forrás"', false);
    }

    public function test_mobile_table_cells_wrap_long_values_and_audit_details_use_wrapper(): void
    {
        $css = file_get_contents(public_path('css/dokypanel.css'));
        $start = strpos($css, '@media (max-width:48em)');
        $end = strpos($css, '@media (max-width:20em)', $start);
        $mobile = substr($css, $start, $end - $start);

        $this->assertStringContainsString('overflow-wrap:anywhere', $mobile);
        $this->assertStringContainsString('td > *{min-width:0;max-width:100%}', $mobile);
        $this->assertStringContainsString('.audit-details{min-width:0;overflow-wrap:anywhere;word-break:break-word}', $css);
        $this->assertStringContainsString('white-space:pre-wrap;overflow-wrap:anywhere;word-break:break-word', $css);
        $this->assertStringContainsString('.support-key-card{border-color:#fde68a;background:linear-gradient(180deg,#fffdf5,#fff);min-width:0;max-width:100%}', $css);

        $long = 'Mód: Javítás + sudo · Azonosító: 16f8017d0830ed6580b47e4a96a90d7';
        \App\Models\AuditLog::create([
            'user_id' => $this->user->id,
            'action' => 'settings.support.stop',
            'subject' => 'Javítás + sudo',
            'details' => $long,
            'ip' => '203.0.113.7',
            'created_at' => now(),
        ]);

        $this->actingAs($this->user)->get('/naplo')->assertOk()
            ->assertSee('class="audit-details break-any"', false)
            ->assertSee($long);
    }

    public function test_views_do_not_contain_raw_html_entities_or_pixel_layout_styles(): void
    {
        $views = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views')));

        foreach ($views as $file) {
            if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.blade.php') || str_starts_with($file->getFilename(), 'icons')) {
                continue;
            }
            $content = file_get_contents($file->getPathname());
            $this->assertStringNotContainsString('&rsquo;', $content, $file->getFilename().' still contains &rsquo;');
            $this->assertDoesNotMatchRegularExpression('/style="[^"]*\b\d+px\b/', $content, $file->getFilename().' still contains px-based inline styles');
        }

        $css = file_get_contents(public_path('css/dokypanel.css'));
        preg_match_all('/(?<![\d.])[\d.]+px\b/', $css, $matches);
        // Only the 1px hairline borders are allowed in the stylesheet.
        $this->assertSame([], array_values(array_filter(array_unique($matches[0]), fn ($v) => $v !== '1px')));
    }
}
