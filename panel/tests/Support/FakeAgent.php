<?php

namespace Tests\Support;

use App\Services\AgentClient;
use App\Services\AgentException;

/**
 * In-memory stand-in for the Go agent used by feature tests.
 */
class FakeAgent extends AgentClient
{
    public array $calls = [];

    public bool $failSites = false;

    public bool $failZones = false;

    public array $certList = [];

    public function __construct()
    {
        // no socket / token needed
    }

    public bool $failStatus = false;

    public string $publicIpv4 = '203.0.113.10';

    public ?string $installedAt = '2026-01-01T00:00:00+00:00';

    public function status(): array
    {
        if ($this->failStatus) {
            throw new AgentException('A DokyPanel agent nem érhető el.');
        }

        return [
            'host' => [
                'hostname' => 'server.example.com', 'os' => 'Debian GNU/Linux 13 (trixie)', 'kernel' => '6.12.122',
                'cpus' => 4, 'uptime' => 3600, 'load' => ['0.10', '0.20', '0.30'],
                'time' => '2026-12-27T10:00:00+01:00', 'public_ipv4' => $this->publicIpv4,
            ],
            'cpu_percent' => 12.5,
            'memory' => ['total' => 4294967296, 'used' => 2147483648, 'available' => 2147483648, 'percent' => 50.0],
            'swap' => ['total' => 1073741824, 'used' => 0],
            'disk' => ['mount' => '/', 'total' => 42949672960, 'used' => 21474836480, 'avail' => 21474836480, 'percent' => 50.0],
            'net' => ['rx_bytes' => 1048576, 'tx_bytes' => 524288],
            'services' => [
                ['name' => 'apache2', 'label' => 'Apache', 'role' => 'Webkiszolgáló', 'active' => true],
            ],
            'php_versions' => ['8.4' => '8.4.29', '8.5' => '8.5.14'],
        ];
    }

    public array $appInfo = [
        'os' => 'Debian GNU/Linux 13 (trixie)', 'arch' => 'amd64', 'kernel' => '6.12.122',
        'go' => '1.27.5',
        'apache' => '2.4.72', 'bind' => '9.20.30',
        'php' => ['8.4' => '8.4.29', '8.5' => '8.5.14'],
        'default_php' => '8.4.29',
        'mariadb' => '11.8.9', 'proftpd' => '1.3.8c', 'postfix' => '3.10.13', 'dovecot' => '2.4.1',
        'rspamd' => '4.3.4', 'clamav' => '1.4.6', 'phpmyadmin' => '5.2.3', 'roundcube' => '1.7.7',
        'openssl' => '3.5.10', 'curl' => '8.14.1', 'redis' => '8.0.2', 'certbot' => '4.0.0',
    ];

    public bool $failAppInfo = false;

    public function appInfo(): array
    {
        if ($this->failAppInfo) {
            throw new AgentException('az alkalmazásverziók nem kérdezhetők le');
        }

        return ['ok' => true, 'info' => $this->appInfo];
    }

    public function certs(): array
    {
        return ['certs' => $this->certList];
    }

    public function services(bool $force = false): array
    {
        $this->calls[] = ['services', $force];

        return ['services' => [
            ['name' => 'apache2', 'label' => 'Apache', 'role' => 'Webkiszolgáló', 'version' => '2.4.62', 'active' => true, 'enabled' => 'enabled', 'state' => 'active'],
            ['name' => 'named', 'label' => 'BIND', 'role' => 'Névkiszolgáló', 'version' => '9.20.0', 'active' => false, 'enabled' => 'enabled', 'state' => 'inactive'],
        ]];
    }

    public function applySite(array $payload): array
    {
        $this->calls[] = ['applySite', $payload];
        if ($this->failSites) {
            throw new AgentException('szimulált agent hiba');
        }

        return ['ok' => true, 'enabled' => $payload['enabled'], 'ssl' => $payload['ssl'], 'uid' => 1001, 'gid' => 1001];
    }

