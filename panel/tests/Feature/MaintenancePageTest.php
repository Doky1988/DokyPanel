<?php

namespace Tests\Feature;

use Tests\TestCase;

class MaintenancePageTest extends TestCase
{
    private function clearMaintenance(): void
    {
        @unlink(storage_path('framework/down'));
        @unlink(storage_path('framework/maintenance.php'));
    }

    protected function tearDown(): void
    {
        $this->clearMaintenance();
        parent::tearDown();
    }

    public function test_static_maintenance_page_is_branded_and_auto_reloads_when_ready(): void
    {
        $file = public_path('dokypanel-maintenance.html');
        $this->assertFileExists($file);
        $html = file_get_contents($file);

        foreach ([
            'DokyPanel', 'A DokyPanel frissül', 'Frissítés folyamatban',
            'Ne zárd be ezt az ablakot', 'Automatikus újratöltés', '/dokypanel-maintenance-status',
            'window.location.reload()', 'prefers-reduced-motion', 'noindex,nofollow',
        ] as $needle) {
            $this->assertStringContainsString($needle, $html);
        }
        $this->assertStringNotContainsString('Önfrissítés folyamatban', $html);
    }

    public function test_custom_503_view_uses_the_static_maintenance_page(): void
    {
        $view = file_get_contents(resource_path('views/errors/503.blade.php'));
        $this->assertStringContainsString("public_path('dokypanel-maintenance.html')", $view);
        $this->assertStringContainsString('file_get_contents', $view);
        $this->assertStringContainsString('A DokyPanel frissül', $view);
    }

    public function test_maintenance_status_returns_503_during_update_and_204_afterwards(): void
    {
        $this->clearMaintenance();

        $this->get('/dokypanel-maintenance-status')->assertNoContent();

        try {
            $this->artisan('down')->assertSuccessful();
            $this->get('/dokypanel-maintenance-status')
                ->assertStatus(503)
                ->assertSee('A DokyPanel frissül')
                ->assertSee('Frissítés folyamatban');
            $this->get('/rendszerallapot')
                ->assertStatus(503)
                ->assertSee('A DokyPanel frissül');
        } finally {
            $this->clearMaintenance();
        }

        $this->get('/dokypanel-maintenance-status')->assertNoContent();
    }

    public function test_apache_vhost_serves_the_static_maintenance_page_when_down_flag_exists(): void
    {
        $web = file_get_contents(base_path('../installer/lib/web.sh'));

        foreach ([
            'RewriteCond ${PANEL_DIR}/storage/framework/down -f',
            'RewriteRule ^ - [R=503,L]',
            'ErrorDocument 503 /dokypanel-maintenance.html',
            'RewriteCond %{REQUEST_URI} !^/dokypanel-maintenance\\\\.html$',
            '"dokypanel-maintenance.html"', 'Header set Cache-Control "no-store"',
        ] as $needle) {
            $this->assertStringContainsString($needle, $web);
        }
    }

    public function test_job_poll_switches_to_the_maintenance_page_on_503(): void
    {
        $js = file_get_contents(public_path('js/dokypanel.js'));
        $this->assertStringContainsString('response.status === 503', $js);
        $this->assertStringContainsString("contentType.indexOf('application/json') === -1", $js);
    }
}
