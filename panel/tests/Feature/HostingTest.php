<?php

namespace Tests\Feature;

use App\Models\Database;
use App\Models\DnsRecord;
use App\Models\DnsZone;
use App\Models\FtpUser;
use App\Models\Site;
use App\Models\User;
use App\Services\AgentClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeAgent;
use Tests\TestCase;

class HostingTest extends TestCase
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

    // ---------- websites ----------

    public function test_reserved_and_invalid_domains_are_rejected(): void
    {
        foreach (['panel.example.com', 'mail.server.example.com', 'nem-domain', 'a..b.hu'] as $domain) {
            $this->actingAs($this->user)->from('/weboldalak/uj')
                ->post('/weboldalak', ['domain' => $domain, 'php_version' => '8.4'])
                ->assertRedirect('/weboldalak/uj')
                ->assertSessionHasErrors('domain');
        }
        $this->assertSame(0, Site::count());
        $this->assertSame([], $this->agent->calls);
    }

    public function test_site_can_be_created_updated_and_deleted(): void
    {
        $this->actingAs($this->user)->post('/weboldalak', [
            'domain' => 'pelda.hu',
            'aliases' => "www.pelda.hu\n",
            'php_version' => '8.4',
        ])->assertRedirect('/weboldalak');

        $site = Site::firstOrFail();
        $this->assertSame('pelda.hu', $site->domain);
        $this->assertSame(['www.pelda.hu'], $site->aliases);
        $this->assertSame('web'.$site->id, $site->user);
        $this->assertSame(1001, $site->uid);
        $this->assertFalse($site->ssl);
        $this->assertSame('applySite', $this->agent->calls[0][0]);
        $this->assertSame('/var/www/vhosts/pelda.hu', $this->agent->calls[0][1]['home']);

        // duplicate domain (also as alias of the existing site) is rejected
        $this->actingAs($this->user)->from('/weboldalak/uj')
            ->post('/weboldalak', ['domain' => 'www.pelda.hu', 'php_version' => '8.4'])
            ->assertSessionHasErrors('domain');

        // update: new PHP version, alias, disabled
        $this->actingAs($this->user)->put('/weboldalak/'.$site->id, [
            'aliases' => 'www.pelda.hu, old.pelda.hu',
            'php_version' => '8.5',
            'enabled' => '1',
        ])->assertRedirect('/weboldalak')->assertSessionHasNoErrors();

        $site->refresh();
        $this->assertSame('8.5', $site->php_version);
        $this->assertSame(['www.pelda.hu', 'old.pelda.hu'], $site->aliases);
        $this->assertTrue($site->enabled);

        // delete
        FtpUser::create(['site_id' => $site->id, 'username' => 'pelda_ftp', 'password' => 'x', 'active' => true]);
        $this->actingAs($this->user)->delete('/weboldalak/'.$site->id)->assertRedirect('/weboldalak');
        $this->assertSame(0, Site::count());
        $this->assertSame(0, FtpUser::count());
        $this->assertSame('deleteSite', end($this->agent->calls)[0]);
    }

    public function test_site_creation_is_rolled_back_when_the_agent_fails(): void
    {
        $this->agent->failSites = true;

        $this->actingAs($this->user)->from('/weboldalak/uj')
            ->post('/weboldalak', ['domain' => 'hiba.hu', 'php_version' => '8.4'])
            ->assertRedirect('/weboldalak/uj')
            ->assertSessionHas('error');

        $this->assertSame(0, Site::count());
    }

    // ---------- databases ----------

    public function test_database_can_be_created_dumped_and_deleted(): void
    {
        $this->actingAs($this->user)->post('/adatbazisok', [
            'name' => 'shop_db',
            'username' => 'shop_user',
            'password' => '',
        ])->assertRedirect('/adatbazisok')->assertSessionHas('success');

        $db = Database::firstOrFail();
        $this->assertSame('shop_db', $db->name);
        $this->assertSame('shop_user', $db->username);
        $this->assertGreaterThanOrEqual(10, strlen($db->password));
        $this->assertSame('dbApply', $this->agent->calls[0][0]);
        $this->assertSame('shop_db', $this->agent->calls[0][1]);

        // encrypted at rest
        $raw = \DB::table('databases')->where('id', $db->id)->value('password');
        $this->assertNotSame($db->password, $raw);

        $response = $this->actingAs($this->user)->get('/adatbazisok/'.$db->id.'/dump');
        $response->assertOk();
        $this->assertStringContainsString('DokyPanel dump of shop_db', $response->getContent());
        $this->assertStringContainsString('attachment;', $response->headers->get('content-disposition'));

        $this->actingAs($this->user)->delete('/adatbazisok/'.$db->id)->assertRedirect('/adatbazisok');
        $this->assertSame(0, Database::count());
    }

    public function test_database_names_and_passwords_are_validated(): void
    {
        $this->actingAs($this->user)->from('/adatbazisok/uj')->post('/adatbazisok', [
            'name' => 'Nagy Betű',
            'username' => 'rossz-név',
            'password' => "rövid ' jelszó",
        ])->assertSessionHasErrors(['name', 'username', 'password']);

        $this->actingAs($this->user)->from('/adatbazisok/uj')->post('/adatbazisok', [
            'name' => 'dokypanel',
            'username' => 'valid_user',
            'password' => '',
        ])->assertSessionHasErrors('name');

        $this->assertSame(0, Database::count());
        $this->assertSame([], $this->agent->calls);
    }

    // ---------- DNS ----------

    public function test_zone_creation_adds_default_records_and_validates_new_ones(): void
    {
        $this->actingAs($this->user)->post('/dns', ['domain' => 'pelda.hu'])
            ->assertRedirect()->assertSessionHas('success');

        $zone = DnsZone::firstOrFail();
        $types = $zone->records()->pluck('type')->all();
        $this->assertContains('A', $types);
        $this->assertContains('NS', $types);
        $this->assertContains('MX', $types);
        $this->assertSame(8, $zone->records()->count());
        $this->assertSame('applyZone', $this->agent->calls[0][0]);

        // duplicate zone is rejected
        $this->actingAs($this->user)->from('/dns/uj')->post('/dns', ['domain' => 'pelda.hu'])
            ->assertSessionHasErrors('domain');

        // valid record
        $this->actingAs($this->user)->post('/dns/'.$zone->id.'/rekordok', [
            'name' => 'blog',
            'type' => 'A',
            'content' => '203.0.113.10',
            'ttl' => '600',
        ])->assertRedirect('/dns/'.$zone->id)->assertSessionHas('success');
        $this->assertDatabaseHas('dns_records', ['zone_id' => $zone->id, 'name' => 'blog', 'type' => 'A', 'ttl' => 600]);

        // invalid record (the agent rejects it): must not be stored, flash error
        $before = $zone->records()->count();
        $this->actingAs($this->user)->from('/dns/'.$zone->id)->post('/dns/'.$zone->id.'/rekordok', [
            'name' => '@',
            'type' => 'CNAME',
            'content' => 'érvénytelen érték',
        ])->assertSessionHas('error');
        $this->assertSame($before, $zone->records()->count());

        // delete a record
        $record = DnsRecord::where('name', 'blog')->firstOrFail();
        $this->actingAs($this->user)->delete('/dns/'.$zone->id.'/rekordok/'.$record->id)
            ->assertRedirect('/dns/'.$zone->id);
        $this->assertDatabaseMissing('dns_records', ['id' => $record->id]);

        // delete the zone
        $this->actingAs($this->user)->delete('/dns/'.$zone->id)->assertRedirect('/dns');
        $this->assertSame(0, DnsZone::count());
        $this->assertSame(0, DnsRecord::count());
    }

    // ---------- FTP ----------

    public function test_ftp_user_lifecycle_and_password_hashing(): void
    {
        $site = Site::create([
            'domain' => 'pelda.hu', 'aliases' => [], 'php_version' => '8.4',
            'user' => 'web1', 'uid' => 1001, 'gid' => 1001, 'enabled' => true, 'ssl' => false,
        ]);

        $this->actingAs($this->user)->post('/ftp', [
            'site_id' => $site->id,
            'username' => 'Pelda_FTP',
            'password' => '',
        ])->assertRedirect('/ftp')->assertSessionHas('success');

        $ftp = FtpUser::firstOrFail();
        $this->assertSame('pelda_ftp', $ftp->username);
        $this->assertSame(1001, $ftp->uid);
        $this->assertSame('/var/www/vhosts/pelda.hu', $ftp->homedir);
        $this->assertStringStartsWith('$6$rounds=5000$', $ftp->password);
        $this->assertTrue($ftp->active);

        // invalid and duplicate username
        $this->actingAs($this->user)->from('/ftp')->post('/ftp', ['site_id' => $site->id, 'username' => 'pelda_ftp', 'password' => ''])
            ->assertSessionHasErrors('username');
        $this->actingAs($this->user)->from('/ftp')->post('/ftp', ['site_id' => $site->id, 'username' => 'a', 'password' => ''])
            ->assertSessionHasErrors('username');

        // disable + password change
        $this->actingAs($this->user)->put('/ftp/'.$ftp->id, ['active' => '0', 'password' => 'uj-jelszo-123'])
            ->assertRedirect('/ftp');
        $ftp->refresh();
        $this->assertFalse($ftp->active);
        $this->assertTrue(password_verify('uj-jelszo-123', $ftp->password));

        $this->actingAs($this->user)->delete('/ftp/'.$ftp->id)->assertRedirect('/ftp');
        $this->assertSame(0, FtpUser::count());
    }

    public function test_guest_cannot_open_phpmyadmin_sso(): void
    {
        $this->get('/pma-sso')->assertRedirect('/login');
    }
}