    public function deleteSite(array $payload): array
    {
        $this->calls[] = ['deleteSite', $payload];

        return ['ok' => true];
    }

    public function issueCert(string $domain, array $aliases = [], ?string $certName = null): array
    {
        $this->calls[] = ['issueCert', $domain, $aliases, $certName];

        return ['ok' => true, 'output' => 'success'];
    }

    public function applyZone(string $domain, array $records, array $nameservers = []): array
    {
        $this->calls[] = ['applyZone', $domain, $records];
        if ($this->failZones) {
            throw new AgentException('szimulált zóna hiba');
        }
        foreach ($records as $record) {
            if (str_contains((string) $record['content'], 'érvénytelen')) {
                throw new AgentException('érvénytelen rekord érték');
            }
        }

        return ['ok' => true, 'serial' => 123];
    }

    public function deleteZone(string $domain): array
    {
        $this->calls[] = ['deleteZone', $domain];

        return ['ok' => true];
    }

    public function dbApply(string $name, string $user, string $password): array
    {
        $this->calls[] = ['dbApply', $name, $user];

        return ['ok' => true];
    }

    public function dbPassword(string $user, string $password): array
    {
        $this->calls[] = ['dbPassword', $user];

        return ['ok' => true];
    }

    public function dbDelete(string $name, string $user): array
    {
        $this->calls[] = ['dbDelete', $name, $user];

        return ['ok' => true];
    }

    public array $sieveCalls = [];

    public bool $failMail = false;

    public function applyMailDomain(string $domain): array
    {
        $this->calls[] = ['applyMailDomain', $domain];
        if ($this->failMail) {
            throw new AgentException('szimulált mail hiba');
        }

        return ['ok' => true, 'domain' => $domain, 'selector' => 'dkim', 'dkim_record' => 'v=DKIM1; k=rsa; p=TESTPUBLICKEY'.str_repeat('A', 80)];
    }

    public function deleteMailDomain(string $domain): array
    {
        $this->calls[] = ['deleteMailDomain', $domain];

        return ['ok' => true];
    }

    public function applyMailSieve(string $email, string $script): array
    {
        $this->sieveCalls[] = ['email' => $email, 'script' => $script];

        return ['ok' => true];
    }

    public string $mailboxWarning = '';

    public function deleteMailbox(string $email): array
    {
        $this->calls[] = ['deleteMailbox', $email];
        $res = ['ok' => true];
        if ($this->mailboxWarning !== '') {
            $res['warning'] = $this->mailboxWarning;
        }

        return $res;
    }

    public function mailStatus(): array
    {
        return ['ok' => true, 'queue' => 0];
    }

    public bool $failPmaSession = false;

    public function chownPmaSession(string $sessionId): array
    {
        $this->calls[] = ['chownPmaSession', $sessionId];
        if ($this->failPmaSession) {
            throw new AgentException('a session fájl tulajdonjogának beállítása sikertelen');
        }

        return ['ok' => true];
    }

    // ---------- M3 ----------

    public array $backups = [];

    public array $fwRules = [
        ['number' => 1, 'to' => '22/tcp', 'action' => 'ALLOW IN', 'from' => 'Anywhere', 'protected' => true, 'editable' => false, 'ipv6' => false, 'mode' => 'allow', 'port' => '22', 'proto' => 'tcp', 'source' => ''],
        ['number' => 2, 'to' => '443/tcp', 'action' => 'ALLOW IN', 'from' => 'Anywhere', 'protected' => false, 'editable' => true, 'ipv6' => false, 'mode' => 'allow', 'port' => '443', 'proto' => 'tcp', 'source' => ''],
        ['number' => 3, 'to' => '22/tcp (v6)', 'action' => 'ALLOW IN', 'from' => 'Anywhere (v6)', 'protected' => true, 'editable' => false, 'ipv6' => true, 'mode' => 'allow', 'port' => '22', 'proto' => 'tcp', 'source' => ''],
        ['number' => 4, 'to' => '443/tcp (v6)', 'action' => 'ALLOW IN', 'from' => 'Anywhere (v6)', 'protected' => false, 'editable' => true, 'ipv6' => true, 'mode' => 'allow', 'port' => '443', 'proto' => 'tcp', 'source' => ''],
    ];
    public function backupList(): array
    {
        return ['ok' => true, 'backups' => $this->backups, 'keep' => 7];
    }

