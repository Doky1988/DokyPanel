<?php

namespace App\Http\Controllers;

use App\Services\AgentClient;
use App\Services\AgentException;
use App\Services\AuditLogger;
use App\Services\JobLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;
use App\Support\Format;

class SystemController extends Controller
{
    public function index(AgentClient $agent): View
    {
        $data = [];
        $error = null;
        $job = null;
        $pma = null;
        $pmaError = null;
        $rc = null;
        $rcError = null;
        $panel = null;
        $panelError = null;
        $go = null;
        $goError = null;

        try {
            // A feladat állapotát először kérdezzük le, hogy a lehető legfrissebb legyen.
            $job = $agent->systemJob()['job'] ?? null;
            if (is_array($job) && empty($job['running']) && ! empty($job['finished'])) {
                $finishedAt = strtotime((string) $job['finished']);
                if ($finishedAt !== false && $finishedAt < now()->timestamp - 300) {
                    // A régi lezárt feladat eredményét már nem jelenítjük meg újra és újra.
                    $job = null;
                } else {
                    JobLogger::finished($job);
                }
            }
            if (is_array($job) && ($job['kind'] ?? '') === 'maintenance') {
                // A karbantartási futás eredményét a Karbantartás oldal és az előzmények mutatják.
                $job = null;
            }
            $data['check'] = $agent->systemCheck();
            $data['status'] = $agent->statusCached();
            $data['certs'] = $agent->certs()['certs'] ?? [];
            $data['queue'] = (int) ($agent->mailStatus()['queue'] ?? 0);
        } catch (AgentException $e) {
            $error = $e->getMessage();
        }

        $maint = null;
        if ($error === null) {
            try {
                $maint = $agent->systemMaintenance();
            } catch (AgentException $e) {
                $maint = null;
            }
        }
        $maintCfg = is_array($maint['config'] ?? null) ? $maint['config'] : null;
        $nextMaintRun = null;
        if ($maintCfg && ! empty($maintCfg['enabled'])) {
            $nextMaintRun = Format::nextDaily((string) ($maintCfg['time'] ?? ''));
        }

        if ($error === null) {
            try {
                $pma = $agent->phpMyAdminInfo();
            } catch (AgentException $e) {
                $pmaError = $e->getMessage();
            }
            try {
                $rc = $agent->roundcubeInfo();
            } catch (AgentException $e) {
                $rcError = $e->getMessage();
            }
            try {
                $panel = $agent->panelInfo();
            } catch (AgentException $e) {
                $panelError = $e->getMessage();
            }
            try {
                $go = $agent->goInfo();
            } catch (AgentException $e) {
                $goError = $e->getMessage();
            }
        }

        $enabled = $data['status']['services'] ?? [];
        $failing = array_values(array_filter($enabled, fn ($s) => empty($s['active'])));

        return view('system.index', [
            'check' => $data['check'] ?? null,
            'status' => $data['status'] ?? null,
            'certs' => $data['certs'] ?? [],
            'queue' => $data['queue'] ?? null,
            'failing' => $failing,
            'agentError' => $error,
            'job' => is_array($job) ? $job : null,
            'pma' => is_array($pma) ? $pma : null,
            'pmaError' => $pmaError,
            'rc' => is_array($rc) ? $rc : null,
            'rcError' => $rcError,
            'panel' => is_array($panel) ? $panel : null,
            'panelError' => $panelError,
            'go' => is_array($go) ? $go : null,
            'goError' => $goError,
            'maint' => $maint,
            'nextMaintRun' => $nextMaintRun,
            'twoFactorEnabled' => (bool) auth()->user()?->hasTwoFactor(),
        ]);
    }

