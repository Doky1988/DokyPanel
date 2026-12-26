<?php

namespace App\Http\Controllers;

use App\Services\AgentClient;
use App\Services\AgentException;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;

class SystemController extends Controller
{
    public function index(AgentClient $agent): View
    {
        $data = [];
        $error = null;
        $job = null;
        $pma = null;
        $pmaError = null;

        try {
            // A feladat állapotát először kérdezzük le, hogy a lehető legfrissebb legyen.
            $job = $agent->systemJob()['job'] ?? null;
            if (is_array($job) && empty($job['running']) && ! empty($job['finished'])) {
                $finishedAt = strtotime((string) $job['finished']);
                if ($finishedAt !== false && $finishedAt < now()->timestamp - 1800) {
                    // A régi lezárt feladat eredményét már nem jelenítjük meg újra és újra.
                    $job = null;
                } else {
                    $this->logJobFinished($job);
                }
            }
            $data['check'] = $agent->systemCheck();
            $data['status'] = $agent->status();
            $data['certs'] = $agent->certs()['certs'] ?? [];
            $data['queue'] = (int) ($agent->mailStatus()['queue'] ?? 0);
        } catch (AgentException $e) {
            $error = $e->getMessage();
        }

        if ($error === null) {
            try {
                $pma = $agent->phpMyAdminInfo();
            } catch (AgentException $e) {
                $pmaError = $e->getMessage();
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
                $this->logJobFinished($job);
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

        AuditLogger::log('system.phpmyadmin.update', 'Elindítva', $target !== '' ? 'Célverzió: '.$target : '');

        return redirect()->route('system.index')->with('success',
            'A phpMyAdmin frissítése elindult. Az eredmény a Frissítések kártyán jelenik meg, az oldal automatikusan frissül.');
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
     * Writes the audit log entry of a finished maintenance job exactly once.
     */
    private function logJobFinished(array $job): void
    {
        $id = (string) ($job['id'] ?? '');
        if ($id === '') {
            return;
        }
        if (! Cache::add('update_job_logged_'.$id, true, 86400)) {
            return;
        }

        $kind = (string) ($job['kind'] ?? '');
        $ok = ! empty($job['ok']);
        $details = is_array($job['details'] ?? null) ? $job['details'] : [];

        if ($kind === 'phpmyadmin') {
            if ($ok) {
                AuditLogger::log('system.phpmyadmin.update', 'Kész', sprintf(
                    'phpMyAdmin %s → %s (mentés: %s)',
                    (string) ($details['previous'] ?? '?'),
                    (string) ($details['installed'] ?? '?'),
                    basename((string) ($details['backup'] ?? '-'))
                ));
            } else {
                AuditLogger::log('system.phpmyadmin.update', 'Hiba', mb_substr((string) ($job['error'] ?? 'ismeretlen hiba'), 0, 500));
            }

            return;
        }

        $backup = Cache::get('update_job_backup_'.$id);
        $prefix = is_string($backup) && $backup !== '' ? 'Biztonsági mentés: '.$backup.' · ' : '';

        if ($ok) {
            $health = is_array($details['health'] ?? null) ? $details['health'] : [];
            $healthy = ! empty($health['ok']);
            $problems = implode('; ', array_map('strval', (array) ($health['problems'] ?? [])));
            $line = $prefix.sprintf(
                '%d csomag frissítve, %d új csomag; ellenőrzés: %s',
                (int) ($details['upgraded_count'] ?? 0),
                (int) ($details['added_count'] ?? 0),
                $healthy ? 'rendben' : 'probléma: '.$problems
            );
            AuditLogger::log('system.updates.apply', 'Kész', mb_substr($line, 0, 1000));
        } else {
            AuditLogger::log('system.updates.apply', 'Hiba', mb_substr($prefix.(string) ($job['error'] ?? 'ismeretlen hiba'), 0, 1000));
        }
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