    public bool $failBackupRun = false;

    public function backupRun(): array
    {
        $this->calls[] = ['backupRun'];
        if ($this->failBackupRun) {
            throw new AgentException('a mentés nem sikerült');
        }
        $b = [
            'id' => '20261227-020000', 'created_at' => '2026-12-27T02:00:00+01:00',
            'size_bytes' => 123456, 'parts' => ['databases', 'www', 'mail', 'etc'],
        ];
        array_unshift($this->backups, $b);

        return ['ok' => true, 'backup' => $b];
    }

    public function backupDelete(string $id): array
    {
        $this->backups = array_values(array_filter($this->backups, fn ($b) => $b['id'] !== $id));
        $this->calls[] = ['backupDelete', $id];

        return ['ok' => true];
    }

    public function backupRestore(string $id, array $parts): array
    {
        $this->calls[] = ['backupRestore', $id, $parts];

        return ['ok' => true, 'notes' => ['Adatbázisok visszaállítva.', 'A szolgáltatások újratöltve.'], 'safety_backup' => '20261227-030000'];
    }

    public function firewallList(): array
    {
        return ['ok' => true, 'enabled' => true, 'rules' => $this->fwRules, 'ssh_port' => 22];
    }

    public function firewallAdd(string $action, string $port, string $proto, string $from = ''): array
    {
        if ($action === 'deny' && in_array($port, ['22', '22:23'], true)) {
            throw new AgentException('az SSH portjának (22) tiltása nem engedélyezett');
        }
        $this->calls[] = ['firewallAdd', $action, $port, $proto, $from];

        $next = empty($this->fwRules) ? 1 : (max(array_column($this->fwRules, 'number')) + 1);
        $baseTo = $port.'/'.$proto;
        $baseFrom = $from !== '' ? $from : 'Anywhere';
        $actionLabel = strtoupper($action).' IN';
        $add = function (bool $v6) use (&$next, $baseTo, $baseFrom, $actionLabel, $action, $port, $proto, $from): void {
            $this->fwRules[] = [
                'number' => $next++,
                'to' => $baseTo.($v6 ? ' (v6)' : ''),
                'action' => $actionLabel,
                'from' => $baseFrom.($v6 && $baseFrom === 'Anywhere' ? ' (v6)' : ''),
                'protected' => false,
                'editable' => true,
                'ipv6' => $v6,
                'mode' => $action,
                'port' => $port,
                'proto' => $proto,
                'source' => $from,
            ];
        };
        if ($from === '') {
            $add(false);
            $add(true);
        } elseif (str_contains($from, ':')) {
            $add(true);
        } else {
            $add(false);
        }

        return ['ok' => true];
    }