    /**
     * Package updates: automatic safety backup first, then a background job on the
     * agent (apt-get update + upgrade). The page polls the job status.
     */
    public function applyUpdates(AgentClient $agent): RedirectResponse
    {
        try {
            $backup = $agent->backupRun();
        } catch (AgentException $e) {
            AuditLogger::log('system.updates.apply', 'Megszakítva', 'A frissítés előtti biztonsági mentés sikertelen: '.$e->getMessage());

            return back()->with('error', 'A frissítés előtti biztonsági mentés nem sikerült, ezért a frissítés nem indult el: '.$e->getMessage());
        }

        $backupId = (string) ($backup['backup']['id'] ?? '?');

        try {
            $res = $agent->systemUpdatesStart();
        } catch (AgentException $e) {
            AuditLogger::log('system.updates.apply', 'Megszakítva', 'Biztonsági mentés: '.$backupId.' · '.$e->getMessage());

            return back()->with('error', 'A frissítés nem indult el: '.$e->getMessage());
        }

        $jobId = (string) ($res['job']['id'] ?? '');
        if ($jobId !== '') {
            Cache::put('update_job_backup_'.$jobId, $backupId, 86400);
        }
        AgentClient::forgetAgentCaches();
        AuditLogger::log('system.updates.apply', 'Elindítva', 'Biztonsági mentés: '.$backupId);

        return redirect()->route('system.index')->with('success',
            'A frissítés elindult. Előtte biztonsági mentés készült: '.$backupId.'. Az eredmény a Frissítések kártyán jelenik meg, az oldal automatikusan frissül.');
    }

    /**
     * JSON status of the current/last agent maintenance job (polled by the page).
     */
    public function updatesStatus(AgentClient $agent): JsonResponse
    {
        try {
            $res = $agent->systemJob();
        } catch (AgentException $e) {
            return response()->json(['job' => null, 'error' => $e->getMessage()]);
        }

        $job = $res['job'] ?? null;
        $elapsed = 0;
        if (is_array($job)) {
            if (! empty($job['running']) && ! empty($job['started'])) {
                $elapsed = max(0, now()->timestamp - (int) strtotime((string) $job['started']));
            }
            if (empty($job['running']) && ! empty($job['finished'])) {
                JobLogger::finished($job);
            }
        }

        return response()->json(['job' => $job, 'elapsed' => $elapsed]);
    }

    public function phpMyAdminUpdate(AgentClient $agent): RedirectResponse
    {
        $target = '';
        try {
            $target = (string) ($agent->phpMyAdminInfo()['latest'] ?? '');
        } catch (AgentException $e) {
            // az indítás hívása adja majd a pontos hibát
        }

        try {
            $agent->phpMyAdminUpdateStart();
        } catch (AgentException $e) {
            AuditLogger::log('system.phpmyadmin.update', 'Megszakítva', $e->getMessage());

            return back()->with('error', 'A phpMyAdmin frissítése nem indult el: '.$e->getMessage());
        }

        AgentClient::forgetAgentCaches();
        AuditLogger::log('system.phpmyadmin.update', 'Elindítva', $target !== '' ? 'Célverzió: '.$target : '');

        return redirect()->route('system.index')->with('success',
            'A phpMyAdmin frissítése elindult. Az eredmény a Frissítések kártyán jelenik meg, az oldal automatikusan frissül.');
    }

    public function roundcubeUpdate(AgentClient $agent): RedirectResponse
    {
        $target = '';
        try {
            $target = (string) ($agent->roundcubeInfo()['latest'] ?? '');
        } catch (AgentException $e) {
            // az indítás hívása adja majd a pontos hibát
        }

        try {
            $agent->roundcubeUpdateStart();
        } catch (AgentException $e) {
            AuditLogger::log('system.roundcube.update', 'Megszakítva', $e->getMessage());

            return back()->with('error', 'A Roundcube frissítése nem indult el: '.$e->getMessage());
        }

        AgentClient::forgetAgentCaches();
        AuditLogger::log('system.roundcube.update', 'Elindítva', $target !== '' ? 'Célverzió: '.$target : '');

        return redirect()->route('system.index')->with('success',
            'A Roundcube frissítése elindult. Az eredmény a Frissítések kártyán jelenik meg, az oldal automatikusan frissül.');
    }

