<?php

namespace App\Http\Controllers;

use App\Services\AgentClient;
use App\Services\AgentException;
use App\Services\AuditLogger;
use App\Services\JobLogger;
use App\Support\Format;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

class MaintenanceController extends Controller
{
    public function status(): Response
    {
        return response()->noContent();
    }

    public function index(AgentClient $agent): View
    {
        $maint = null;
        $error = null;
        $job = null;
        $check = null;

        try {
            // A feladat állapotát először kérdezzük le, hogy a lehető legfrissebb legyen.
            $job = $agent->systemJob()['job'] ?? null;
            if (is_array($job) && empty($job['running']) && ! empty($job['finished'])) {
                $finishedAt = strtotime((string) $job['finished']);
                if ($finishedAt !== false && $finishedAt < now()->timestamp - 1800) {
                    $job = null;
                } else {
                    JobLogger::finished($job);
                }
            }
            $maint = $agent->systemMaintenance();
            try {
                $check = $agent->systemCheck();
            } catch (AgentException $e) {
                $check = null;
            }
        } catch (AgentException $e) {
            $error = $e->getMessage();
        }

        $config = is_array($maint['config'] ?? null) ? $maint['config'] : [
            'enabled' => true, 'time' => '03:30', 'phpmyadmin_auto' => true, 'roundcube_auto' => true,
            'notify_email' => '', 'notify_mode' => 'changes',
        ];
        $nextRun = ! empty($config['enabled']) ? Format::nextDaily((string) ($config['time'] ?? '')) : null;

        return view('maintenance.index', [
            'maint' => $maint,
            'config' => $config,
            'history' => is_array($maint['history'] ?? null) ? $maint['history'] : [],
            'last' => is_array($maint['last'] ?? null) ? $maint['last'] : null,
            'timer' => $maint['timer'] ?? null,
            'nextRun' => $nextRun,
            'job' => is_array($job) ? $job : null,
            'updates' => $check['updates'] ?? null,
            'agentError' => $error,
        ]);
    }

    public function save(Request $request, AgentClient $agent): RedirectResponse
    {
        $data = $request->validate([
            'time' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'notify_email' => ['nullable', 'email', 'max:190'],
            'notify_mode' => ['required', 'in:changes,always'],
        ], [
            'time.regex' => 'Az időpontot ÓÓ:PP formátumban add meg (pl. 03:30).',
            'notify_email.email' => 'Az értesítési e-mail cím érvénytelen.',
        ], [
            'time' => 'időpont',
            'notify_email' => 'értesítési e-mail cím',
            'notify_mode' => 'értesítési mód',
        ]);

        $payload = [
            'enabled' => $request->boolean('enabled'),
            'time' => $data['time'],
            'phpmyadmin_auto' => $request->boolean('phpmyadmin_auto'),
            'roundcube_auto' => $request->boolean('roundcube_auto'),
            'notify_email' => (string) ($data['notify_email'] ?? ''),
            'notify_mode' => $data['notify_mode'],
        ];

        try {
            $res = $agent->systemMaintenanceConfig($payload);
        } catch (AgentException $e) {
            AuditLogger::log('system.maintenance.config', 'Hiba', $e->getMessage());

            return back()->withInput()->with('error', 'A beállítások mentése sikertelen: '.$e->getMessage());
        }

        AuditLogger::log('system.maintenance.config', 'Mentve', sprintf(
            'automatikus=%s, időpont=%s, phpMyAdmin auto=%s, Roundcube auto=%s, értesítés=%s (%s)',
            $payload['enabled'] ? 'be' : 'ki',
            $payload['time'],
            $payload['phpmyadmin_auto'] ? 'be' : 'ki',
            $payload['roundcube_auto'] ? 'be' : 'ki',
            $payload['notify_mode'],
            $payload['notify_email'] !== '' ? $payload['notify_email'] : 'nincs cím'
        ));

        $message = 'A karbantartási beállítások mentve.';
        if (isset($res['timer_ok']) && $res['timer_ok'] === false) {
            return redirect()->route('maintenance.index')
                ->with('warning', $message.' A timer frissítése azonban nem sikerült: '.($res['timer_error'] ?? 'ismeretlen hiba'));
        }

        return redirect()->route('maintenance.index')->with('success',
            $message.($payload['enabled'] ? ' Az automatikus karbantartás be van kapcsolva, következő időpont: '.$payload['time'].'.' : ' Az automatikus karbantartás ki van kapcsolva.'));
    }

    public function runNow(AgentClient $agent): RedirectResponse
    {
        try {
            $agent->systemMaintenanceStart();
        } catch (AgentException $e) {
            AuditLogger::log('system.maintenance.run', 'Megszakítva', $e->getMessage());

            return back()->with('error', 'A karbantartás nem indult el: '.$e->getMessage());
        }

        AgentClient::forgetAgentCaches();
        AuditLogger::log('system.maintenance.run', 'Elindítva', 'Kézi indítás a Karbantartás oldalról.');

        return redirect()->route('maintenance.index')->with('success',
            'A karbantartás elindult (mentés → csomagfrissítés → phpMyAdmin → Roundcube → ellenőrzés). Az oldal automatikusan frissül, amikor elkészült.');
    }

    public function testEmail(AgentClient $agent): RedirectResponse
    {
        try {
            $res = $agent->systemMaintenanceTestEmail();
        } catch (AgentException $e) {
            return back()->with('error', 'A teszt e-mail nem küldhető el: '.$e->getMessage());
        }

        if (! empty($res['ok'])) {
            return back()->with('success',
                'A teszt e-mail elküldve a következő címre: '.($res['to'] ?? '?').'. Nézd meg a postaládát (és a spam mappát is).');
        }

        $error = (string) ($res['error'] ?? 'ismeretlen hiba');
        if ($error === 'nincs beállítva értesítési e-mail cím') {
            $error .= '. Előbb mentsd el az értesítési e-mail címet';
        }

        return back()->with('error', 'A teszt e-mail nem küldhető el: '.$error.'.');
    }
}