    public function firewallUpdate(int $number, string $action, string $port, string $proto, string $from = ''): array
    {
        if ($action === 'deny' && in_array($port, ['22', '22:23'], true)) {
            throw new AgentException('az SSH portjának (22) tiltása nem engedélyezett');
        }
        $idx = null;
        foreach ($this->fwRules as $i => $r) {
            if ($r['number'] === $number) {
                $idx = $i;
                break;
            }
        }
        if ($idx === null) {
            throw new AgentException('a szabály nem található');
        }
        $r = $this->fwRules[$idx];
        if (! empty($r['protected'])) {
            throw new AgentException('az SSH-t mindenhonnan engedélyező szabály nem szerkeszthető a panelről');
        }
        if (isset($r['editable']) && empty($r['editable'])) {
            throw new AgentException('ez a szabály a panelen nem szerkeszthető');
        }
        if (($r['mode'] ?? '') === $action && ($r['port'] ?? '') === $port && ($r['proto'] ?? '') === $proto && ($r['source'] ?? '') === $from) {
            return ['ok' => true, 'unchanged' => true];
        }
        $this->calls[] = ['firewallUpdate', $number, $action, $port, $proto, $from];

        $strip = fn (string $v): string => trim((string) preg_replace('/\s*\(v6\)\s*$/', '', trim($v)));
        $oldSig = $strip($r['to']).'|'.$r['action'].'|'.$strip($r['from']);
        $baseTo = $port.'/'.$proto;
        $baseFrom = $from !== '' ? $from : 'Anywhere';
        $actionLabel = strtoupper($action).' IN';
        $keepV4 = $from === '' || ! str_contains($from, ':');
        $keepV6 = $from === '' || str_contains($from, ':');

        $updated = [];
        foreach ($this->fwRules as $x) {
            $sig = $strip($x['to']).'|'.$x['action'].'|'.$strip($x['from']);
            if ($sig !== $oldSig) {
                $updated[] = $x;
                continue;
            }
            $isV6 = ! empty($x['ipv6']);
            if ($isV6 ? ! $keepV6 : ! $keepV4) {
                continue;
            }
            $updated[] = array_merge($x, [
                'to' => $baseTo.($isV6 ? ' (v6)' : ''),
                'action' => $actionLabel,
                'from' => $baseFrom.($isV6 && $baseFrom === 'Anywhere' ? ' (v6)' : ''),
                'mode' => $action,
                'port' => $port,
                'proto' => $proto,
                'source' => $from,
            ]);
        }
        $this->fwRules = array_values($updated);

        return ['ok' => true, 'unchanged' => false];
    }

    public function firewallDelete(int $number): array
    {
        $target = null;
        foreach ($this->fwRules as $r) {
            if ($r['number'] === $number) {
                $target = $r;
                break;
            }
        }
        if ($target === null) {
            throw new AgentException('a szabály nem található');
        }
        if (! empty($target['protected'])) {
            throw new AgentException('az SSH-t mindenhonnan engedélyező szabály nem törölhető a panelről');
        }

        $strip = fn (string $v): string => trim((string) preg_replace('/\s*\(v6\)\s*$/', '', trim($v)));
        $sig = $strip($target['to']).'|'.$target['action'].'|'.$strip($target['from']);
        $numbers = [$number];
        foreach ($this->fwRules as $cand) {
            $csig = $strip($cand['to']).'|'.$cand['action'].'|'.$strip($cand['from']);
            if ($cand['number'] !== $number && $csig === $sig && ! empty($cand['ipv6']) !== ! empty($target['ipv6'])) {
                if (! empty($cand['protected'])) {
                    throw new AgentException('az SSH-t mindenhonnan engedélyező szabály nem törölhető a panelről');
                }
                $numbers[] = $cand['number'];
                break;
            }
        }
        $this->fwRules = array_values(array_filter($this->fwRules, fn ($r) => ! in_array($r['number'], $numbers, true)));
        $this->calls[] = ['firewallDelete', $number];

        return ['ok' => true];
    }

    public bool $rebootRequired = false;

    public array $updates = [
        'total' => 2, 'security' => 1,
        'list' => ['php8.4-fpm → 8.4.30', 'linux-image → 6.12.123'],
    ];

    public array $pmaInfo = [
        'installed' => '5.2.3', 'latest' => '5.2.3', 'date' => '2025-10-08',
        'update_available' => false, 'can_update' => false, 'major_update' => false, 'reachable' => true,
    ];

    public bool $failPmaInfo = false;

    public array $rcInfo = [
        'installed' => '1.7.7', 'latest' => '1.7.7', 'date' => '2026-11-23',
        'update_available' => false, 'can_update' => false, 'major_update' => false, 'reachable' => true,
    ];

    public bool $failRcInfo = false;

    public array $panelInfo = [
        'installed' => '0.15.0', 'latest' => '0.15.0',
        'update_available' => false, 'reachable' => true, 'running' => false,
    ];

