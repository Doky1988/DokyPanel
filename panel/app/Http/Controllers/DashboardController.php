<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Database;
use App\Models\MailDomain;
use App\Models\MailMailbox;
use App\Models\MetricSample;
use App\Models\Site;
use App\Services\AgentClient;
use App\Services\AgentException;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function index(AgentClient $agent): View
    {
        $status = null;
        $certs = [];
        $agentError = null;

        try {
            $status = $agent->statusCached();
            $certs = $agent->certs()['certs'] ?? [];
        } catch (AgentException $e) {
            $agentError = $e->getMessage();
        }

        $activeServices = 0;
        $totalServices = 0;
        if ($status) {
            $services = $status['services'] ?? [];
            $totalServices = count($services);
            $activeServices = count(array_filter($services, fn ($s) => ! empty($s['active'])));
        }

        $appInfo = [];
        $goInfo = [];
        $pmaUpdate = false;
        $rcUpdate = false;
        $panelUpdate = false;
        if ($agentError === null) {
            try {
                $appInfo = $agent->appInfoCached()['info'] ?? [];
            } catch (AgentException $e) {
                $appInfo = [];
            }
            try {
                $pmaUpdate = ! empty($agent->phpMyAdminInfoCached()['can_update']);
            } catch (AgentException $e) {
                $pmaUpdate = false;
            }
            try {
                $rcUpdate = ! empty($agent->roundcubeInfoCached()['can_update']);
            } catch (AgentException $e) {
                $rcUpdate = false;
            }
            try {
                $panelUpdate = ! empty($agent->panelInfoCached()['update_available']);
            } catch (AgentException $e) {
                $panelUpdate = false;
            }
            try {
                $goInfo = $agent->goInfo();
            } catch (AgentException $e) {
                $goInfo = [];
            }
        }
        $appRows = $this->buildAppRows(
            is_array($appInfo) ? $appInfo : [],
            $pmaUpdate,
            $rcUpdate,
            $panelUpdate,
            is_array($goInfo) ? $goInfo : []
        );

        $activities = AuditLog::with('user')->latest('id')->limit(5)->get();
        $chart = $this->buildTrafficChart();
        $expiring = collect($certs)->sortBy('days_left')->take(3)->values();

        return view('dashboard', [
            'status' => $status,
            'agentError' => $agentError,
            'activeServices' => $activeServices,
            'totalServices' => $totalServices,
            'activities' => $activities,
            'chart' => $chart,
            'certs' => $expiring,
            'appRows' => $appRows,
            'mariadbVersion' => trim((string) ($appInfo['mariadb'] ?? '')),
            'kpi' => [
                'sites' => Site::count(),
                'sites_active' => Site::where('enabled', true)->count(),
                'mailboxes' => MailMailbox::count(),
                'mail_domains' => MailDomain::count(),
                'databases' => Database::count(),
                'certs' => count($certs),
            ],
        ]);
    }

    /**
     * Sorok a dashboard „Alkalmazások” kártyájához az agent által jelentett
     * telepített verziókból.
     *
     * @param  array<string, mixed>  $info
     * @param  array<string, mixed>  $goInfo
     * @return list<array{icon: string, role: string, value: string, update?: bool, stale?: bool}>
     */
    private function buildAppRows(
        array $info,
        bool $pmaUpdate = false,
        bool $rcUpdate = false,
        bool $panelUpdate = false,
        array $goInfo = []
    ): array {
        if ($info === []) {
            return [];
        }

        $v = fn (string $key): string => trim((string) ($info[$key] ?? ''));
        $goVersion = trim((string) ($goInfo['installed'] ?? $v('go')));
        $goOutdated = ! empty($goInfo['outdated']);
        $line = function (string $name, string $key) use ($v): string {
            $ver = $v($key);

            return $ver !== '' ? $name.' '.$ver : '';
        };
        $arch = match ($v('arch')) {
            'amd64', 'x86_64' => '64-bit',
            'arm64', 'aarch64' => '64-bit ARM',
            default => $v('arch'),
        };
        // A kártyán rövid felirat szerepel: Debian 13 · 64-bit
        $osName = trim((string) preg_replace('/\s*\([^)]*\)/', '', $v('os')));
        $osName = trim((string) preg_replace('/^Debian GNU\/Linux\s*/', 'Debian ', $osName));
        $os = trim($osName.($arch !== '' ? ' · '.$arch : ''));
        $phpVer = $v('default_php');
        if ($phpVer === '') {
            // Régebbi agent válasza esetén az első PHP-verziót mutatjuk.
            foreach ((array) ($info['php'] ?? []) as $ver) {
                $ver = trim((string) $ver);
                if ($ver !== '') {
                    $phpVer = $ver;
                    break;
                }
            }
        }
        $phpValue = $phpVer !== '' ? 'PHP '.$phpVer : '';

        // A sorrend a KeyHelp-példa felépítését követi (OS, panel, kernel, webszerver, ...),
        // a nálunk nem létező restic/rclone kimarad, a Certbot a curl után kerül.
        $rows = [
            ['icon' => 'i-server', 'role' => 'Operációs rendszer', 'value' => $os],
            ['icon' => 'i-gear', 'role' => 'Panel', 'value' => 'DokyPanel '.config('dokypanel.version'), 'update' => $panelUpdate],
            ['icon' => 'i-terminal', 'role' => 'Agent (Go)', 'value' => $goVersion !== '' ? 'Go '.$goVersion : '', 'stale' => $goOutdated],
            ['icon' => 'i-cpu', 'role' => 'Mag (Kernel)', 'value' => $v('kernel')],
            ['icon' => 'i-globe', 'role' => 'Webszerver', 'value' => $line('Apache', 'apache')],
            ['icon' => 'i-dns', 'role' => 'DNS-kiszolgáló', 'value' => $line('BIND', 'bind')],
            ['icon' => 'i-terminal', 'role' => 'PHP', 'value' => $phpValue],
            ['icon' => 'i-database', 'role' => 'Adatbázis-kiszolgáló', 'value' => $line('MariaDB', 'mariadb')],
            ['icon' => 'i-folder', 'role' => 'FTP-kiszolgáló', 'value' => $line('ProFTPD', 'proftpd')],
            ['icon' => 'i-mail', 'role' => 'Levéltovábbító ügynök (MTA)', 'value' => $line('Postfix', 'postfix')],
            ['icon' => 'i-archive', 'role' => 'Levélkézbesítési ügynök (MDA)', 'value' => $line('Dovecot', 'dovecot')],
            ['icon' => 'i-shield', 'role' => 'E-mail biztonsági platform', 'value' => $line('Rspamd', 'rspamd')],
            ['icon' => 'i-shield-check', 'role' => 'Víruskereső', 'value' => $line('ClamAV', 'clamav')],
            ['icon' => 'i-database', 'role' => 'Adatbázis-adminisztráció', 'value' => $line('phpMyAdmin', 'phpmyadmin'), 'update' => $pmaUpdate],
            ['icon' => 'i-mail', 'role' => 'Webmail', 'value' => $line('Roundcube', 'roundcube'), 'update' => $rcUpdate],
            ['icon' => 'i-lock', 'role' => 'Kriptográfia', 'value' => $line('OpenSSL', 'openssl')],
            ['icon' => 'i-external', 'role' => 'Adatátvitel', 'value' => $line('curl', 'curl')],
            ['icon' => 'i-lock', 'role' => 'Tanúsítványkezelés', 'value' => $line('Certbot', 'certbot')],
            ['icon' => 'i-zap', 'role' => 'Memóriában lévő adatbázis-kiszolgáló', 'value' => $line('Redis', 'redis')],
        ];

        return array_values(array_filter($rows, fn (array $r): bool => $r['value'] !== ''));
    }

    /**
     * Build a 24 hour traffic chart from the recorded metric samples.
     *
     * @return array{samples:int, rx:list<float>, tx:list<float>, labels:list<string>, max:float, rxLine:string, txLine:string, rxArea:string, txArea:string}
     */
    private function buildTrafficChart(): array
    {
        $since = Carbon::now()->subHours(24);
        $rows = MetricSample::where('captured_at', '>=', $since)->orderBy('captured_at')->get();

        $points = [];
        $prev = null;
        foreach ($rows as $row) {
            if ($prev !== null) {
                $dt = max(1, $row->captured_at->timestamp - $prev->captured_at->timestamp);
                $rx = max(0, $row->net_rx - $prev->net_rx) / $dt;
                $tx = max(0, $row->net_tx - $prev->net_tx) / $dt;
                $points[] = ['t' => $row->captured_at->timestamp, 'rx' => $rx, 'tx' => $tx];
            }
            $prev = $row;
        }

        $w = 560;
        $h = 160;
        $bottom = 150;
        $top = 10;
        $n = count($points);
        $max = 0.0;
        foreach ($points as $p) {
            $max = max($max, $p['rx'], $p['tx']);
        }
        $scaleMax = $max > 0 ? $max * 1.15 : 1.0;

        $rxCoords = [];
        $txCoords = [];
        if ($n > 0) {
            $t0 = $points[0]['t'];
            $t1 = max($points[$n - 1]['t'], $t0 + 1);
            foreach ($points as $p) {
                $x = $n === 1 ? $w / 2 : ($p['t'] - $t0) / ($t1 - $t0) * $w;
                $rxCoords[] = [round($x, 1), round($bottom - ($p['rx'] / $scaleMax) * ($bottom - $top), 1)];
                $txCoords[] = [round($x, 1), round($bottom - ($p['tx'] / $scaleMax) * ($bottom - $top), 1)];
            }
        }

        $toLine = fn (array $coords) => implode(' ', array_map(fn ($c) => $c[0].','.$c[1], $coords));
        $rxLine = $toLine($rxCoords);
        $txLine = $toLine($txCoords);
        $rxArea = '';
        if (count($rxCoords) > 0) {
            $rxArea = 'M '.$rxCoords[0][0].' '.$bottom.' L '.str_replace(' ', ' L ', $rxLine).' L '.$rxCoords[count($rxCoords) - 1][0].' '.$bottom.' Z';
        }

        $labels = [];
        if ($n > 0) {
            for ($i = 0; $i <= 6; $i++) {
                $labels[] = date('H:i', $points[0]['t'] + (int) round(($i / 6) * max(1, $points[$n - 1]['t'] - $points[0]['t'])));
            }
        }

        return [
            'samples' => $n,
            'rx' => array_column($points, 'rx'),
            'tx' => array_column($points, 'tx'),
            'labels' => $labels,
            'max' => $max,
            'rxLine' => $rxLine,
            'txLine' => $txLine,
            'rxArea' => $rxArea,
            'lastRx' => $n ? $rxCoords[$n - 1] : null,
        ];
    }
}
