<?php

namespace Tests\Feature;

use App\Models\DnsRecord;
use App\Models\DnsZone;
use App\Models\MailAlias;
use App\Models\MailDomain;
use App\Models\MailMailbox;
use App\Models\User;
use App\Services\AgentClient;
use App\Support\MailDns;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeAgent;
use Tests\TestCase;

class MailTest extends TestCase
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
            'dokypanel.dmarc_rua' => 'dmarc@example.net',
        ]);
        $this->agent = new FakeAgent;
        $this->app->instance(AgentClient::class, $this->agent);
        $this->user = User::factory()->create();
    }

    private function createDomain(string $domain = 'example.com'): MailDomain
    {
        $this->actingAs($this->user)->post('/levelezes', ['domain' => $domain])
            ->assertRedirect()->assertSessionHas('success');

        return MailDomain::where('domain', $domain)->firstOrFail();
    }

    public function test_creating_a_mail_domain_stores_dkim_and_syncs_the_bind_zone(): void
    {
        // Existing BIND zone for the domain (via the DNS module).
        $this->actingAs($this->user)->post('/dns', ['domain' => 'example.com'])->assertRedirect();
        $zone = DnsZone::firstOrFail();

        $domain = $this->createDomain('example.com');

        $this->assertSame('dkim', $domain->dkim_selector);
        $this->assertStringStartsWith('v=DKIM1; k=rsa; p=TESTPUBLICKEY', $domain->dkim_public);
        $this->assertSame('mail.example.com', $domain->mailHost());

        // The zone now contains MX, SPF, DMARC and DKIM records (added by the panel).
        $types = $zone->records()->get()->map(fn (DnsRecord $r) => $r->name.'/'.$r->type)->all();
        $this->assertContains('@/MX', $types);
        $this->assertContains('@/SPF', $types);
        $this->assertContains('_dmarc/DMARC', $types);
        $this->assertContains('dkim._domainkey/DKIM', $types);
        $this->assertDatabaseHas('audit_logs', ['action' => 'mail.domain.create', 'subject' => 'example.com']);
        $this->assertContains('applyMailDomain', array_column($this->agent->calls, 0));
    }

    public function test_mail_domain_creation_failure_is_rolled_back_and_duplicates_rejected(): void
    {
        $this->agent->failMail = true;
        $this->actingAs($this->user)->from('/levelezes/uj')->post('/levelezes', ['domain' => 'hiba.com'])
            ->assertRedirect('/levelezes/uj')->assertSessionHas('error');
        $this->assertSame(0, MailDomain::count());

        $this->agent->failMail = false;
        $this->createDomain('example.com');
        $this->actingAs($this->user)->from('/levelezes/uj')->post('/levelezes', ['domain' => 'example.com'])
            ->assertSessionHasErrors('domain');
        $this->assertSame(1, MailDomain::count());

        // reserved and invalid domains
        $this->actingAs($this->user)->from('/levelezes/uj')->post('/levelezes', ['domain' => 'panel.example.com'])
            ->assertSessionHasErrors('domain');
    }

    public function test_mailbox_creation_hashes_the_password_with_sha512_crypt(): void
    {
        $domain = $this->createDomain();

        $this->actingAs($this->user)->post('/levelezes/'.$domain->id.'/postafiak', [
            'local_part' => 'Info',
            'name' => 'Info',
            'quota_mb' => '2048',
            'password' => '',
        ])->assertRedirect('/levelezes/'.$domain->id)->assertSessionHas('success');

        $mb = MailMailbox::firstOrFail();
        $this->assertSame('info@example.com', $mb->email);
        $this->assertSame(2048, $mb->quota_mb);
        $this->assertStringStartsWith('{SHA512-CRYPT}$6$rounds=5000$', $mb->password_hash);

        $flash = session('success');
        $this->assertSame(1, preg_match('/Jelszó: (\S+)/u', $flash, $m));
        $this->assertSame($mb->password_hash, '{SHA512-CRYPT}'.crypt($m[1], substr($mb->password_hash, 14)));

        // duplicate and invalid local parts are rejected
        $this->actingAs($this->user)->from('/levelezes/'.$domain->id)->post('/levelezes/'.$domain->id.'/postafiak', [
            'local_part' => 'info', 'quota_mb' => '1024',
        ])->assertSessionHasErrors('local_part');
        $this->actingAs($this->user)->from('/levelezes/'.$domain->id)->post('/levelezes/'.$domain->id.'/postafiak', [
            'local_part' => 'Nagy Betű', 'quota_mb' => '1024',
        ])->assertSessionHasErrors('local_part');
        $this->assertSame(1, MailMailbox::count());
    }

    public function test_autoresponder_writes_and_removes_the_sieve_script(): void
    {
        $domain = $this->createDomain();
        $mb = $domain->mailboxes()->create([
            'email' => 'teszt@example.com', 'local_part' => 'teszt',
            'password_hash' => MailMailbox::hashPassword('valami-jelszo-1'), 'quota_mb' => 1024, 'active' => true,
        ]);

        $this->actingAs($this->user)->put('/levelezes/'.$domain->id.'/postafiak/'.$mb->id, [
            'name' => 'Teszt', 'quota_mb' => '2048', 'active' => '1',
            'autoresponder_enabled' => '1',
            'autoresponder_subject' => 'Szabadság "értesítés"',
            'autoresponder_body' => "Köszönöm a leveled.\nHamarosan válaszolok.",
        ])->assertRedirect('/levelezes/'.$domain->id)->assertSessionHasNoErrors();

        $mb->refresh();
        $this->assertTrue($mb->autoresponder_enabled);
        $this->assertSame(2048, $mb->quota_mb);
        $script = end($this->agent->sieveCalls)['script'];
        $this->assertStringContainsString('require ["vacation"];', $script);
        $this->assertStringContainsString('Szabadság \"értesítés\"', $script);
        $this->assertStringContainsString('Köszönöm a leveled.\nHamarosan válaszolok.', $script);

        // Missing subject/body with autoresponder enabled -> validation error, no agent call.
        $count = count($this->agent->sieveCalls);
        $this->actingAs($this->user)->from('/levelezes/'.$domain->id.'/postafiak/'.$mb->id.'/szerkesztes')
            ->put('/levelezes/'.$domain->id.'/postafiak/'.$mb->id, [
                'name' => 'Teszt', 'quota_mb' => '1024', 'active' => '1', 'autoresponder_enabled' => '1',
            ])->assertSessionHasErrors(['autoresponder_subject', 'autoresponder_body']);
        $this->assertSame($count, count($this->agent->sieveCalls));

        // Disabling removes the script.
        $this->actingAs($this->user)->put('/levelezes/'.$domain->id.'/postafiak/'.$mb->id, [
            'name' => 'Teszt', 'quota_mb' => '1024', 'active' => '1',
        ])->assertRedirect('/levelezes/'.$domain->id);
        $this->assertFalse($mb->fresh()->autoresponder_enabled);
        $this->assertSame('', end($this->agent->sieveCalls)['script']);
    }

    public function test_aliases_forwarding_and_catch_all_validation(): void
    {
        $domain = $this->createDomain();

        // normal alias with two destinations, normalised
        $this->actingAs($this->user)->post('/levelezes/'.$domain->id.'/aliasok', [
            'source' => 'Info@Example.com',
            'destination' => 'Admin@Example.com, external@example.net, admin@example.com',
        ])->assertRedirect('/levelezes/'.$domain->id)->assertSessionHasNoErrors();
        $alias = MailAlias::firstOrFail();
        $this->assertSame('info@example.com', $alias->source);
        $this->assertSame('admin@example.com, external@example.net', $alias->destination);

        // catch-all
        $this->actingAs($this->user)->post('/levelezes/'.$domain->id.'/aliasok', [
            'source' => '@', 'destination' => 'admin@example.com',
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('mail_aliases', ['domain_id' => $domain->id, 'source' => '@example.com']);

        // duplicate source
        $this->actingAs($this->user)->from('/levelezes/'.$domain->id)->post('/levelezes/'.$domain->id.'/aliasok', [
            'source' => 'info', 'destination' => 'admin@example.com',
        ])->assertSessionHasErrors('source');

        // invalid destination + foreign domain source
        $this->actingAs($this->user)->from('/levelezes/'.$domain->id)->post('/levelezes/'.$domain->id.'/aliasok', [
            'source' => 'support', 'destination' => 'nem-email',
        ])->assertSessionHasErrors('destination');
        $this->actingAs($this->user)->from('/levelezes/'.$domain->id)->post('/levelezes/'.$domain->id.'/aliasok', [
            'source' => 'x@other.com', 'destination' => 'admin@example.com',
        ])->assertSessionHasErrors('source');

        $this->actingAs($this->user)->delete('/levelezes/'.$domain->id.'/aliasok/'.$alias->id)->assertRedirect();
        $this->assertSame(1, MailAlias::where('domain_id', $domain->id)->count());
    }

    public function test_mailbox_and_domain_deletion_rules(): void
    {
        $domain = $this->createDomain();
        $mb = $domain->mailboxes()->create([
            'email' => 'admin@example.com', 'local_part' => 'admin',
            'password_hash' => MailMailbox::hashPassword('valami-jelszo-1'), 'quota_mb' => 1024, 'active' => true,
        ]);

        // domain with a mailbox cannot be deleted
        $this->actingAs($this->user)->from('/levelezes/'.$domain->id)->delete('/levelezes/'.$domain->id)
            ->assertSessionHas('error');
        $this->assertSame(1, MailDomain::count());

        // deleting the mailbox removes the maildir through the agent
        $this->actingAs($this->user)->delete('/levelezes/'.$domain->id.'/postafiak/'.$mb->id)
            ->assertRedirect('/levelezes/'.$domain->id)
            ->assertSessionHas('success', 'A(z) admin@example.com postafiók, a levelei és a webmail-beállításai törölve.');
        $this->assertSame(0, MailMailbox::count());
        $this->assertSame(['deleteMailbox', 'admin@example.com'], end($this->agent->calls));

        // now the domain can be deleted
        $this->actingAs($this->user)->delete('/levelezes/'.$domain->id)->assertRedirect('/levelezes');
        $this->assertSame(0, MailDomain::count());
        $this->assertSame('deleteMailDomain', end($this->agent->calls)[0]);
    }

    public function test_mailbox_delete_shows_a_warning_when_webmail_cleanup_failed(): void
    {
        $domain = MailDomain::create(['domain' => 'example.com', 'dkim_selector' => 'dkim', 'dkim_public' => 'v=DKIM1; p=abc']);
        $mb = MailMailbox::create([
            'domain_id' => $domain->id, 'email' => 'admin@example.com', 'local_part' => 'admin',
            'password_hash' => MailMailbox::hashPassword('valami-jelszo-1'), 'quota_mb' => 1024, 'active' => true,
        ]);
        $this->agent->mailboxWarning = 'A webmail-beállítások törlése nem sikerült (a postafiók és a levelei törölve).';

        $this->actingAs($this->user)->delete('/levelezes/'.$domain->id.'/postafiak/'.$mb->id)
            ->assertRedirect('/levelezes/'.$domain->id)
            ->assertSessionHas('success')
            ->assertSessionHas('warning', 'A webmail-beállítások törlése nem sikerült (a postafiók és a levelei törölve).');
        $this->assertSame(0, MailMailbox::count());
    }

    public function test_required_dns_records(): void
    {
        $domain = new MailDomain(['domain' => 'example.com', 'dkim_selector' => 'dkim', 'dkim_public' => 'v=DKIM1; k=rsa; p=ABC']);
        $records = collect(MailDns::requiredRecords($domain))->keyBy(fn ($r) => $r['type'].' '.$r['name']);

        $this->assertSame('mail.example.com', $records['MX example.com']['value']);
        $this->assertSame(10, $records['MX example.com']['priority']);
        $this->assertSame('v=spf1 mx -all', $records['TXT example.com']['value']);
        $this->assertStringContainsString('rua=mailto:dmarc@example.net', $records['TXT _dmarc.example.com']['value']);
        $this->assertSame('v=DKIM1; k=rsa; p=ABC', $records['TXT dkim._domainkey.example.com']['value']);
    }
}
