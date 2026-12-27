<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AgentClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Support\FakeAgent;
use Tests\TestCase;

class SettingsAgentStatusTest extends TestCase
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

    public function test_settings_page_shows_the_real_agent_state_from_the_topbar_data(): void
    {
        Cache::forget('dokypanel.topbar');
        Cache::forget('dokypanel.agent.status');

        $this->actingAs($this->user)->get('/beallitasok')->assertOk()
            ->assertSee('Agent állapota')
            ->assertSee('Elérhető')
            ->assertDontSee('Nem érhető el')
            ->assertSee('Minden szolgáltatás fut');

        // Ha az agent tényleg nem érhető el, a Beállítások oldal és a fejléc is jelzi.
        $this->agent->failStatus = true;
        Cache::forget('dokypanel.topbar');
        Cache::forget('dokypanel.agent.status');

        $this->actingAs($this->user)->get('/beallitasok')->assertOk()
            ->assertSee('Agent állapota')
            ->assertSee('Nem érhető el')
            ->assertSee('Agent offline')
            ->assertSee('server.example.com')
            ->assertDontSee('Elérhető');
    }
}
