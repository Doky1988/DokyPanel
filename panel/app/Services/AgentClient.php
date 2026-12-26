<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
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

    public function health(): array
    {
        return $this->request('GET', '/v1/health');
    }

    public function status(): array
    {
        return $this->request('GET', '/v1/status', [], 15);
    }

    public function services(): array
    {
        return $this->request('GET', '/v1/services');
    }

    public function serviceAction(string $name, string $action): array
    {
        return $this->request('POST', '/v1/services/'.rawurlencode($name).'/'.rawurlencode($action), [], 180);
    }

    public function certs(): array
    {
        return $this->request('GET', '/v1/certs');
    }

    private function request(string $method, string $path, array $data = [], int $timeout = 20): array
    {
        try {
            $pending = Http::withToken($this->token)
                ->acceptJson()
                ->timeout($timeout)
                ->withOptions([
                    'curl' => [CURLOPT_UNIX_SOCKET_PATH => $this->socket],
                ]);

            $response = $method === 'GET'
                ? $pending->get('http://localhost'.$path)
                : $pending->post('http://localhost'.$path, $data);
        } catch (ConnectionException $e) {
            throw new AgentException('A DokyPanel agent nem érhető el.', 0, $e);
        }

        if (! $response->successful()) {
            $message = $response->json('error') ?? ('HTTP '.$response->status());

            throw new AgentException('Agent hiba: '.$message);
        }

        return $response->json() ?? [];
    }
}
