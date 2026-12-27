<?php

namespace App\Http\Controllers;

use App\Services\AgentClient;
use App\Services\AgentException;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ServiceController extends Controller
{
    private const ACTIONS = ['start', 'stop', 'restart', 'reload'];

    public function index(AgentClient $agent): View
    {
        $services = [];
        $error = null;
        try {
            $services = $agent->services(true)['services'] ?? [];
        } catch (AgentException $e) {
            $error = $e->getMessage();
        }

        return view('services.index', [
            'services' => $services,
            'agentError' => $error,
        ]);
    }

    public function action(Request $request, AgentClient $agent, string $name, string $action): RedirectResponse
    {
        if (! in_array($action, self::ACTIONS, true)) {
            return back()->with('error', 'Nem támogatott művelet.');
        }

        try {
            $result = $agent->serviceAction($name, $action);
        } catch (AgentException $e) {
            AuditLogger::log('service.'.$action, $name, 'Hiba: '.$e->getMessage());

            return back()->with('error', $e->getMessage());
        }

        AgentClient::forgetStatusCache();

        if (! empty($result['ok'])) {
            AuditLogger::log('service.'.$action, $name, 'A szolgáltatás állapota: '.($result['state']['state'] ?? '?'));

            return back()->with('success', "A(z) {$name} szolgáltatáson a(z) {$action} művelet sikeresen lefutott.");
        }

        $message = $result['error'] ?? 'A művelet nem sikerült.';
        AuditLogger::log('service.'.$action, $name, 'Hiba: '.$message.($result['output'] ?? '' ? ' | '.mb_substr((string) $result['output'], 0, 500) : ''));

        return back()->with('error', $message);
    }
}