    public bool $failPanelInfo = false;

    public array $goInfo = [
        'installed' => '1.27.5', 'latest' => '1.27.5',
        'supported' => ['1.27.5', '1.26.12'], 'outdated' => false, 'reachable' => true,
    ];

    public bool $failGoInfo = false;

    public ?array $job = null;

    public bool $failUpdatesStart = false;

    public bool $failPmaUpdateStart = false;

    public bool $failRcUpdateStart = false;

    public bool $failPanelUpdateStart = false;

    public bool $failReboot = false;

    public ?array $systemCheckOverride = null;

    public function systemCheck(): array
    {
        if ($this->systemCheckOverride !== null) {
            return $this->systemCheckOverride;
        }

        return [
            'time' => '2026-12-27T10:00:00+01:00',
            'installed_at' => $this->installedAt ?? '',
            'reboot_required' => $this->rebootRequired,
            'ssh' => ['permitrootlogin' => 'yes', 'passwordauthentication' => 'yes', 'pubkeyauthentication' => 'yes'],
            'updates' => array_merge($this->updates, ['held_back' => $this->heldBack]),
            'firewall' => ['enabled' => true, 'rules' => count($this->fwRules)],
            'fail2ban' => ['jails' => [['name' => 'sshd', 'banned' => 1, 'total_banned' => 5]], 'banned' => 1],
            'backups' => ['count' => count($this->backups), 'last' => $this->backups[0]['created_at'] ?? null],
        ];
    }

    public function systemJob(): array
    {
        return ['job' => $this->job];
    }

    public function systemUpdatesStart(): array
    {
        $this->calls[] = ['systemUpdatesStart'];
        if ($this->failUpdatesStart) {
            throw new AgentException('már fut egy karbantartási feladat');
        }
        $this->job = [
            'id' => '20261227-101500-updates', 'kind' => 'updates', 'running' => true,
            'started' => '2026-12-27T10:15:00+01:00', 'ok' => false,
        ];

        return ['ok' => true, 'job' => $this->job];
    }

    public function systemReboot(): array
    {
        $this->calls[] = ['systemReboot'];
        if ($this->failReboot) {
            throw new AgentException('az újraindítás nem indítható');
        }

        return ['ok' => true];
    }

    public function phpMyAdminInfo(): array
    {
        $this->calls[] = ['phpMyAdminInfo'];
        if ($this->failPmaInfo) {
            throw new AgentException('phpmyadmin.net nem érhető el');
        }

        return $this->pmaInfo;
    }

    public function roundcubeInfo(): array
    {
        $this->calls[] = ['roundcubeInfo'];
        if ($this->failRcInfo) {
            throw new AgentException('a Roundcube kiadásai nem érhetők el');
        }

        return $this->rcInfo;
    }

    public function panelInfo(): array
    {
        $this->calls[] = ['panelInfo'];
        if ($this->failPanelInfo) {
            throw new AgentException('a GitHub kiadások nem érhetők el');
        }

        return $this->panelInfo;
    }

    public function refreshPanelInfo(): array
    {
        $this->calls[] = ['refreshPanelInfo'];
        if ($this->failPanelInfo) {
            throw new AgentException('a GitHub kiadások nem érhetők el');
        }

        return $this->panelInfo;
    }

    public function goInfo(): array
    {
        $this->calls[] = ['goInfo'];
        if ($this->failGoInfo) {
            throw new AgentException('a go.dev kiadáslista nem érhető el');
        }

        return $this->goInfo;
    }

    public ?array $laravelInfo = null;

    public bool $failLaravelInfo = false;

    public function laravelInfo(string $major): array
    {
        $this->calls[] = ['laravelInfo', $major];
        if ($this->failLaravelInfo) {
            throw new AgentException('a Packagist nem érhető el');
        }

        return $this->laravelInfo ?? [
            'reachable' => true, 'major' => $major,
            'latest' => app()->version(), 'date' => '2026-12-22',
        ];
    }

