<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use App\Services\AgentClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeAgent;
use Tests\TestCase;

class AuditNotificationTest extends TestCase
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

    private function log(string $action, ?int $userId = null, string $subject = 'pelda'): AuditLog
    {
        return AuditLog::create([
            'user_id' => $userId,
            'action' => $action,
            'subject' => $subject,
            'details' => 'részlet',
            'ip' => '127.0.0.1',
            'created_at' => now(),
        ]);
    }

    public function test_unread_audit_events_show_badge_on_bell_and_sidebar(): void
    {
        $this->log('site.create', $this->user->id);
        $this->log('firewall.add', $this->user->id);
        $this->log('login.failed', null);

        $html = $this->actingAs($this->user)->get('/')->assertOk()->getContent();

        $this->assertStringContainsString('class="icon-btn topbar-bell has-unread"', $html);
        $this->assertStringContainsString('<span class="notif-badge" aria-hidden="true">3</span>', $html);
        $this->assertStringContainsString('Műveletek naplója – 3 új bejegyzés', $html);
        $this->assertStringContainsString('<span class="nav-badge unread" title="3 olvasatlan naplóbejegyzés">3</span>', $html);
    }

    public function test_successful_login_and_logout_do_not_create_unread_badge(): void
    {
        $this->log('login.success', $this->user->id);
        $this->log('logout', $this->user->id);

        $html = $this->actingAs($this->user)->get('/')->assertOk()->getContent();
        $this->assertStringNotContainsString('notif-badge', $html);
        $this->assertStringNotContainsString('nav-badge unread', $html);

        $this->log('login.failed', null);
        $html = $this->actingAs($this->user)->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('<span class="notif-badge" aria-hidden="true">1</span>', $html);
    }

    public function test_opening_audit_page_marks_events_as_seen_and_new_event_shows_again(): void
    {
        $this->log('site.create', $this->user->id);
        $this->log('firewall.add', $this->user->id);
        $maxId = (int) AuditLog::max('id');

        $this->actingAs($this->user)->get('/naplo')->assertOk()
            ->assertDontSee('notif-badge', false);

        $this->assertSame($maxId, (int) $this->user->fresh()->audit_last_seen_id);

        $this->log('backup.run', $this->user->id);
        $html = $this->actingAs($this->user)->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('<span class="notif-badge" aria-hidden="true">1</span>', $html);
    }

    public function test_unread_badge_caps_at_99_plus(): void
    {
        $rows = [];
        for ($i = 0; $i < 105; $i++) {
            $rows[] = [
                'action' => 'site.create',
                'subject' => 'pelda'.$i.'.hu',
                'details' => '',
                'ip' => '127.0.0.1',
                'created_at' => now()->toDateTimeString(),
            ];
        }
        AuditLog::insert($rows);

        $html = $this->actingAs($this->user)->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('<span class="notif-badge" aria-hidden="true">99+</span>', $html);
        $this->assertStringContainsString('<span class="nav-badge unread" title="105 olvasatlan naplóbejegyzés">99+</span>', $html);
    }
}
