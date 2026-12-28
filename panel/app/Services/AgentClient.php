<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Talks to the DokyPanel agent over its local Unix socket.
 */
class AgentClient
{
    private string $socket;

    private string $token;

    public function __construct(?string $socket = null, ?string $token = null)
    {
        $this->socket = $socket ?? (string) config('dokypanel.agent_socket');
        $this->token = $token ?? $this->readToken();
    }

    private function readToken(): string
    {
        $path = (string) config('dokypanel.agent_token_file');
        $token = @file_get_contents($path);
        if ($token === false || trim($token) === '') {
            throw new AgentException('Az agent tokenje nem olvasható: '.$path);
        }

        return trim($token);
    }

    private function send(string $method, string $path, array $data = [], int $timeout = 20): Response
    {
        try {
            $pending = Http::withToken($this->token)
                ->acceptJson()
                ->timeout($timeout)
                ->withOptions([
                    'curl' => [CURLOPT_UNIX_SOCKET_PATH => $this->socket],
                ]);

            return $method === 'GET'
                ? $pending->get('http://localhost'.$path)
                : $pending->post('http://localhost'.$path, $data);
        } catch (ConnectionException $e) {
            throw new AgentException('A DokyPanel agent nem érhető el.', 0, $e);
        }
    }

    private function request(string $method, string $path, array $data = [], int $timeout = 20): array
    {
        $response = $this->send($method, $path, $data, $timeout);

        if (! $response->successful()) {
            $message = $response->json('error') ?? ('HTTP '.$response->status());

            throw new AgentException((string) $message);
        }

        return $response->json() ?? [];
    }

    // ---------- M0 ----------

    public function health(): array
    {
        return $this->request('GET', '/v1/health');
    }

    public function status(): array
    {
        return $this->request('GET', '/v1/status', [], 15);
    }

    public function statusCached(int $ttl = 2): array
    {
        return Cache::remember('dokypanel.agent.status', $ttl, fn () => $this->status());
    }

    public function appInfo(): array
    {
        return $this->request('GET', '/v1/app-info', [], 15);
    }

    public function appInfoCached(int $ttl = 300): array
    {
        // Az agent saját cache-e dpkg- és app-könyvtár-változásra invalidálódik;
        // a panel ne tartson külön, hosszú életű másolatot.
        return $this->appInfo();
    }

    public static function forgetStatusCache(): void
    {
        Cache::forget('dokypanel.agent.status');
        Cache::forget('dokypanel.topbar');
    }

    public static function forgetTopbarCache(): void
    {
        Cache::forget('dokypanel.topbar');
    }

    public static function forgetAgentCaches(): void
    {
        foreach ([
            'dokypanel.agent.status',
            'dokypanel.agent.appinfo',
            'dokypanel.agent.pma',
            'dokypanel.agent.roundcube',
            'dokypanel.agent.panel',
            'dokypanel.topbar',
        ] as $key) {
            Cache::forget($key);
        }
    }

    public function services(bool $force = false): array
    {
        return $this->request('GET', $force ? '/v1/services?refresh=1' : '/v1/services');
    }

    public function serviceAction(string $name, string $action): array
    {
        return $this->request('POST', '/v1/services/'.rawurlencode($name).'/'.rawurlencode($action), [], 180);
    }

    public function certs(): array
    {
        return $this->request('GET', '/v1/certs');
    }

    // ---------- M1: sites ----------

    public function applySite(array $payload): array
    {
        return $this->request('POST', '/v1/sites/apply', $payload, 150);
    }

    public function deleteSite(array $payload): array
    {
        return $this->request('POST', '/v1/sites/delete', $payload, 150);
    }

    public function issueCert(string $domain, array $aliases = [], ?string $certName = null): array
    {
        $payload = [
            'domain' => $domain,
            'aliases' => array_values($aliases),
        ];
        if ($certName !== null && $certName !== '') {
            $payload['cert_name'] = $certName;
        }

        return $this->request('POST', '/v1/certs/issue', $payload, 200);
    }

    // ---------- M1: DNS ----------

    public function applyZone(string $domain, array $records, array $nameservers = []): array
    {
        return $this->request('POST', '/v1/dns/apply', [
            'domain' => $domain,
            'records' => array_values($records),
            'nameservers' => array_values($nameservers),
        ], 60);
    }

    public function deleteZone(string $domain): array
    {
        return $this->request('POST', '/v1/dns/delete', ['domain' => $domain], 60);
    }

    // ---------- M1: databases ----------

    public function dbApply(string $name, string $user, string $password): array
    {
        return $this->request('POST', '/v1/db/apply', [
            'name' => $name,
            'user' => $user,
            'password' => $password,
        ], 60);
    }

    public function dbPassword(string $user, string $password): array
    {
        return $this->request('POST', '/v1/db/password', [
            'user' => $user,
            'password' => $password,
        ], 30);
    }

    public function dbDelete(string $name, string $user): array
    {
        return $this->request('POST', '/v1/db/delete', [
            'name' => $name,
            'user' => $user,
        ], 60);
    }

    // ---------- M2: mail ----------

    public function applyMailDomain(string $domain): array
    {
        return $this->request('POST', '/v1/mail/domain/apply', ['domain' => $domain], 90);
    }

    public function deleteMailDomain(string $domain): array
    {
        return $this->request('POST', '/v1/mail/domain/delete', ['domain' => $domain], 90);
    }

    public function applyMailSieve(string $email, string $script): array
    {
        return $this->request('POST', '/v1/mail/sieve/apply', ['email' => $email, 'script' => $script], 30);
    }

    public function deleteMailbox(string $email): array
    {
        return $this->request('POST', '/v1/mail/mailbox/delete', ['email' => $email], 30);
    }

