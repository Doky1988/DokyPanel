<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SystemOverviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_system_page_has_summary_tasks_and_collapsible_sections(): void
    {
        $user = User::factory()->create();

        $html = $this->actingAs($user)->get('/rendszerallapot')->assertOk()->getContent();

        $this->assertStringContainsString('Biztonsági állapot', $html);
        $this->assertStringContainsString('Teendők', $html);
        $this->assertStringContainsString('Kétfaktoros hitelesítés nincs bekapcsolva', $html);

        // A részletes ellenőrzés és a fájlrendszer-útvonalak alapból összecsukva vannak.
        $this->assertMatchesRegularExpression('/<details class="card fold-card" id="security-checklist">/s', $html);
        $this->assertMatchesRegularExpression('/<details class="card fold-card">\s*<summary>\s*<div class="fold-main">\s*<div class="card-title"><svg[^>]*>.*?<\/svg>Frissítési útmutató<\/div>/s', $html);
        $this->assertMatchesRegularExpression('/<details class="card fold-card">\s*<summary>\s*<div class="fold-main">\s*<div class="card-title">Fájlrendszer és útvonalak<\/div>/s', $html);
        $this->assertStringContainsString('id="system-updates"', $html);

        $js = file_get_contents(public_path('js/dokypanel.js'));
        $this->assertStringContainsString('function openHashDetails(', $js);
    }

    public function test_system_page_shows_priority_tasks_when_action_is_needed(): void
    {
        $user = User::factory()->create();
        $agent = new \Tests\Support\FakeAgent;
        $this->app->instance(\App\Services\AgentClient::class, $agent);
        $agent->rebootRequired = true;
        $agent->updates = [
            'total' => 2, 'security' => 1, 'list' => ['php8.4-fpm → 8.4.30-1'], 'held_back' => [],
        ];

        $this->actingAs($user)->get('/rendszerallapot')->assertOk()
            ->assertSee('Teendők')
            ->assertSee('Újraindítás szükséges')
            ->assertSee('Újraindítás most')
            ->assertSee('2 csomagfrissítés érhető el')
            ->assertSee('Kétfaktoros hitelesítés nincs bekapcsolva')
            ->assertSee(route('system.reboot'), false)
            ->assertSee('href="#system-updates"', false);
    }
}
