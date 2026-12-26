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

    public function status(): array
    {
        return [
            'host' => ['hostname' => 'server.example.com', 'public_ipv4' => '203.0.113.10'],
            'services' => [
                ['name' => 'apache2', 'label' => 'Apache', 'role' => 'Webkiszolgáló', 'active' => true],
            ],
        ];
    }

    public function certs(): array
    {
        return ['certs' => $this->certList];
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

    public function issueCert(string $domain, array $aliases = []): array
    {
        $this->calls[] = ['issueCert', $domain, $aliases];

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

    public function deleteMailbox(string $email): array
    {
        $this->calls[] = ['deleteMailbox', $email];

        return ['ok' => true];
    }

    public function mailStatus(): array
    {
        return ['ok' => true, 'queue' => 0];
    }

    public function dumpDatabase(string $name): string
    {
        $this->calls[] = ['dumpDatabase', $name];

        return "-- DokyPanel dump of {$name}\nCREATE TABLE t (id INT);\n";
    }
}
