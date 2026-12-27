<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AgentClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeAgent;
use Tests\TestCase;

class OperationsTest extends TestCase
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

    private function fakeBackup(): array
    {
        return [
            'id' => '20261227-020000', 'created_at' => '2026-12-27T02:00:00+01:00',
            'size_bytes' => 123456, 'parts' => ['databases', 'www', 'mail', 'etc'],
        ];
    }

    // ---------- backups ----------

    public function test_backup_page_lists_backups_and_runs_a_new_one(): void
    {
        $this->agent->backups = [$this->fakeBackup()];

        $this->actingAs($this->user)->get('/biztonsagi-mentes')->assertOk()
            ->assertSee('20261227-020000')->assertSee('2026. 12. 27. 02:00:00');

        $this->actingAs($this->user)->post('/biztonsagi-mentes/mentes')
            ->assertRedirect('/biztonsagi-mentes')->assertSessionHas('success');

        $this->assertContains('backupRun', array_column($this->agent->calls, 0));
        $this->assertDatabaseHas('audit_logs', ['action' => 'backup.run', 'subject' => '20261227-020000']);
        $this->assertCount(2, $this->agent->backups);
    }

    public function test_restore_requires_selection_and_passes_only_known_parts(): void
    {
        $id = '20261227-020000';

        // nothing selected -> validation error
        $this->actingAs($this->user)->from('/biztonsagi-mentes')->post('/biztonsagi-mentes/'.$id.'/visszaallas', ['parts' => []])
            ->assertSessionHasErrors('parts');
        $this->assertEmpty(array_filter($this->agent->calls, fn ($c) => $c[0] === 'backupRestore'));

        // known + unknown part -> only the known one is sent to the agent
        $this->actingAs($this->user)->post('/biztonsagi-mentes/'.$id.'/visszaallas', ['parts' => ['databases', 'nemletezik']])
            ->assertRedirect('/biztonsagi-mentes')->assertSessionHas('success');

        $call = collect($this->agent->calls)->firstWhere(0, 'backupRestore');
        $this->assertSame(['backupRestore', $id, ['databases']], $call);
        $this->assertDatabaseHas('audit_logs', ['action' => 'backup.restore', 'subject' => $id]);
    }

    public function test_restore_and_delete_reject_invalid_backup_ids(): void
    {
        $this->actingAs($this->user)->post('/biztonsagi-mentes/rovid/visszaallas', ['parts' => ['databases']])->assertNotFound();
        $this->actingAs($this->user)->delete('/biztonsagi-mentes/..%2F..%2Fetc')->assertNotFound();
    }

    public function test_backup_can_be_deleted(): void
    {
        $this->agent->backups = [$this->fakeBackup()];
        $this->actingAs($this->user)->delete('/biztonsagi-mentes/20261227-020000')
            ->assertRedirect('/biztonsagi-mentes')->assertSessionHas('success');

        $this->assertSame([], $this->agent->backups);
        $this->assertDatabaseHas('audit_logs', ['action' => 'backup.delete', 'subject' => '20261227-020000']);
    }

    // ---------- firewall ----------

    public function test_firewall_page_shows_rules_and_protects_ssh(): void
    {
        $this->actingAs($this->user)->get('/tuzfal')->assertOk()
            ->assertSee('22/tcp')->assertSee('Védett')->assertSee('443/tcp');

        // deleting the SSH rule is refused by the agent
        $this->actingAs($this->user)->from('/tuzfal')->delete('/tuzfal/1')->assertSessionHas('error');
        $this->assertCount(2, $this->agent->fwRules);
        $this->assertEmpty(array_filter($this->agent->calls, fn ($c) => $c[0] === 'firewallDelete'));

        // a normal rule can be deleted
        $this->actingAs($this->user)->delete('/tuzfal/2')->assertRedirect('/tuzfal')->assertSessionHas('success');
        $this->assertCount(1, $this->agent->fwRules);
        $this->assertDatabaseHas('audit_logs', ['action' => 'firewall.delete']);
    }

    public function test_adding_a_firewall_rule_validates_input(): void
    {
        // invalid port format -> validation error, agent not called
        $this->actingAs($this->user)->from('/tuzfal')->post('/tuzfal', [
            'action' => 'allow', 'port' => 'abc', 'proto' => 'tcp',
        ])->assertSessionHasErrors('port');

        // denying the SSH port is refused by the agent
        $this->actingAs($this->user)->from('/tuzfal')->post('/tuzfal', [
            'action' => 'deny', 'port' => '22', 'proto' => 'tcp',
        ])->assertSessionHas('error');

        $this->assertEmpty(array_filter($this->agent->calls, fn ($c) => $c[0] === 'firewallAdd'));

        // valid rule with a source range
        $this->actingAs($this->user)->post('/tuzfal', [
            'action' => 'allow', 'port' => '8443', 'proto' => 'tcp', 'from' => '203.0.113.0/24',
        ])->assertRedirect('/tuzfal')->assertSessionHas('success');
        $this->assertSame(['firewallAdd', 'allow', '8443', 'tcp', '203.0.113.0/24'], collect($this->agent->calls)->firstWhere(0, 'firewallAdd'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'firewall.add']);
    }

    public function test_firewall_rule_can_be_edited_from_the_panel(): void
    {
        // szerkesztő űrlap előtöltve
        $this->actingAs($this->user)->get('/tuzfal/2/szerkesztes')->assertOk()
            ->assertSee('Szabály szerkesztése')
            ->assertSee('value="443"', false)
            ->assertSee('Módosítás mentése')
            ->assertSee('Mégse');

        // a védett SSH-szabály nem szerkeszthető
        $this->actingAs($this->user)->get('/tuzfal/1/szerkesztes')
            ->assertRedirect('/tuzfal')->assertSessionHas('error');
        $this->actingAs($this->user)->from('/tuzfal')->put('/tuzfal/1', [
            'action' => 'limit', 'port' => '22', 'proto' => 'tcp',
        ])->assertSessionHas('error');
        $this->assertEmpty(array_filter($this->agent->calls, fn ($c) => $c[0] === 'firewallUpdate'));

        // hiányzó szabály
        $this->actingAs($this->user)->get('/tuzfal/99/szerkesztes')
            ->assertRedirect('/tuzfal')->assertSessionHas('error');

        // sikeres módosítás (művelet, port és forrás)
        $this->actingAs($this->user)->put('/tuzfal/2', [
            'action' => 'limit', 'port' => '8443', 'proto' => 'tcp', 'from' => '203.0.113.0/24',
        ])->assertRedirect('/tuzfal')->assertSessionHas('success');
        $call = collect($this->agent->calls)->firstWhere(0, 'firewallUpdate');
        $this->assertSame(['firewallUpdate', 2, 'limit', '8443', 'tcp', '203.0.113.0/24'], $call);
        $this->assertSame('8443/tcp', $this->agent->fwRules[1]['to']);
        $this->assertSame('LIMIT IN', $this->agent->fwRules[1]['action']);
        $this->assertSame('203.0.113.0/24', $this->agent->fwRules[1]['from']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'firewall.update']);

        // változatlan adatokkal mentés -> nincs módosítás
        $this->actingAs($this->user)->put('/tuzfal/2', [
            'action' => 'limit', 'port' => '8443', 'proto' => 'tcp', 'from' => '203.0.113.0/24',
        ])->assertRedirect('/tuzfal')->assertSessionHas('success', 'A tűzfalszabály nem változott.');
    }

    public function test_firewall_rule_update_validates_input_and_refuses_bad_rules(): void
    {
        // hibás port -> validációs hiba, agent nem hívódik
        $this->actingAs($this->user)->from('/tuzfal/2/szerkesztes')->put('/tuzfal/2', [
            'action' => 'allow', 'port' => 'abc', 'proto' => 'tcp',
        ])->assertSessionHasErrors('port');

        // SSH tiltása -> agent elutasítja
        $this->actingAs($this->user)->from('/tuzfal/2/szerkesztes')->put('/tuzfal/2', [
            'action' => 'deny', 'port' => '22', 'proto' => 'tcp',
        ])->assertSessionHas('error');
        $this->assertSame('443/tcp', $this->agent->fwRules[1]['to']);
        $this->assertEmpty(array_filter($this->agent->calls, fn ($c) => $c[0] === 'firewallUpdate'));
    }

    // ---------- system health & logs ----------

    public function test_system_status_page_renders_the_security_checklist(): void
    {
        $this->agent->backups = [$this->fakeBackup()];

        $this->actingAs($this->user)->get('/rendszerallapot')->assertOk()
            ->assertSee('Biztonsági átvizsgálás')
            ->assertSee('Tűzfal (UFW) aktív')
            ->assertSee('SSH root belépés: engedélyezve')
            ->assertSee('fail2ban')
            ->assertSee('linux-image')
            ->assertSee('Utolsó mentés');
    }

    public function test_system_log_viewer_fetches_the_selected_source(): void
    {
        $this->actingAs($this->user)->get('/naplok/rendszer?forras=postfix&sor=50')->assertOk()
            ->assertSee('naplo tartalom: postfix (50 sor)')
            ->assertSee('Műveletek naplója');

        $this->assertSame(['logs', 'postfix', 50], end($this->agent->calls));

        // unknown source falls back to apache, line count is clamped
        $this->actingAs($this->user)->get('/naplok/rendszer?forras=ismeretlen&sor=9999')->assertOk()
            ->assertSee('naplo tartalom: apache (500 sor)');
    }

    public function test_guests_cannot_access_operations_pages(): void
    {
        foreach (['/biztonsagi-mentes', '/tuzfal', '/rendszerallapot', '/naplok/rendszer'] as $url) {
            $this->get($url)->assertRedirect('/login');
        }
    }
}
