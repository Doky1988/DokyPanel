<?php

namespace App\Console\Commands;

use App\Models\MetricSample;
use App\Services\AgentClient;
use App\Services\AgentException;
use Illuminate\Console\Command;

class CollectMetrics extends Command
{
    protected $signature = 'dokypanel:metrics';

    protected $description = 'Record a system metric sample (load, memory, disk, network) from the DokyPanel agent';

    public function handle(AgentClient $agent): int
    {
        try {
            $status = $agent->status();
        } catch (AgentException $e) {
            $this->warn('Agent unavailable: '.$e->getMessage());

            return self::FAILURE;
        }

        MetricSample::create([
            'captured_at' => now(),
            'cpu' => (float) ($status['cpu_percent'] ?? 0),
            'mem_used' => (int) ($status['memory']['used'] ?? 0),
            'mem_total' => (int) ($status['memory']['total'] ?? 0),
            'disk_used' => (int) ($status['disk']['used'] ?? 0),
            'disk_total' => (int) ($status['disk']['total'] ?? 0),
            'net_rx' => (int) ($status['net']['rx_bytes'] ?? 0),
            'net_tx' => (int) ($status['net']['tx_bytes'] ?? 0),
        ]);

        // Keep a week of samples.
        MetricSample::where('captured_at', '<', now()->subDays(7))->delete();

        return self::SUCCESS;
    }
}