    public function mailStatus(): array
    {
        return $this->request('GET', '/v1/mail/status', [], 15);
    }

    public function chownPmaSession(string $sessionId): array
    {
        return $this->request('POST', '/v1/pma/session-owner', ['id' => $sessionId], 15);
    }

    // ---------- M3: operations ----------

    public function backupRun(): array
    {
        return $this->request('POST', '/v1/backup/run', [], 3600);
    }

    public function backupList(): array
    {
        return $this->request('GET', '/v1/backup/list', [], 20);
    }

    public function backupDelete(string $id): array
    {
        return $this->request('POST', '/v1/backup/delete', ['id' => $id], 60);
    }

    public function backupRestore(string $id, array $parts): array
    {
        return $this->request('POST', '/v1/backup/restore', ['id' => $id, 'parts' => array_values($parts)], 3600);
    }

    public function firewallList(): array
    {
        return $this->request('GET', '/v1/firewall', [], 20);
    }

    public function firewallAdd(string $action, string $port, string $proto, string $from = ''): array
    {
        return $this->request('POST', '/v1/firewall/add', [
            'action' => $action, 'port' => $port, 'proto' => $proto, 'from' => $from,
        ], 40);
    }

    public function firewallUpdate(int $number, string $action, string $port, string $proto, string $from = ''): array
    {
        return $this->request('POST', '/v1/firewall/update', [
            'number' => $number, 'action' => $action, 'port' => $port, 'proto' => $proto, 'from' => $from,
        ], 60);
    }

    public function firewallDelete(int $number): array
    {
        return $this->request('POST', '/v1/firewall/delete', ['number' => $number], 40);
    }

    public function systemCheck(): array
    {
        return $this->request('GET', '/v1/system/check', [], 120);
    }

    // ---------- M5: updates ----------

    public function systemJob(): array
    {
        return $this->request('GET', '/v1/system/job', [], 15);
    }

    public function systemUpdatesStart(): array
    {
        return $this->request('POST', '/v1/system/updates/apply', [], 30);
    }

    public function systemReboot(): array
    {
        return $this->request('POST', '/v1/system/reboot', [], 20);
    }

    public function phpMyAdminInfo(): array
    {
        return $this->request('GET', '/v1/system/phpmyadmin', [], 40);
    }

    public function phpMyAdminInfoCached(int $ttl = 600): array
    {
        return $this->phpMyAdminInfo();
    }

    public function phpMyAdminUpdateStart(): array
    {
        return $this->request('POST', '/v1/system/phpmyadmin/update', [], 30);
    }

    public function roundcubeInfo(): array
    {
        return $this->request('GET', '/v1/system/roundcube', [], 40);
    }

    public function roundcubeInfoCached(int $ttl = 600): array
    {
        return $this->roundcubeInfo();
    }

    public function roundcubeUpdateStart(): array
    {
        return $this->request('POST', '/v1/system/roundcube/update', [], 30);
    }

    public function panelInfo(): array
    {
        return $this->request('GET', '/v1/system/panel', [], 40);
    }

    public function panelInfoCached(int $ttl = 60): array
    {
        return $this->panelInfo();
    }

    public function refreshPanelInfo(): array
    {
        return $this->request('GET', '/v1/system/panel?refresh=1', [], 40);
    }

    public function panelUpdateStart(): array
    {
        return $this->request('POST', '/v1/system/panel/update', [], 30);
    }

    public function laravelInfo(string $major): array
    {
        return $this->request('GET', '/v1/system/laravel?major='.rawurlencode($major), [], 20);
    }

    public function goInfo(): array
    {
        return $this->request('GET', '/v1/system/go', [], 30);
    }

    // ---------- M6: automatic maintenance ----------

    public function systemMaintenance(): array
    {
        return $this->request('GET', '/v1/system/maintenance', [], 30);
    }

    public function systemMaintenanceConfig(array $config): array
    {
        return $this->request('POST', '/v1/system/maintenance/config', $config, 30);
    }

    public function systemMaintenanceStart(): array
    {
        return $this->request('POST', '/v1/system/maintenance/run', [], 30);
    }

    public function systemMaintenanceTestEmail(): array
    {
        return $this->request('POST', '/v1/system/maintenance/test-email', [], 40);
    }

    public function logs(string $name, int $lines = 200): array
    {
        return $this->request('GET', '/v1/logs?name='.rawurlencode($name).'&lines='.$lines, [], 30);
    }

    // ---------- Temporary support access ----------

    public function supportStatus(): array
    {
        return $this->request('GET', '/v1/support/status', [], 15);
    }

    public function supportStart(string $mode, int $durationHours): array
    {
        return $this->request('POST', '/v1/support/start', [
            'mode' => $mode,
            'duration_hours' => $durationHours,
        ], 60);
    }

    public function supportStop(): array
    {
        return $this->request('POST', '/v1/support/stop', [], 60);
    }

    public function dumpDatabase(string $name): string
    {
        $body = $this->databaseDumpStream($name);
        try {
            return $body->getContents();
        } finally {
            $body->close();
        }
    }

    public function databaseDumpStream(string $name): \Psr\Http\Message\StreamInterface
    {
        try {
            $response = Http::withToken($this->token)
                ->acceptJson()
                ->timeout(180)
                ->withOptions([
                    'stream' => true,
                    'curl' => [CURLOPT_UNIX_SOCKET_PATH => $this->socket],
                ])
                ->post('http://localhost/v1/db/dump', ['name' => $name]);
        } catch (ConnectionException $e) {
            throw new AgentException('A DokyPanel agent nem érhető el.', 0, $e);
        }
        if (! $response->successful()) {
            $message = $response->json('error') ?? ('HTTP '.$response->status());

            throw new AgentException((string) $message);
        }

        return $response->toPsrResponse()->getBody();
    }
}
