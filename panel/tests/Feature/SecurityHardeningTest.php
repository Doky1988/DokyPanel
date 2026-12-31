<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_password_change_rotates_remember_token_and_keeps_current_session(): void
    {
        $user = User::factory()->create([
            'password' => 'correct-horse-battery',
            'remember_token' => 'old-remember-token',
        ]);

        $this->actingAs($user)->get('/beallitasok')->assertOk();

        $this->post('/beallitasok/jelszo', [
            'current_password' => 'correct-horse-battery',
            'password' => 'New-correct-horse-123',
            'password_confirmation' => 'New-correct-horse-123',
        ])->assertRedirect('/beallitasok')->assertSessionHas('success');

        $fresh = $user->fresh();
        $this->assertTrue(Hash::check('New-correct-horse-123', $fresh->password));
        $this->assertNotSame('old-remember-token', $fresh->remember_token);
        $this->assertNotEmpty($fresh->remember_token);

        // A jelenlegi eszköz a jelszócsere után bejelentkezve marad.
        $this->get('/beallitasok')->assertOk();
    }

    public function test_stale_password_hash_session_is_logged_out(): void
    {
        $user = User::factory()->create(['password' => 'correct-horse-battery']);

        $this->actingAs($user)
            ->withSession(['password_hash_web' => 'stale-hash'])
            ->get('/')
            ->assertRedirect('/login');

        $this->assertGuest();
    }

    public function test_admin_cli_reset_rotates_remember_token(): void
    {
        $user = User::factory()->create([
            'email' => 'admin@example.com',
            'password' => 'correct-horse-battery',
            'remember_token' => 'old-remember-token',
        ]);

        $this->artisan('dokypanel:admin', [
            '--email' => 'admin@example.com',
            '--reset' => true,
            '--password' => 'brand-new-password-123',
        ])->assertSuccessful();

        $fresh = $user->fresh();
        $this->assertTrue(Hash::check('brand-new-password-123', $fresh->password));
        $this->assertNotSame('old-remember-token', $fresh->remember_token);
        $this->assertNotEmpty($fresh->remember_token);
    }

    public function test_proftpd_fail2ban_jail_is_installed(): void
    {
        $panel = file_get_contents(base_path('../installer/lib/panel.sh'));

        $this->assertStringContainsString('/etc/fail2ban/jail.d/dokypanel-proftpd.conf', $panel);
        $this->assertStringContainsString('logpath = /var/log/proftpd/proftpd.log', $panel);
        $this->assertStringContainsString('maxretry = 5', $panel);
    }

    public function test_fail2ban_hardening_and_panel_auth_jail_are_installed(): void
    {
        $common = file_get_contents(base_path('../installer/lib/common.sh'));
        $base = file_get_contents(base_path('../installer/lib/base.sh'));
        $panel = file_get_contents(base_path('../installer/lib/panel.sh'));

        foreach ([
            'configure_fail2ban_hardening', 'bantime.increment = true', 'bantime.factor = 2',
            'bantime.maxtime = 1w', '[sshd]', '[recidive]', 'logpath = /var/log/fail2ban.log',
        ] as $needle) {
            $this->assertStringContainsString($needle, $common);
        }
        $this->assertStringContainsString('configure_fail2ban_hardening', $base);
        $this->assertStringContainsString('configure_fail2ban_hardening', $panel);
        $this->assertStringContainsString('/etc/fail2ban/filter.d/dokypanel-auth.conf', $panel);
        $this->assertStringContainsString('/etc/fail2ban/jail.d/dokypanel-auth.conf', $panel);
        $this->assertStringContainsString('logpath = /var/log/dokypanel/auth.log', $panel);
        $this->assertStringContainsString('auth\.(?:failed|2fa_failed) ip=<HOST> email=', $panel);
        $this->assertStringContainsString('port = http,https', $panel);
        $this->assertStringContainsString('maxretry = 10', $panel);
        $this->assertStringContainsString('/etc/logrotate.d/dokypanel-auth', $panel);
        $this->assertStringContainsString('DOKYPANEL_AUTH_LOG=${LOG_DIR}/auth.log', $panel);
        $this->assertStringContainsString('php_admin_value[open_basedir] = ${PANEL_DIR}:/tmp:/usr/share/php:/var/lib/php/sessions:${CONF_DIR}:/run/dokypanel:${pma_session_dir}:${LOG_DIR}', $panel);
    }

    public function test_web_php_apache_and_llmnr_hardening_are_installed(): void
    {
        $common = file_get_contents(base_path('../installer/lib/common.sh'));
        $base = file_get_contents(base_path('../installer/lib/base.sh'));
        $stack = file_get_contents(base_path('../installer/lib/stack.sh'));
        $web = file_get_contents(base_path('../installer/lib/web.sh'));

        foreach ([
            '/etc/apache2/conf-available/zz-dokypanel-security.conf', 'ServerTokens Prod',
            'ServerSignature Off', 'TraceEnable Off', 'UseCanonicalName On',
            'Header always setifempty Strict-Transport-Security "max-age=31536000; includeSubDomains"',
            'Header always setifempty X-Content-Type-Options "nosniff"',
            'Header always setifempty Referrer-Policy "same-origin"',
            'Header always setifempty X-Frame-Options "SAMEORIGIN"',
            'a2enconf zz-dokypanel-security',
            'a2disconf dokypanel-security', 'ensure_php_security_baseline', 'harden_llmnr',
            'apply_existing_security_hardening', 'RewriteRule ^ https://${PANEL_HOST}%{REQUEST_URI}',
        ] as $needle) {
            $this->assertStringContainsString($needle, $web);
        }
        $this->assertStringNotContainsString('https://%{HTTP_HOST}%{REQUEST_URI}', $web);
        // A Debian security.conf-ja után kell betöltődnie, különben felülírja a ServerTokens-t.
        $this->assertGreaterThan(0, strcmp('zz-dokypanel-security.conf', 'security.conf'));
        $this->assertStringContainsString('harden_llmnr', $base);
        foreach ([
            'session.use_strict_mode=1', 'session.use_only_cookies=1',
            'session.cookie_httponly=1', 'session.cookie_samesite=Lax',
            'expose_php=Off', 'display_errors=Off',
        ] as $needle) {
            $this->assertStringContainsString($needle, $stack);
            $this->assertStringContainsString($needle, $common);
        }
        $this->assertStringContainsString('/etc/systemd/resolved.conf.d/dokypanel.conf', $common);
        $this->assertStringContainsString('LLMNR=no', $common);
    }

    public function test_installer_does_not_modify_ssh_configuration(): void
    {
        foreach (['common.sh', 'base.sh', 'stack.sh', 'agent.sh', 'panel.sh', 'web.sh', 'mail.sh'] as $file) {
            $contents = file_get_contents(base_path('../installer/lib/'.$file));
            $this->assertStringNotContainsString('sshd_config', $contents, $file.' must not touch SSH configuration');
            $this->assertStringNotContainsString('PermitRootLogin', $contents, $file.' must not change SSH login policy');
            $this->assertStringNotContainsString('PasswordAuthentication', $contents, $file.' must not change SSH authentication');
        }
    }

    public function test_installer_ptr_check_uses_real_dns_not_etc_hosts(): void
    {
        $installer = file_get_contents(base_path('../installer/dokypanel-install.sh'));
        $common = file_get_contents(base_path('../installer/lib/common.sh'));

        $this->assertStringContainsString('dig +short +time=2 +tries=1', $common);
        $this->assertStringContainsString('"$@" @"$server"', $common);
        foreach (['1.1.1.1', '8.8.8.8', '9.9.9.9'] as $resolver) {
            $this->assertStringContainsString($resolver, $common);
        }
        $this->assertStringContainsString('dns_dig_public', $common);
        $this->assertStringContainsString('dns_ptr_lookup', $installer);
        $this->assertStringNotContainsString('getent hosts "$pub_ip"', $installer);
        $this->assertStringNotContainsString('getent ahostsv4', $common);
        $this->assertStringContainsString('command -v dig', $common);
    }

    public function test_installer_handles_unreachable_public_dns_without_false_record_warning(): void
    {
        $installer = file_get_contents(base_path('../installer/dokypanel-install.sh'));

        $this->assertStringContainsString('dns_unreachable=1', $installer);
        $this->assertStringContainsString('a nyilvános DNS nem érhető el', $installer);
        $this->assertStringContainsString('A nyilvános DNS-lekérdezés nem érhető el', $installer);
    }

    public function test_installer_dns_check_is_deferred_until_dig_is_installed(): void
    {
        $installer = file_get_contents(base_path('../installer/dokypanel-install.sh'));
        $bootstrap = file_get_contents(base_path('../install.sh'));

        $this->assertStringContainsString('DNS_CHECKED=1', $installer);
        $this->assertStringContainsString('ellenőrzés a base szakasz után', $installer);
        $this->assertStringContainsString('$step" == "base" && "$DNS_CHECKED" -eq 0', $installer);
        $this->assertStringNotContainsString('PTR_CHECKED', $installer);
        $this->assertStringContainsString('dnsutils', $bootstrap);
    }

    public function test_installer_keeps_useradd_home_creation(): void
    {
        $common = file_get_contents(base_path('../installer/lib/common.sh'));
        $base = file_get_contents(base_path('../installer/lib/base.sh'));

        $this->assertStringContainsString('useradd --system --create-home --home-dir "$STATE_DIR"', $common);
        $this->assertStringNotContainsString('useradd --system --no-create-home --home-dir "$STATE_DIR"', $common);
        $this->assertStringContainsString('mkdir -p "$(dirname "$LOG_FILE")" "$CONF_DIR" "$LOG_DIR"', $common);
        $this->assertStringNotContainsString('"$CONF_DIR" "$STATE_DIR" "$LOG_DIR"', $common);
        $this->assertStringContainsString('if [[ -d "$STATE_DIR" ]]; then', $common);
        $this->assertStringContainsString('install -d -m 0750 -o root -g dokypanel "$CONF_DIR" "$STATE_DIR"', $base);
    }

    public function test_installer_has_ram_aware_tuning_and_smart_swap(): void
    {
        $common = file_get_contents(base_path('../installer/lib/common.sh'));
        $base = file_get_contents(base_path('../installer/lib/base.sh'));
        $stack = file_get_contents(base_path('../installer/lib/stack.sh'));
        $installer = file_get_contents(base_path('../installer/dokypanel-install.sh'));

        foreach (['system_total_mem_mb', 'swap_target_mb', 'db_buffer_pool_mb', 'apcu_shm_mb', 'SWAP_SIZE_MB="${SWAP_SIZE_MB:-auto}"', '(( pool > 2048 )) && pool=2048', 'apply_existing_memory_tuning', 'apply_clamav_tuning', 'ConcurrentDatabaseReload no'] as $needle) {
            $this->assertStringContainsString($needle, $common);
        }
        $this->assertStringContainsString('apply_existing_memory_tuning', file_get_contents(base_path('../installer/lib/web.sh')));
        $this->assertStringContainsString('apply_clamav_tuning', $stack);
        // A víruskeresés nem kapcsolható ki a memóriatakarékos beállításokkal.
        $this->assertStringNotContainsString('systemctl disable --now clamav-daemon', $common);
        foreach (['swap_target_mb', 'reserve_mb=$(( total_mb / 10 ))', '91-dokypanel-tuning.conf', 'vm.swappiness = 10', 'tcp_bbr', 'net.ipv4.tcp_congestion_control = bbr', 'modprobe tcp_bbr'] as $needle) {
            $this->assertStringContainsString($needle, $base);
        }
        foreach (['db_buffer_pool_mb', 'innodb_buffer_pool_size = ${db_pool_mb}M', 'apcu_shm_mb', 'apc.shm_size=${apcu_mb}M', 'apc.enable_cli=1', 'KeepAliveTimeout 3', 'a2enconf dokypanel-tuning'] as $needle) {
            $this->assertStringContainsString($needle, $stack);
        }
        $this->assertStringContainsString('swap file size in MB, "auto"', $installer);
    }

    public function test_installer_disables_conflicting_clamav_freshclam_once_units(): void
    {
        $common = file_get_contents(base_path('../installer/lib/common.sh'));
        $stack = file_get_contents(base_path('../installer/lib/stack.sh'));

        foreach ([
            'disable_clamav_freshclam_once()',
            'clamav-freshclam-once.timer clamav-freshclam-once.service',
            'ensure_clamav_services_enabled()',
            'systemctl enable clamav-freshclam clamav-daemon',
            'timeout 300 freshclam --quiet',
        ] as $needle) {
            $this->assertStringContainsString($needle, $common);
        }
        $this->assertMatchesRegularExpression(
            '/apply_existing_update_migrations\(\)\s*\{[^}]*ensure_clamav_services_enabled/s',
            $common
        );
        $this->assertStringContainsString('ensure_clamav_services_enabled', $stack);
        $this->assertStringNotContainsString('systemctl disable --now clamav-daemon', $common);
        $this->assertStringNotContainsString('systemctl disable --now clamav-freshclam ', $common);
    }

    public function test_self_update_uses_maintenance_mode_and_preserves_the_flag(): void
    {
        $selfupdate = file_get_contents(base_path('../agent/selfupdate.sh'));
        $panel = file_get_contents(base_path('../installer/lib/panel.sh'));

        $this->assertStringContainsString('panel_maintenance down', $selfupdate);
        $this->assertStringContainsString('panel_maintenance up', $selfupdate);
        $this->assertStringContainsString('artisan "$action" --no-interaction', $selfupdate);
        $this->assertStringContainsString("--exclude 'storage/framework/down'", $panel);
        $this->assertStringContainsString('FPM_BACKUP_DIR', $selfupdate);
        $this->assertStringContainsString('dokypanel-pma.conf', $selfupdate);
    }

    public function test_bootstrap_downloads_and_verifies_the_signed_release_artifacts(): void
    {
        $bootstrap = file_get_contents(base_path('../install.sh'));
        $selfupdate = file_get_contents(base_path('../agent/selfupdate.sh'));

        $this->assertStringContainsString('releases/download', $bootstrap);
        foreach ([
            'RELEASE_PUBKEY="ssh-ed25519 ',
            'DokyPanel-${VERSION}.tar.gz',
            'DokyPanel-${VERSION}.sha256',
            'DokyPanel-${VERSION}.sha256.sig',
            'release.sha256',
            'release.sig',
            'allowed_signers',
            'ssh-keygen -Y verify',
            '-I dokypanel-release -n dokypanel-release',
            'EXPECTED_SHA',
            'ACTUAL_SHA',
            'sha256sum "$TMP_DIR/release.tar.gz"',
            'A kiadás aláírása érvénytelen',
            'A kiadás SHA256 ellenőrzése sikertelen',
        ] as $needle) {
            $this->assertStringContainsString($needle, $bootstrap);
        }
        $this->assertStringNotContainsString('git clone', $bootstrap);
        $this->assertStringNotContainsString('archive/refs/tags/', $bootstrap);

        // Ugyanaz a beégetett nyilvános kulcs, mint az önfrissítőben.
        $this->assertMatchesRegularExpression('/^RELEASE_PUBKEY="(ssh-ed25519 [^"]+)"$/m', $bootstrap);
        preg_match('/^RELEASE_PUBKEY="(ssh-ed25519 [^"]+)"$/m', $bootstrap, $bootstrapKey);
        preg_match('/^RELEASE_PUBKEY="(ssh-ed25519 [^"]+)"$/m', $selfupdate, $selfupdateKey);
        $this->assertNotEmpty($bootstrapKey[1] ?? null);
        $this->assertSame($selfupdateKey[1] ?? null, $bootstrapKey[1] ?? null);
    }

    public function test_self_update_verifies_signed_release_artifacts(): void
    {
        $selfupdate = file_get_contents(base_path('../agent/selfupdate.sh'));
        $release = file_get_contents(base_path('../scripts/release.sh'));

        foreach ([
            'RELEASE_PUBKEY="ssh-ed25519 ',
            'releases/download/${TAG}',
            'release.sha256',
            'release.sig',
            'ssh-keygen -Y verify',
            '-I dokypanel-release -n dokypanel-release',
            'EXPECTED_SHA',
            'ACTUAL_SHA',
            'sha256sum "$TMP_DIR/release.tar.gz"',
            'a kiadás aláírása érvénytelen',
        ] as $needle) {
            $this->assertStringContainsString($needle, $selfupdate);
        }
        $this->assertStringNotContainsString('archive/refs/tags/', $selfupdate);
        $this->assertStringContainsString('git archive --format=tar.gz', $release);
        $this->assertStringContainsString('ssh-keygen -Y sign', $release);
        $this->assertStringContainsString('gh release create', $release);
        $this->assertStringContainsString('--draft', $release);
        $this->assertStringContainsString('gh release edit', $release);
        $this->assertStringContainsString('--draft=false', $release);
        $this->assertStringContainsString('DOKYPANEL_RELEASE_KEY', $release);
    }

    public function test_installer_secrets_are_not_passed_as_process_arguments(): void
    {
        $agent = file_get_contents(base_path('../installer/lib/agent.sh'));
        $panel = file_get_contents(base_path('../installer/lib/panel.sh'));
        $bootstrap = file_get_contents(base_path('../install.sh'));

        $this->assertStringContainsString("curl -fsS --config - --unix-socket", $agent);
        $this->assertStringNotContainsString('curl -fsS --unix-socket /run/dokypanel/agent.sock -H "Authorization:', $agent);
        $this->assertStringContainsString('--password-stdin', $panel);
        $this->assertStringNotContainsString('--password="$panel_pass"', $panel);
        $this->assertStringContainsString('releases/latest', $bootstrap);
    }

    public function test_self_update_takes_shared_maintenance_lock_and_cleans_temp_config(): void
    {
        $selfupdate = file_get_contents(base_path('../agent/selfupdate.sh'));
        $this->assertStringContainsString('flock -n 9', $selfupdate);
        $this->assertStringContainsString('/run/dokypanel/maintenance.lock', $selfupdate);
        $this->assertStringContainsString('rm -f "$TMP_CONF"', $selfupdate);
    }

    public function test_handled_password_hash_rounds_and_minimum_length(): void
    {
        $ftp = file_get_contents(base_path('../panel/app/Models/FtpUser.php'));
        $mail = file_get_contents(base_path('../panel/app/Models/MailMailbox.php'));
        $ftpController = file_get_contents(base_path('../panel/app/Http/Controllers/FtpController.php'));
        $mailController = file_get_contents(base_path('../panel/app/Http/Controllers/MailMailboxController.php'));

        $this->assertStringContainsString("rounds=50000", $ftp);
        $this->assertStringContainsString("rounds=50000", $mail);
        $this->assertStringContainsString("'min:12'", $ftpController);
        $this->assertStringContainsString("'min:12'", $mailController);
    }

    public function test_postfix_local_relay_and_clamav_socket_are_hardened(): void
    {
        $common = file_get_contents(base_path('../installer/lib/common.sh'));
        $mail = file_get_contents(base_path('../installer/lib/mail.sh'));
        $web = file_get_contents(base_path('../installer/lib/web.sh'));
        $stack = file_get_contents(base_path('../installer/lib/stack.sh'));

        foreach ([
            'apply_postfix_local_hardening', 'apply_clamav_socket_hardening',
            'apply_existing_security_hardening',
            '"mynetworks ="', 'authorized_submit_users = root',
            'smtpd_relay_restrictions = permit_sasl_authenticated defer_unauth_destination',
            'smtpd_recipient_restrictions = permit_sasl_authenticated reject_unauth_destination',
            'chmod 2750', 'LocalSocketGroup clamav', 'LocalSocketMode 0660',
            'usermod -aG clamav _rspamd',
            '/etc/systemd/system/clamav-daemon.socket.d/10-dokypanel.conf',
            'SocketMode=0660', 'SocketUser=clamav', 'SocketGroup=clamav',
            'systemctl daemon-reload', 'systemctl try-restart clamav-daemon.socket',
            'systemctl try-restart clamav-daemon',
        ] as $needle) {
            $this->assertStringContainsString($needle, $common);
        }
        $this->assertStringContainsString('apply_postfix_local_hardening', $mail);
        $this->assertStringContainsString('apply_clamav_socket_hardening', $mail);
        $this->assertStringContainsString('apply_rspamd_hardening', $mail);
        foreach ([
            'apply_rspamd_hardening()', 'allow_file_and_shm_inputs = false;',
            'for worker in normal controller proxy', 'worker-$worker.inc',
            'local_dir="/etc/rspamd/local.d"', 'redis.conf', 'rspamadm configtest',
            'servers = \\"127.0.0.1:6379\\";', 'password = \\"${redis_pass}\\";',
        ] as $needle) {
            $this->assertStringContainsString($needle, $common);
        }
        $this->assertStringContainsString('RewriteRule ^ https://${mail_host}%{REQUEST_URI}', $mail);
        $this->assertStringNotContainsString('https://%{HTTP_HOST}%{REQUEST_URI}', $mail);
        $this->assertStringContainsString('permit_sasl_authenticated defer_unauth_destination', $mail);
        $this->assertStringNotContainsString('permit_mynetworks', $mail);
        $this->assertStringContainsString('"mynetworks ="', $stack);
        $this->assertStringNotContainsString('mynetworks = 127.0.0.0/8', $mail);
        $this->assertStringNotContainsString('mynetworks = 127.0.0.0/8', $stack);
        $this->assertStringContainsString('apply_existing_security_hardening', $web);
    }

    public function test_roundcube_uses_loopback_and_has_its_own_fail2ban_jail(): void
    {
        $common = file_get_contents(base_path('../installer/lib/common.sh'));
        $mail = file_get_contents(base_path('../installer/lib/mail.sh'));

        foreach ([
            'apply_roundcube_hardening',
            'normalize_roundcube_loopback_config',
            "DokyPanel: Roundcube loopback",
            "ssl://127.0.0.1:993",
            "tls://127.0.0.1:587",
            "'imap_host'",
            "'smtp_host'",
            "'peer_name'",
            "'verify_peer_name'",
            "'log_logins'",
            "'log_dir'",
            'userlogins.log',
            'roundcube-auth',
            'failregex = Failed login for .* from <HOST> in session',
            'ignoreip = 127.0.0.1/8 ::1',
        ] as $needle) {
            $this->assertStringContainsString($needle, $common);
        }
        foreach ([
            'apply_roundcube_hardening',
            "\$config['imap_host'] = ['ssl://127.0.0.1:993'];",
            "\$config['smtp_host'] = 'tls://127.0.0.1:587';",
            "'peer_name' => '\${mail_host}'",
            "\$config['log_logins'] = true;",
            "Header always set Content-Security-Policy \"frame-ancestors 'self'\"",
        ] as $needle) {
            $this->assertStringContainsString($needle, $mail);
        }
        $this->assertStringContainsString('apply_roundcube_hardening', file_get_contents(base_path('../installer/lib/common.sh')));
    }

    public function test_dovecot_quota_is_wired_to_the_mailbox_quota_field(): void
    {
        $mail = file_get_contents(base_path('../installer/lib/mail.sh'));
        $common = file_get_contents(base_path('../installer/lib/common.sh'));

        foreach ([
            "mail_plugins {\n  quota = yes\n}",
            'quota_storage_size = 1G',
            'quota "User quota" {',
            "CONCAT(m.quota_mb * 1024 * 1024, 'B') AS quota_storage_size",
            "protocol imap {\n  mail_plugins {\n    quota = yes\n    imap_quota = yes\n  }\n}",
            "protocol pop3 {\n  mail_plugins {\n    quota = yes\n  }\n}",
            "protocol lmtp {\n  mail_plugins {\n    quota = yes\n    sieve = yes\n  }\n}",
        ] as $needle) {
            $this->assertStringContainsString($needle, $mail);
        }
        $this->assertStringContainsString('apply_existing_mail_quota_config()', $common);
        $this->assertStringContainsString("CONCAT(m.quota_mb * 1024 * 1024, 'B') AS quota_storage_size", $common);
        $this->assertStringContainsString('doveconf -n -c "$tmp"', $common);
    }

    public function test_base_firewall_opens_the_detected_ssh_ports_instead_of_a_hardcoded_port(): void
    {
        $base = file_get_contents(base_path('../installer/lib/base.sh'));

        $this->assertStringContainsString('sshd -T', $base);
        $this->assertStringContainsString('awk \'$1 == "port" { print $2 }\'', $base);
        $this->assertStringContainsString('ufw allow "${ssh_port}/tcp"', $base);
        $this->assertStringNotContainsString('ufw allow 22/tcp', $base);
    }

    public function test_write_conf_writes_atomically_with_final_permissions(): void
    {
        $common = file_get_contents(base_path('../installer/lib/common.sh'));

        $this->assertStringContainsString('mktemp "${dst}.dokypanel.XXXXXX"', $common);
        $this->assertStringContainsString('chmod "$mode" "$tmp"', $common);
        $this->assertStringContainsString('chown "$owner" "$tmp"', $common);
        $this->assertStringContainsString('mv -f "$tmp" "$dst"', $common);
        $this->assertStringNotContainsString('cat >"$dst"', $common);
    }

    public function test_rspamd_uses_local_bind_for_dnsbl_checks_and_safer_task_timeout(): void
    {
        $common = file_get_contents(base_path('../installer/lib/common.sh'));

        foreach ([
            'rspamd_install_local_file "$local_dir/options.inc"',
            'nameserver = ["127.0.0.1"];',
            'task_timeout = 20s;',
            'DNSBL-ellenőrzésekhez a helyi BIND-et használjuk',
        ] as $needle) {
            $this->assertStringContainsString($needle, $common);
        }
    }

    public function test_self_update_creates_private_backup_files(): void
    {
        $selfupdate = file_get_contents(base_path('../agent/selfupdate.sh'));

        $this->assertStringContainsString("set -Eeuo pipefail\numask 077", $selfupdate);
        $this->assertStringContainsString('chmod 0600 "$BACKUP_TAR" "$DB_BACKUP"', $selfupdate);
    }

    public function test_laravel_tinker_is_a_development_dependency_only(): void
    {
        $composer = json_decode((string) file_get_contents(base_path('composer.json')), true);
        $lock = json_decode((string) file_get_contents(base_path('composer.lock')), true);

        $this->assertArrayNotHasKey('laravel/tinker', $composer['require']);
        $this->assertArrayHasKey('laravel/tinker', $composer['require-dev']);
        $prod = array_column($lock['packages'], 'name');
        $dev = array_column($lock['packages-dev'], 'name');
        $this->assertNotContains('laravel/tinker', $prod);
        $this->assertContains('laravel/tinker', $dev);
    }

    public function test_installer_installs_keyhelp_extensions_and_opcache_defaults(): void
    {
        $stack = file_get_contents(base_path('../installer/lib/stack.sh'));

        foreach (['apcu', 'bz2', 'gmp', 'imagick', 'ldap', 'mailparse', 'memcached', 'soap', 'tidy', 'xsl', 'PHP_EXTS_EXTRA'] as $needle) {
            $this->assertStringContainsString($needle, $stack);
        }
        $this->assertStringContainsString('opcache.memory_consumption=128', $stack);
        $this->assertStringContainsString('opcache.save_comments=1', $stack);
        $this->assertStringContainsString('realpath_cache_size=4096k', $stack);
    }

    public function test_installer_has_banner_and_quiet_bootstrap(): void
    {
        $common = file_get_contents(base_path('../installer/lib/common.sh'));
        $bootstrap = file_get_contents(base_path('../install.sh'));

        $this->assertStringContainsString('dokypanel_banner()', $common);
        $this->assertStringContainsString('Minden, amire egy szerverhez szükséged van', $common);
        $this->assertStringContainsString('Készítette: Orosz Zsolt', $common);
        $this->assertStringContainsString('info@zsolti.hu', $common);
        $this->assertStringContainsString('https://www.zsolti.hu', $common);
        $this->assertStringContainsString('VERSION_CODENAME', $common);
        $this->assertStringContainsString('#0f9488', $common);
        $this->assertStringContainsString('#22d3ee', $common);
        $this->assertStringContainsString('COLORTERM', $common);
        $this->assertStringContainsString('dokypanel_banner', $bootstrap);
        $this->assertStringContainsString('RELEASE_PUBKEY="ssh-ed25519 ', $bootstrap);
        $this->assertStringNotContainsString('git clone', $bootstrap);
        $installer = file_get_contents(base_path('../installer/dokypanel-install.sh'));
        $this->assertStringContainsString('--yes|-y', $installer);
        $this->assertStringContainsString('Telepítési adatok', $installer);
        $this->assertStringContainsString('DNS ellenőrzés', $installer);
        $this->assertStringContainsString('Panel címe:', $installer);
        $this->assertStringContainsString('LC_ALL=C.UTF-8 wc -m', $installer);
        $this->assertStringContainsString('A szerver teljes hosztneve (FQDN)', $installer);
        $this->assertStringContainsString('Admin e-mail:', $installer);
        $this->assertStringContainsString('INITIAL_ADMIN_PASSWORD', file_get_contents(base_path('../installer/lib/panel.sh')));
        $this->assertStringContainsString("Let's Encrypt: ", $installer);
        $this->assertStringNotContainsString('· ACME=', $installer);
        $this->assertStringNotContainsString('Kezdeti admin e-mail', $installer);
    }

    public function test_self_update_runs_existing_install_migrations_once_via_migrate_stage(): void
    {
        $common = file_get_contents(base_path('../installer/lib/common.sh'));
        $web = file_get_contents(base_path('../installer/lib/web.sh'));
        $migrate = file_get_contents(base_path('../installer/lib/migrate.sh'));
        $installer = file_get_contents(base_path('../installer/dokypanel-install.sh'));
        $selfupdate = file_get_contents(base_path('../agent/selfupdate.sh'));

        $this->assertStringContainsString('apply_existing_update_migrations()', $common);
        $this->assertStringContainsString("apply_existing_memory_tuning\n    apply_existing_security_hardening\n    apply_existing_mail_quota_config\n    ensure_clamav_services_enabled\n    apply_serial_getty_fix", $common);
        $this->assertStringContainsString('apply_serial_getty_fix()', $common);
        $this->assertStringContainsString('serial-getty@ttyS0.service', $common);
        $this->assertStringContainsString('failed to get terminal attributes', $common);
        $this->assertStringContainsString('apply_serial_getty_fix', file_get_contents(base_path('../installer/lib/base.sh')));
        $this->assertStringContainsString('chown root:root /var/spool/postfix/etc/resolv.conf', $common);
        $this->assertStringContainsString('grep -vF \'postfix/postlog: warning: not set-gid', $common);
        $this->assertStringContainsString('/etc/apache2/conf-available/dokypanel-security.conf', $web);
        $this->assertStringContainsString('stage_migrate()', $migrate);
        $this->assertStringContainsString('apply_existing_update_migrations', $migrate);
        $this->assertStringContainsString('DOKYPANEL_SKIP_MIGRATIONS', $web);
        $this->assertStringContainsString('apply_existing_memory_tuning', $web);
        $this->assertStringContainsString('apply_existing_security_hardening', $web);
        $this->assertStringContainsString('base|stack|agent|panel|web|mail|migrate)', $installer);
        $this->assertStringContainsString('migrate) echo "Meglévő telepítés migrációi"', $installer);

        $this->assertStringContainsString('DOKYPANEL_SKIP_MIGRATIONS=1 bash', $selfupdate);
        $this->assertStringContainsString('--stage panel', $selfupdate);
        $this->assertStringContainsString('--stage web', $selfupdate);
        $this->assertStringContainsString('--stage migrate', $selfupdate);
        $this->assertStringContainsString('--stage agent', $selfupdate);
        $this->assertStringContainsString('a migrációk futtatása sikertelen', $selfupdate);
        $this->assertLessThan(
            strpos($selfupdate, '--stage migrate'),
            strpos($selfupdate, '--stage panel')
        );
        $this->assertLessThan(
            strpos($selfupdate, '--stage migrate'),
            strpos($selfupdate, '--stage web')
        );
        $this->assertLessThan(
            strpos($selfupdate, '--stage agent'),
            strpos($selfupdate, '--stage migrate')
        );
    }

    public function test_agent_unit_allows_setgid_and_site_migration_retries_after_failure(): void
    {
        $agentUnit = file_get_contents(base_path('../installer/lib/agent.sh'));
        $sites = file_get_contents(base_path('../agent/sites.go'));

        $this->assertStringContainsString('ProtectHome=true', $agentUnit);
        $this->assertStringNotContainsString('ProtectKernelModules=true', $agentUnit);
        $this->assertStringNotContainsString('RestrictSUIDSGID=true', $agentUnit);
        $this->assertStringContainsString('/var/lib/dokypanel/site-isolation-v2', $sites);
        $this->assertStringNotContainsString('/var/lib/dokypanel/site-isolation-v1', $sites);
        $this->assertStringContainsString('will retry on next agent start', $sites);
    }

    public function test_agent_installer_uses_verified_official_go_toolchain(): void
    {
        $agent = file_get_contents(base_path('../installer/lib/agent.sh'));

        foreach ([
            'GO_TOOLCHAIN_VERSION="1.27.5"',
            'GO_TOOLCHAIN_SHA256_AMD64="174b28eaedab04ef98bf14ee72d24122d14f66fcde618c76028b61d9f88fff91"',
            'GO_TOOLCHAIN_SHA256_ARM64="6646f0fca41f88090aef3ebbfc2b93a80b33c329f16f8a140302809eea0ebbdb"',
            'https://go.dev/dl/go${GO_TOOLCHAIN_VERSION}.linux-${arch}.tar.gz',
            'sha256sum -c -',
            'ensure_go_toolchain',
            'ln -sfn "$GO_TOOLCHAIN_BIN" /usr/local/bin/go',
            'CGO_ENABLED=0 "$GO_TOOLCHAIN_BIN" build -trimpath -ldflags="-s -w"',
        ] as $needle) {
            $this->assertStringContainsString($needle, $agent);
        }
        $this->assertStringNotContainsString('apt_install -q golang-go', $agent);
    }

    public function test_internal_docs_are_not_exposed_in_the_public_repo(): void
    {
        $this->assertFileDoesNotExist(base_path('../docs/support-workflow.md'));
        $this->assertFileDoesNotExist(base_path('../docs/architecture.md'));

        $readme = file_get_contents(base_path('../README.md'));
        $this->assertStringNotContainsString('docs/support-workflow.md', $readme);
        $this->assertStringNotContainsString('docs/architecture.md', $readme);
    }

    public function test_readme_is_the_landing_page_with_a_version_marker_updated_by_release_script(): void
    {
        $readme = file_get_contents(base_path('../README.md'));
        $release = file_get_contents(base_path('../scripts/release.sh'));

        $this->assertStringContainsString('<strong>Aktuális verzió:</strong> v'.config('dokypanel.version'), $readme);
        $this->assertStringContainsString('docs/features.md', $readme);
        $this->assertStringContainsString('docs/install.md', $readme);
        $this->assertStringNotContainsString('docs/architecture.md', $readme);
        $this->assertStringNotContainsString('docs/support-workflow.md', $readme);
        $this->assertStringNotContainsString('M0–M6 kész', $readme);
        $this->assertStringContainsString('docs/screenshots/dashboard-desktop.png', $readme);
        $this->assertStringContainsString('docs/screenshots/weboldalak-desktop.png', $readme);
        $this->assertStringContainsString('docs/screenshots/levelezes-mobile.png', $readme);
        $this->assertStringContainsString('docs/screenshots/rendszerallapot-desktop.png', $readme);
        $this->assertStringContainsString('[LICENSE](LICENSE)', $readme);
        $this->assertFileExists(base_path('../docs/features.md'));
        $this->assertFileExists(base_path('../docs/screenshots/dashboard-desktop.png'));
        $this->assertFileExists(base_path('../LICENSE'));
        $this->assertStringContainsString('GNU AFFERO GENERAL PUBLIC LICENSE', file_get_contents(base_path('../LICENSE')));
        $this->assertStringContainsString('Copyright (C) 2026 Orosz Zsolt', file_get_contents(base_path('../LICENSE')));
        $this->assertStringContainsString('Aktuális verzió', $release);
        $this->assertStringContainsString('README.md', $release);
    }
}
