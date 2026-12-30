<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AgentClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeAgent;
use Tests\TestCase;

class PwaTest extends TestCase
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

    public function test_manifest_is_valid_and_declares_an_installable_app(): void
    {
        $file = public_path('manifest.webmanifest');
        $this->assertFileExists($file);

        $manifest = json_decode(file_get_contents($file), true);
        $this->assertIsArray($manifest, 'manifest.webmanifest is not valid JSON');
        $this->assertSame('DokyPanel', $manifest['name']);
        $this->assertSame('DokyPanel', $manifest['short_name']);
        $this->assertSame('hu', $manifest['lang']);
        $this->assertSame('/', $manifest['id']);
        $this->assertSame('/', $manifest['start_url']);
        $this->assertSame('/', $manifest['scope']);
        $this->assertSame('standalone', $manifest['display']);
        $this->assertMatchesRegularExpression('/^#[0-9a-f]{6}$/i', $manifest['theme_color']);
        $this->assertMatchesRegularExpression('/^#[0-9a-f]{6}$/i', $manifest['background_color']);

        $sizes = [];
        $purposes = [];
        foreach ($manifest['icons'] as $icon) {
            $path = public_path(ltrim($icon['src'], '/'));
            $this->assertFileExists($path, $icon['src'].' is missing');
            $info = getimagesize($path);
            $this->assertIsArray($info, $icon['src'].' is not a valid image');
            $this->assertSame('image/png', $info['mime'], $icon['src'].' must be a PNG');
            $this->assertSame($icon['sizes'], $info[0].'x'.$info[1], $icon['src'].' size does not match the manifest');
            $sizes[] = $icon['sizes'];
            $purposes[] = $icon['purpose'] ?? 'any';
        }
        $this->assertContains('192x192', $sizes);
        $this->assertContains('512x512', $sizes);
        $this->assertContains('maskable', $purposes);

        $this->assertNotEmpty($manifest['shortcuts']);
        foreach ($manifest['shortcuts'] as $shortcut) {
            $this->assertStringStartsWith('/', $shortcut['url']);
            $this->assertNotEmpty($shortcut['name']);
        }

        $this->assertFileExists(public_path('pwa/apple-touch-icon.png'));
        $this->assertGreaterThan(200, filesize(public_path('favicon.ico')), 'favicon.ico must not be empty');
    }

    public function test_layouts_use_the_dokypanel_logo_mark(): void
    {
        $this->get('/login')->assertOk()
            ->assertSee('id="dp-logo-auth"', false)
            ->assertSee('viewBox="0 0 64 64"', false)
            ->assertSee('#22d3ee', false)
            ->assertDontSee('<div class="brand-mark">D</div>', false);

        $this->actingAs($this->user)->get('/')->assertOk()
            ->assertSee('id="dp-logo-app"', false)
            ->assertDontSee('<div class="brand-mark">D</div>', false);

        $favicon = file_get_contents(public_path('favicon.svg'));
        $this->assertStringContainsString('rx="15"', $favicon);
        $this->assertStringContainsString('#0f9488', $favicon);
        $this->assertStringContainsString('#22d3ee', $favicon);
    }

    public function test_service_worker_caches_only_static_assets_and_has_an_offline_fallback(): void
    {
        $file = public_path('sw.js');
        $this->assertFileExists($file);
        $sw = file_get_contents($file);

        foreach ([
            "addEventListener('install'", "addEventListener('activate'", "addEventListener('fetch'",
            'skipWaiting', 'clients.claim', "'/offline.html'", "request.mode === 'navigate'",
            "request.method !== 'GET'", 'url.origin !== self.location.origin', "startsWith('/phpmyadmin')",
            "url.pathname === '/pma-sso'",
        ] as $needle) {
            $this->assertStringContainsString($needle, $sw);
        }

        // A HTML navigáció (handleNavigation) nem használhat cache-t; a cache.put csak a statikus ágban lehet.
        $this->assertSame(1, substr_count($sw, 'cache.put('), 'only the static asset branch may write to the cache');
        $navigation = substr($sw, strpos($sw, 'async function handleNavigation'), strpos($sw, 'async function handleStatic') - strpos($sw, 'async function handleNavigation'));
        $this->assertStringNotContainsString('cache.put', $navigation);
        $this->assertStringNotContainsString('caches.open', $navigation);
        // Átirányításnál a böngészőt a végleges URL-re kell irányítani, nem az eredeti URL alá csomagolni a HTML-t.
        $this->assertStringContainsString('response.redirected', $navigation);
        $this->assertStringContainsString('Response.redirect(response.url, 302)', $navigation);
        $this->assertStringNotContainsString('new Response(body', $navigation);
        // Önaláírt tanúsítvány / szerverhiba esetén ne az offline oldalt mutassa, hanem a böngésző hibáját.
        $this->assertStringContainsString('navigator.onLine === false', $navigation);
        $this->assertStringContainsString('throw error;', $navigation);

        $offline = public_path('offline.html');
        $this->assertFileExists($offline);
        $html = file_get_contents($offline);
        $this->assertStringContainsString('Nincs internetkapcsolat', $html);
        $this->assertStringContainsString('Újrapróbálás', $html);
        $this->assertStringNotContainsString('http://', $html, 'the offline page must be self-contained');
    }

    public function test_layouts_link_the_manifest_and_the_install_ui_is_present(): void
    {
        $this->get('/login')->assertOk()
            ->assertSee('rel="manifest"', false)
            ->assertSee('manifest.webmanifest', false)
            ->assertSee('rel="apple-touch-icon"', false)
            ->assertSee('pwa/apple-touch-icon.png', false)
            ->assertSee('name="theme-color"', false)
            ->assertSee('name="apple-mobile-web-app-capable"', false)
            ->assertSee('name="mobile-web-app-capable"', false);

        $html = $this->actingAs($this->user)->get('/beallitasok')->assertOk()
            ->assertSee('rel="manifest"', false)
            ->assertSee('Mobilalkalmazás')
            ->assertSee('Telepítés telefonra vagy asztali gépre')
            ->assertSee('data-pwa-badge', false)
            ->assertSee('data-pwa-badge-text', false)
            ->assertSee('data-pwa-status', false)
            ->assertSee('data-pwa-install', false)
            ->assertSee('data-pwa-install-button', false)
            ->assertSee('Névjegy és offline működés')
            ->assertSee('Főképernyőhöz adás')
            ->assertDontSee('data-pwa-done', false)
            ->getContent();

        $this->assertStringContainsString('<details class="pwa-details"', $html);
        $this->assertStringNotContainsString('data-pwa-done', $html);

        $js = file_get_contents(public_path('js/dokypanel.js'));
        $this->assertStringContainsString("serviceWorker.register('/sw.js'", $js);
        $this->assertStringContainsString('beforeinstallprompt', $js);
        $this->assertStringContainsString('appinstalled', $js);
        $this->assertStringContainsString('display-mode: standalone', $js);
        $this->assertStringContainsString('function setPwaStatus(', $js);
        $this->assertStringNotContainsString('data-pwa-done', $js);
    }

    public function test_installer_vhost_serves_service_worker_and_manifest_without_caching(): void
    {
        $vhost = file_get_contents(base_path('../installer/lib/web.sh'));

        $this->assertStringContainsString('<Files "sw.js">', $vhost);
        $this->assertStringContainsString('Header set Cache-Control "no-cache, no-store, must-revalidate"', $vhost);
        $this->assertStringContainsString('Header set Service-Worker-Allowed "/"', $vhost);
        $this->assertStringContainsString('<Files "manifest.webmanifest">', $vhost);
        $this->assertStringContainsString('Header set Cache-Control "public, max-age=2592000"', $vhost);
    }
}
