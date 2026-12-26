<?php

namespace App\Http\Controllers;

use App\Services\AgentClient;
use App\Services\AgentException;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

class SystemController extends Controller
{
    public function index(AgentClient $agent): View
    {
        $data = [];
        $error = null;
        try {
            $data['check'] = $agent->systemCheck();
            $data['status'] = $agent->status();
            $data['certs'] = $agent->certs()['certs'] ?? [];
            $data['queue'] = (int) ($agent->mailStatus()['queue'] ?? 0);
        } catch (AgentException $e) {
            $error = $e->getMessage();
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
        ]);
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
