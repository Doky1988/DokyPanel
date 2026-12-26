<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Database;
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
            $status = $agent->status();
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
            'kpi' => [
                'sites' => Site::count(),
                'sites_active' => Site::where('enabled', true)->count(),
                'mailboxes' => MailMailbox::count(),
                'databases' => Database::count(),
                'certs' => count($certs),
            ],
        ]);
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