    public function checkPanelUpdates(Request $request, AgentClient $agent): RedirectResponse|JsonResponse
    {
        $wantsJson = $request->expectsJson();
        $cardHtml = fn (array $info): string => view('system.partials.panel-update-card', [
            'panel' => $info,
            'panelError' => null,
        ])->render();

        try {
            $info = $agent->refreshPanelInfo();
        } catch (AgentException $e) {
            AuditLogger::log('system.update_check', 'Hiba', $e->getMessage());
            $message = 'A frissítések keresése sikertelen: '.$e->getMessage();

            if ($wantsJson) {
                return response()->json(['ok' => false, 'level' => 'error', 'message' => $message]);
            }

            return back()->with('error', $message);
        }

        if (empty($info['reachable'])) {
            $error = (string) ($info['error'] ?? 'a kiadáslista nem érhető el');
            AuditLogger::log('system.update_check', 'Hiba', $error);
            $message = 'A frissítések keresése nem sikerült: '.$error;

            if ($wantsJson) {
                return response()->json([
                    'ok' => false,
                    'level' => 'warning',
                    'message' => $message,
                    'update_available' => false,
                    'latest' => (string) ($info['latest'] ?? ''),
                    'installed' => (string) ($info['installed'] ?? config('dokypanel.version')),
                    'card_html' => $cardHtml($info),
                ]);
            }

            return back()->with('warning', $message);
        }

        $latest = (string) ($info['latest'] ?? '');
        $installed = (string) ($info['installed'] ?? config('dokypanel.version'));
        $updateAvailable = ! empty($info['update_available']);
        if ($updateAvailable) {
            AuditLogger::log('system.update_check', 'Új verzió', 'v'.$latest);
            // A kártya állapotjelvénye és a frissítés gomb már jelzi az új verziót,
            // ezért AJAX válaszban nem ismételjük meg még egyszer szövegesen.
            $message = '';
            $flash = 'A frissítéskeresés kész.';
        } else {
            AuditLogger::log('system.update_check', 'Naprakész', 'v'.$installed);
            $message = 'A keresés kész – nincs új kiadás.';
            $flash = $message;
        }

        if ($wantsJson) {
            return response()->json([
                'ok' => true,
                'level' => 'success',
                'message' => $message,
                'update_available' => $updateAvailable,
                'latest' => $latest,
                'installed' => $installed,
                'card_html' => $cardHtml($info),
            ]);
        }

        return back()->with('success', $flash);
    }

    public function panelUpdate(AgentClient $agent): RedirectResponse
    {
        $target = '';
        try {
            $target = (string) ($agent->panelInfo()['latest'] ?? '');
        } catch (AgentException $e) {
            // az indítás hívása adja majd a pontos hibát
        }

        try {
            $agent->panelUpdateStart();
        } catch (AgentException $e) {
            AuditLogger::log('system.panel.update', 'Megszakítva', $e->getMessage());

            return back()->with('error', 'A panel frissítése nem indult el: '.$e->getMessage());
        }

        AgentClient::forgetAgentCaches();
        AuditLogger::log('system.panel.update', 'Elindítva', $target !== '' ? 'Célverzió: v'.$target : '');

        return redirect()->route('system.index')->with('success',
            'A DokyPanel frissítése elindult. Az oldal automatikusan frissül, amikor elkészült.');
    }

    /**
     * Explicit, user-initiated reboot only. The agent never reboots on its own.
     */
    public function reboot(AgentClient $agent): RedirectResponse
    {
        try {
            $agent->systemReboot();
        } catch (AgentException $e) {
            AuditLogger::log('system.reboot', 'Hiba', $e->getMessage());

            return back()->with('error', 'Az újraindítás nem indult el: '.$e->getMessage());
        }

        AuditLogger::log('system.reboot', 'Elindítva', 'A szerver újraindul a panelről indítva.');

        return redirect()->route('system.index')->with('success', 'A szerver újraindul… Az oldal néhány percig nem lesz elérhető.');
    }

    /**
     * Human readable "last backup" age in hours (null when unknown).
     */
    public static function backupAgeHours(?string $iso): ?float
    {
        if (! $iso) {
            return null;
        }
        try {
            return Carbon::parse($iso)->diffInMinutes(now()) / 60;
        } catch (\Throwable $e) {
            return null;
        }
    }
}
