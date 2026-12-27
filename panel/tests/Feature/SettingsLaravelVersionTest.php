<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AgentClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeAgent;
use Tests\TestCase;

class SettingsLaravelVersionTest extends TestCase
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

    public function test_settings_page_shows_laravel_as_up_to_date(): void
    {
        $installed = app()->version();

        $this->actingAs($this->user)->get('/beallitasok')->assertOk()
            ->assertSee('Laravel')
            ->assertSee($installed)
            ->assertSee('Naprakész')
            ->assertDontSee('Új verzió érhető el: v');

        $call = collect($this->agent->calls)->firstWhere(0, 'laravelInfo');
        $this->assertSame('laravelInfo', $call[0] ?? null);
        $this->assertSame(explode('.', $installed)[0], $call[1] ?? null);
    }

    public function test_settings_page_shows_newer_laravel_version_badge(): void
    {
        $major = explode('.', app()->version())[0];
        $this->agent->laravelInfo = [
            'reachable' => true,
            'major' => $major,
            'latest' => $major.'.999.0',
            'date' => '2026-12-27',
        ];

        $this->actingAs($this->user)->get('/beallitasok')->assertOk()
            ->assertSee('Új verzió érhető el: v'.$major.'.999.0')
            ->assertSee('Legújabb Laravel')
            ->assertSee('2026-12-27')
            ->assertSee('A Laravel a következő DokyPanel kiadással frissül.');
    }

    public function test_settings_page_handles_unreachable_laravel_version_check(): void
    {
        $this->agent->failLaravelInfo = true;

        $this->actingAs($this->user)->get('/beallitasok')->assertOk()
            ->assertSee('Laravel')
            ->assertSee('Nem ellenőrizhető')
            ->assertDontSee('Új verzió érhető el: v');
    }
}
