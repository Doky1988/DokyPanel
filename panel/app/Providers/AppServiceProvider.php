<?php

namespace App\Providers;

use App\Services\AgentClient;
use App\Services\AgentException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        View::composer('layouts.app', function ($view) {
            $topbar = Cache::remember('dokypanel.topbar', 10, function () {
                try {
                    $status = app(AgentClient::class)->status();
                    $services = $status['services'] ?? [];

                    return [
                        'agent_ok' => true,
                        'active' => count(array_filter($services, fn ($s) => ! empty($s['active']))),
                        'total' => count($services),
                        'hostname' => $status['host']['hostname'] ?? gethostname(),
                    ];
                } catch (AgentException $e) {
                    return [
                        'agent_ok' => false,
                        'active' => 0,
                        'total' => 0,
                        'hostname' => gethostname(),
                    ];
                }
            });

            $view->with('topbar', $topbar);
        });
    }
}
