<?php

namespace App\Providers;

use App\Models\AuditLog;
use App\Models\Database;
use App\Models\DnsZone;
use App\Models\FtpUser;
use App\Models\MailMailbox;
use App\Models\Site;
use App\Services\AgentClient;
use App\Services\AgentException;
use Illuminate\Support\Facades\Auth;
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
        // Az „emlékezz rám” süti és a megbízható eszköz ugyanazzal a közös lejárattal él.
        Auth::guard('web')->setRememberDuration(
            max(1, (int) config('dokypanel.trusted_device_days', 30)) * 24 * 60
        );

        // A topbar adatait a layout és a Beállítások oldal is használja (agent állapota).
        View::composer(['layouts.app', 'settings.index'], function ($view) {
            $topbar = Cache::remember('dokypanel.topbar', 30, function () {
                try {
                    $agent = app(AgentClient::class);
                    $status = $agent->statusCached();
                    $services = $status['services'] ?? [];
                    $certCount = count($agent->certs()['certs'] ?? []);

                    return [
                        'agent_ok' => true,
                        'active' => count(array_filter($services, fn ($s) => ! empty($s['active']))),
                        'total' => count($services),
                        'hostname' => $status['host']['hostname'] ?? config('dokypanel.server_hostname'),
                        'certs' => $certCount,
                    ];
                } catch (AgentException $e) {
                    return [
                        'agent_ok' => false,
                        'active' => 0,
                        'total' => 0,
                        'hostname' => config('dokypanel.server_hostname') ?: gethostname(),
                        'certs' => 0,
                    ];
                }
            });

            $nav = [
                'sites' => Site::count(),
                'databases' => Database::count(),
                'zones' => DnsZone::count(),
                'ftp' => FtpUser::count(),
                'certs' => (int) ($topbar['certs'] ?? 0),
                'mailboxes' => MailMailbox::count(),
            ];

            $unreadAudit = 0;
            if ($authUser = auth()->user()) {
                $unreadAudit = AuditLog::query()
                    ->where('id', '>', (int) ($authUser->audit_last_seen_id ?? 0))
                    ->whereNotIn('action', ['login.success', 'logout'])
                    ->count();
            }

            $supportBanner = null;
            try {
                $supportBanner = app(AgentClient::class)->supportStatus();
            } catch (AgentException $e) {
                $supportBanner = null;
            }

            $view->with('topbar', $topbar)
                ->with('nav', $nav)
                ->with('unreadAudit', $unreadAudit)
                ->with('supportBanner', is_array($supportBanner) ? $supportBanner : null)
                ->with('supportBannerFingerprint', \App\Support\SupportAccess::fingerprint(is_array($supportBanner) ? $supportBanner : null));
        });
    }
}
