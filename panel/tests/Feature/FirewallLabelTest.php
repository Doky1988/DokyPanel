<?php

namespace Tests\Feature;

use App\Models\FirewallLabel;
use App\Models\User;
use App\Services\AgentClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeAgent;
use Tests\TestCase;

class FirewallLabelTest extends TestCase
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

    public function test_automatic_service_name_is_prefilled_and_can_be_renamed(): void
    {
        $this->actingAs($this->user)->get('/tuzfal/2/szerkesztes')->assertOk()
            ->assertSee('value="Weboldalak / panel / webmail (HTTPS)"', false);

        $this->actingAs($this->user)->put('/tuzfal/2', [
            'action' => 'allow', 'port' => '443', 'proto' => 'tcp', 'from' => '', 'name' => 'Honlap és panel',
        ])->assertRedirect('/tuzfal')
            ->assertSessionHas('success', 'A szolgáltatás neve módosítva: „Honlap és panel”.');

        // csak a név változott, az UFW-szabályhoz nem nyúltunk
        $this->assertEmpty(array_filter($this->agent->calls, fn ($c) => $c[0] === 'firewallUpdate'));
        $this->assertSame('443/tcp', $this->agent->fwRules[1]['to']);
        $this->assertDatabaseHas('firewall_labels', [
            'rule_key' => '443/tcp|ALLOW IN|Anywhere',
            'label' => 'Honlap és panel',
        ]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'firewall.update']);

        $this->actingAs($this->user)->get('/tuzfal')->assertOk()
            ->assertSee('Honlap és panel')
            ->assertSee('titkosított webforgalom');

        // a szerkesztő oldal a saját nevet tölti elő
        $this->actingAs($this->user)->get('/tuzfal/2/szerkesztes')->assertOk()
            ->assertSee('value="Honlap és panel"', false)
            ->assertSee('automatikus: Weboldalak / panel / webmail (HTTPS)');
    }

    public function test_clearing_or_typing_the_automatic_name_restores_the_automatic_label(): void
    {
        FirewallLabel::create(['rule_key' => '443/tcp|ALLOW IN|Anywhere', 'label' => 'Honlap és panel']);

        // üresen hagyva visszaáll az automatikus felirat
        $this->actingAs($this->user)->put('/tuzfal/2', [
            'action' => 'allow', 'port' => '443', 'proto' => 'tcp', 'from' => '', 'name' => '',
        ])->assertRedirect('/tuzfal')
            ->assertSessionHas('success', 'A szolgáltatás neve visszaállítva az automatikusra: Weboldalak / panel / webmail (HTTPS).');
        $this->assertDatabaseMissing('firewall_labels', ['rule_key' => '443/tcp|ALLOW IN|Anywhere']);
        $this->actingAs($this->user)->get('/tuzfal')->assertOk()
            ->assertSee('Weboldalak / panel / webmail (HTTPS)')
            ->assertDontSee('Honlap és panel');

        // az automatikus név visszaírása szintén nem ment saját nevet
        FirewallLabel::create(['rule_key' => '443/tcp|ALLOW IN|Anywhere', 'label' => 'Honlap és panel']);
        $this->actingAs($this->user)->put('/tuzfal/2', [
            'action' => 'allow', 'port' => '443', 'proto' => 'tcp', 'from' => '',
            'name' => 'Weboldalak / panel / webmail (HTTPS)',
        ])->assertRedirect('/tuzfal')->assertSessionHas('success');
        $this->assertDatabaseMissing('firewall_labels', ['rule_key' => '443/tcp|ALLOW IN|Anywhere']);
    }

    public function test_adding_a_rule_with_a_custom_service_name(): void
    {
        $this->actingAs($this->user)->post('/tuzfal', [
            'action' => 'allow', 'port' => '8444', 'proto' => 'tcp', 'from' => '', 'name' => 'Saját portál',
        ])->assertRedirect('/tuzfal')->assertSessionHas('success');

        $this->assertSame(['firewallAdd', 'allow', '8444', 'tcp', ''], collect($this->agent->calls)->firstWhere(0, 'firewallAdd'));
        $this->assertDatabaseHas('firewall_labels', [
            'rule_key' => '8444/tcp|ALLOW IN|Anywhere',
            'label' => 'Saját portál',
        ]);

        $this->actingAs($this->user)->get('/tuzfal')->assertOk()
            ->assertSee('Saját portál')
            ->assertSee('saját megnevezés')
            ->assertSee('8444/tcp');

        // név nélküli új szabály -> marad az automatikus „Saját szabály”
        $this->actingAs($this->user)->post('/tuzfal', [
            'action' => 'allow', 'port' => '8445', 'proto' => 'tcp', 'from' => '',
        ])->assertRedirect('/tuzfal')->assertSessionHas('success');
        $this->assertDatabaseMissing('firewall_labels', ['rule_key' => '8445/tcp|ALLOW IN|Anywhere']);

        // túl hosszú név -> validációs hiba, agent nem hívódik
        $before = count(array_filter($this->agent->calls, fn ($c) => $c[0] === 'firewallAdd'));
        $this->actingAs($this->user)->from('/tuzfal')->post('/tuzfal', [
            'action' => 'allow', 'port' => '8446', 'proto' => 'tcp', 'from' => '',
            'name' => str_repeat('a', 81),
        ])->assertSessionHasErrors('name');
        $this->assertSame($before, count(array_filter($this->agent->calls, fn ($c) => $c[0] === 'firewallAdd')));
    }

    public function test_custom_name_follows_the_rule_when_edited_and_is_removed_on_delete(): void
    {
        FirewallLabel::create(['rule_key' => '443/tcp|ALLOW IN|Anywhere', 'label' => 'Régi név']);

        $this->actingAs($this->user)->put('/tuzfal/2', [
            'action' => 'limit', 'port' => '8443', 'proto' => 'tcp', 'from' => '203.0.113.0/24', 'name' => 'Régi név',
        ])->assertRedirect('/tuzfal')->assertSessionHas('success');

        $this->assertDatabaseMissing('firewall_labels', ['rule_key' => '443/tcp|ALLOW IN|Anywhere']);
        $this->assertDatabaseHas('firewall_labels', [
            'rule_key' => '8443/tcp|LIMIT IN|203.0.113.0/24',
            'label' => 'Régi név',
        ]);
        $this->actingAs($this->user)->get('/tuzfal')->assertOk()
            ->assertSee('Régi név')
            ->assertSee('8443/tcp');

        // törléskor a saját név is törlődik
        $this->actingAs($this->user)->delete('/tuzfal/2')->assertRedirect('/tuzfal')->assertSessionHas('success');
        $this->assertDatabaseMissing('firewall_labels', ['rule_key' => '8443/tcp|LIMIT IN|203.0.113.0/24']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'firewall.delete']);
    }
}