    public array $maintenance = [
        'config' => ['enabled' => true, 'time' => '03:30', 'phpmyadmin_auto' => true, 'roundcube_auto' => true, 'notify_email' => '', 'notify_mode' => 'changes'],
        'last' => null,
        'history' => [],
        'timer' => 'active',
    ];

    public bool $failMaintenance = false;

    public bool $failMaintenanceInfo = false;

    public bool $maintenanceTimerFail = false;

    public bool $failMaintenanceStart = false;

    public array $heldBack = [];

    public array $testEmailResult = ['ok' => true, 'to' => 'admin@example.com'];

    public ?array $savedMaintenanceConfig = null;

    public function systemMaintenance(): array
    {
        $this->calls[] = ['systemMaintenance'];
        if ($this->failMaintenanceInfo) {
            throw new AgentException('a karbantartási állapot nem olvasható');
        }

        return $this->maintenance;
    }

    public function systemMaintenanceConfig(array $config): array
    {
        $this->calls[] = ['systemMaintenanceConfig', $config];
        if ($this->failMaintenance) {
            throw new AgentException('a beállítások mentése sikertelen');
        }
        $this->savedMaintenanceConfig = $config;
        $this->maintenance['config'] = $config;
        if ($this->maintenanceTimerFail) {
            return ['ok' => true, 'config' => $config, 'timer_ok' => false, 'timer_error' => 'systemctl hiba'];
        }

        return ['ok' => true, 'config' => $config, 'timer_ok' => true];
    }

    public function systemMaintenanceStart(): array
    {
        $this->calls[] = ['systemMaintenanceStart'];
        if ($this->failMaintenanceStart) {
            throw new AgentException('már fut egy karbantartási feladat');
        }
        $this->job = [
            'id' => '20261227-103000-maintenance', 'kind' => 'maintenance', 'running' => true,
            'started' => '2026-12-27T10:30:00+01:00', 'ok' => false,
        ];

        return ['ok' => true, 'job' => $this->job];
    }

    public function systemMaintenanceTestEmail(): array
    {
        $this->calls[] = ['systemMaintenanceTestEmail'];

        return $this->testEmailResult;
    }

    public function phpMyAdminUpdateStart(): array
    {
        $this->calls[] = ['phpMyAdminUpdateStart'];
        if ($this->failPmaUpdateStart) {
            throw new AgentException('a phpMyAdmin már naprakész (5.2.3)');
        }
        $this->job = [
            'id' => '20261227-101600-phpmyadmin', 'kind' => 'phpmyadmin', 'running' => true,
            'started' => '2026-12-27T10:16:00+01:00', 'ok' => false,
        ];

        return ['ok' => true, 'job' => $this->job];
    }

    public function roundcubeUpdateStart(): array
    {
        $this->calls[] = ['roundcubeUpdateStart'];
        if ($this->failRcUpdateStart) {
            throw new AgentException('a Roundcube már naprakész (1.7.7)');
        }
        $this->job = [
            'id' => '20261227-102000-roundcube', 'kind' => 'roundcube', 'running' => true,
            'started' => '2026-12-27T10:20:00+01:00', 'ok' => false,
        ];

        return ['ok' => true, 'job' => $this->job];
    }

    public function panelUpdateStart(): array
    {
        $this->calls[] = ['panelUpdateStart'];
        if ($this->failPanelUpdateStart) {
            throw new AgentException('a panel már naprakész (0.15.0)');
        }
        $this->job = [
            'id' => '20261227-103000-panel', 'kind' => 'panel', 'running' => true,
            'started' => '2026-12-27T10:30:00+01:00', 'ok' => false,
        ];

        return ['ok' => true, 'job' => $this->job];
    }

    public function logs(string $name, int $lines = 200): array
    {
        $this->calls[] = ['logs', $name, $lines];

        return ['ok' => true, 'name' => $name, 'content' => "naplo tartalom: {$name} ({$lines} sor)", 'time' => '2026-12-27T10:00:00+01:00'];
    }

