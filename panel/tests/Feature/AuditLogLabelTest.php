<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use App\Support\Format;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuditLogLabelTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_logged_actions_have_hungarian_labels_and_icons(): void
    {
        $actions = [
            'login.success', 'login.trusted_device', 'login.failed', 'login.2fa_failed', 'logout',
            'service.start', 'service.stop', 'service.restart', 'service.reload',
            'settings.password_changed', 'settings.password_failed', 'settings.email_changed',
            'settings.2fa_enabled', 'settings.2fa_disabled', 'settings.recovery_codes_regenerated',
            'settings.trusted_device.revoked', 'settings.trusted_devices.revoked_all',
            'settings.support.start', 'settings.support.stop', 'settings.support.expire', 'settings.support.closed',
            'site.create', 'site.update', 'site.delete', 'site.ssl',
            'db.create', 'db.delete', 'db.password', 'db.dump',
            'dns.zone.create', 'dns.zone.delete', 'dns.record.create', 'dns.record.delete',
            'ftp.create', 'ftp.update', 'ftp.delete',
            'mail.domain.create', 'mail.domain.delete',
            'mail.mailbox.create', 'mail.mailbox.update', 'mail.mailbox.delete',
            'mail.alias.create', 'mail.alias.delete', 'mail.dns.sync',
            'backup.run', 'backup.restore', 'backup.delete',
            'cert.renew', 'phpmyadmin.open',
            'system.updates.apply', 'system.phpmyadmin.update', 'system.roundcube.update',
            'system.panel.update', 'system.update_check', 'system.reboot',
            'system.maintenance.config', 'system.maintenance.run',
            'firewall.add', 'firewall.update', 'firewall.delete',
        ];

        foreach ($actions as $action) {
            $label = Format::actionLabel($action);
            $this->assertNotSame($action, $label, 'Hiányzó magyar címke: '.$action);
            $this->assertStringNotContainsString('.', $label, 'Nyers akciókód maradt: '.$action);
            $this->assertNotSame('i-activity', Format::actionIcon($action), 'Hiányzó ikon: '.$action);
        }

        $this->assertSame('Weboldal létrehozása', Format::actionLabel('site.create'));
        $this->assertSame('Levelezési domain törlése', Format::actionLabel('mail.domain.delete'));
        $this->assertSame('Adatbázis létrehozása', Format::actionLabel('db.create'));
        $this->assertSame('FTP fiók létrehozása', Format::actionLabel('ftp.create'));
        $this->assertSame('Frissítések keresése', Format::actionLabel('system.update_check'));
    }

    public function test_audit_page_translates_existing_action_keys(): void
    {
        $user = User::factory()->create();

        AuditLog::create([
            'user_id' => $user->id,
            'action' => 'site.create',
            'subject' => 'example.com',
            'details' => 'PHP 8.4',
            'ip' => '203.0.113.24',
            'created_at' => now(),
        ]);

        $this->actingAs($user)->get('/naplo')->assertOk()
            ->assertSee('Weboldal létrehozása')
            ->assertSee('example.com')
            ->assertDontSee('site.create');
    }
}