    public function dumpDatabase(string $name): string
    {
        return $this->databaseDumpStream($name)->getContents();
    }

    public function databaseDumpStream(string $name): \Psr\Http\Message\StreamInterface
    {
        $this->calls[] = ['dumpDatabase', $name];

        return \GuzzleHttp\Psr7\Utils::streamFor("-- DokyPanel dump of {$name}\nCREATE TABLE t (id INT);\n");
    }

    // ---------- Temporary support access ----------

    public array $supportCalls = [];

    public array $support = [
        'active' => false,
        'user' => 'dokypanel-support',
        'hostname' => 'server.example.com',
        'ssh_port' => 22,
        'host_key_type' => 'ssh-ed25519',
        'host_key_fingerprint' => 'SHA256:testhostkeyfingerprint',
        'host_key_public' => 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAITestHostKey',
        'connected' => false,
        'connections' => [],
        'remaining_seconds' => 0,
    ];

    public string $supportPrivateKey = "-----BEGIN OPENSSH PRIVATE KEY-----\nTESTPRIVATEKEYDATA\n-----END OPENSSH PRIVATE KEY-----\n";

    public bool $failSupport = false;

    public bool $failSupportStart = false;

    public bool $failSupportStop = false;

    public function supportStatus(): array
    {
        if ($this->failSupport) {
            throw new AgentException('A támogatási állapot nem kérdezhető le.');
        }

        return $this->support;
    }

    public function supportStart(string $mode, int $durationHours): array
    {
        $this->supportCalls[] = ['supportStart', $mode, $durationHours];
        if ($this->failSupportStart) {
            throw new AgentException('már aktív egy támogatási munkamenet');
        }
        $started = now();
        $expires = $started->copy()->addHours($durationHours);
        $this->support = array_merge($this->support, [
            'active' => true,
            'id' => 'support-session-1',
            'mode' => $mode,
            'started_at' => $started->toIso8601String(),
            'expires_at' => $expires->toIso8601String(),
            'remaining_seconds' => $durationHours * 3600,
            'connected' => false,
            'connections' => [],
        ]);
        unset($this->support['last_ended']);

        return [
            'ok' => true,
            'support' => $this->support,
            'private_key' => $this->supportPrivateKey,
            'connection' => [
                'host' => $this->support['hostname'],
                'port' => $this->support['ssh_port'],
                'user' => $this->support['user'],
                'command' => 'ssh -i dokypanel-support.key -o IdentitiesOnly=yes -o StrictHostKeyChecking=yes -o UserKnownHostsFile=dokypanel-support_known_hosts -p '.$this->support['ssh_port'].' '.$this->support['user'].'@'.$this->support['hostname'],
                'host_key_type' => $this->support['host_key_type'],
                'host_key_fingerprint' => $this->support['host_key_fingerprint'],
                'host_key_public' => $this->support['host_key_public'],
            ],
        ];
    }

    public function supportStop(): array
    {
        $this->supportCalls[] = ['supportStop'];
        if ($this->failSupportStop) {
            throw new AgentException('a támogatási hozzáférés megszakítása sikertelen');
        }
        if (empty($this->support['active'])) {
            return ['ok' => true, 'stopped' => false, 'support' => $this->support];
        }
        $ended = [
            'id' => $this->support['id'] ?? 'support-session-1',
            'mode' => $this->support['mode'] ?? 'diagnostics',
            'started_at' => $this->support['started_at'] ?? now()->toIso8601String(),
            'expires_at' => $this->support['expires_at'] ?? now()->toIso8601String(),
            'ended_at' => now()->toIso8601String(),
            'reason' => 'stopped',
        ];
        $this->support = array_merge($this->support, [
            'active' => false,
            'connected' => false,
            'connections' => [],
            'remaining_seconds' => 0,
            'last_ended' => $ended,
        ]);
        unset($this->support['id'], $this->support['mode'], $this->support['started_at'], $this->support['expires_at']);

        return ['ok' => true, 'stopped' => true, 'support' => $this->support, 'ended' => $ended];
    }
}
