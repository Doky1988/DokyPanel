<!doctype html>
<html lang="hu">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex,nofollow">
    @include('partials.head-pwa')
    <title>@yield('title') · DokyPanel</title>
    <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
    <link rel="alternate icon" href="{{ asset('favicon.ico') }}" sizes="16x16 32x32 48x48">
    <link rel="stylesheet" href="{{ asset('css/dokypanel.css') }}?v={{ filemtime(public_path('css/dokypanel.css')) }}">
</head>
<body data-support-status-url="{{ route('settings.support.status') }}">
@include('partials.icons')
@php
    $user = auth()->user();
    $initial = mb_strtoupper(mb_substr($user->name ?? 'A', 0, 1));
    $badge = fn (int $n) => $n > 0 ? $n : null;
    $unreadAudit = (int) ($unreadAudit ?? 0);
    $unreadAuditLabel = $unreadAudit > 99 ? '99+' : (string) $unreadAudit;
    $agentOk = $topbar['agent_ok'] ?? false;
    $allActive = $agentOk && ($topbar['total'] ?? 0) > 0 && ($topbar['active'] ?? 0) === ($topbar['total'] ?? 0);
    $statusTitle = $agentOk
        ? ($allActive ? 'Minden szolgáltatás fut' : ($topbar['active'] ?? 0).' / '.($topbar['total'] ?? 0).' szolgáltatás fut')
        : 'Agent offline';
    $searchItems = [
        ['label' => 'Áttekintés', 'url' => route('dashboard'), 'group' => 'Oldalak', 'icon' => 'i-dashboard', 'keywords' => 'főoldal dashboard állapot kezdőoldal'],
        ['label' => 'Weboldalak', 'url' => route('sites.index'), 'group' => 'Tárhely', 'icon' => 'i-globe', 'keywords' => 'site domain weboldal tárhely ssl tanúsítvány'],
        ['label' => 'Adatbázisok', 'url' => route('databases.index'), 'group' => 'Tárhely', 'icon' => 'i-database', 'keywords' => 'database mysql mariadb phpmyadmin sql adatbázis'],
        ['label' => 'DNS zónák', 'url' => route('dns.index'), 'group' => 'Tárhely', 'icon' => 'i-dns', 'keywords' => 'dns domain zóna rekord bind mx txt'],
        ['label' => 'Levelezés', 'url' => route('mail.index'), 'group' => 'Tárhely', 'icon' => 'i-mail', 'keywords' => 'mail email levelezés postafiók domain dkim spf dmarc'],
        ['label' => 'FTP fiókok', 'url' => route('ftp.index'), 'group' => 'Tárhely', 'icon' => 'i-folder', 'keywords' => 'ftp ftps fiók fájl'],
        ['label' => 'Tűzfal', 'url' => route('firewall.index'), 'group' => 'Biztonság', 'icon' => 'i-firewall', 'keywords' => 'firewall ufw port szabály biztonság'],
        ['label' => 'Tanúsítványok', 'url' => route('certs.index'), 'group' => 'Biztonság', 'icon' => 'i-shield-check', 'keywords' => 'ssl https tanúsítvány cert letencrypt let’s encrypt'],
        ['label' => 'Rendszerállapot', 'url' => route('system.index'), 'group' => 'Üzemeltetés', 'icon' => 'i-activity', 'keywords' => 'állapot biztonság frissítés fail2ban laravel verzió'],
        ['label' => 'Szolgáltatások', 'url' => route('services.index'), 'group' => 'Üzemeltetés', 'icon' => 'i-server', 'keywords' => 'service apache php mariadb postfix dovecot szolgáltatás'],
        ['label' => 'Biztonsági mentés', 'url' => route('backup.index'), 'group' => 'Üzemeltetés', 'icon' => 'i-archive', 'keywords' => 'backup mentés visszaállítás restore'],
        ['label' => 'Karbantartás', 'url' => route('maintenance.index'), 'group' => 'Üzemeltetés', 'icon' => 'i-wrench', 'keywords' => 'maintenance karbantartás frissítés automatikus csomagok'],
        ['label' => 'Naplók', 'url' => route('audit.index'), 'group' => 'Üzemeltetés', 'icon' => 'i-file', 'keywords' => 'log audit napló műveletek rendszernapló'],
        ['label' => 'Beállítások – Fiók', 'url' => route('settings.index', ['tab' => 'fiok']), 'group' => 'Beállítások', 'icon' => 'i-user', 'keywords' => 'fiók profil e-mail cím jelszó munkamenet kijelentkezés'],
        ['label' => 'Beállítások – Biztonság', 'url' => route('settings.index', ['tab' => 'biztonsag']), 'group' => 'Beállítások', 'icon' => 'i-lock', 'keywords' => '2fa kétfaktor hitelesítés jelszó megbízható eszköz helyreállítási kód recovery'],
        ['label' => 'Beállítások – Alkalmazás', 'url' => route('settings.index', ['tab' => 'alkalmazas']), 'group' => 'Beállítások', 'icon' => 'i-install', 'keywords' => 'pwa mobil alkalmazás telepítés telefon asztali'],
        ['label' => 'Beállítások – Rendszer', 'url' => route('settings.index', ['tab' => 'rendszer']), 'group' => 'Beállítások', 'icon' => 'i-server', 'keywords' => 'verzió php laravel agent környezet rendszer'],
        ['label' => 'Beállítások – Támogatás', 'url' => route('settings.index', ['tab' => 'tamogatas']), 'group' => 'Beállítások', 'icon' => 'i-key', 'keywords' => 'support támogatás ssh ideiglenes hozzáférés'],
    ];
@endphp
<div class="app">
    <aside class="sidebar" id="sidebar" aria-label="Oldalsó menü">
        <div class="sidebar-head">
            <a class="brand" href="{{ route('dashboard') }}">
                <div class="brand-mark">@include('partials.logo-mark', ['id' => 'dp-logo-app'])</div>
                <div class="brand-text">
                    <div class="brand-name">DokyPanel</div>
                    <div class="brand-sub">Server Control</div>
                </div>
            </a>
            <button type="button" class="icon-btn nav-close" id="nav-close" aria-label="Menü bezárása" title="Menü bezárása">
                <svg class="ic"><use href="#i-x"></use></svg>
            </button>
        </div>
        <button type="button" class="nav-search" data-search-open aria-label="Keresés a menüben" title="Keresés (Ctrl K)">
            <svg class="ic"><use href="#i-search"></use></svg><span>Keresés…</span><kbd>Ctrl K</kbd>
        </button>
        <nav aria-label="Fő navigáció">
            <a class="nav-item {{ request()->routeIs('dashboard') ? 'active' : '' }}" href="{{ route('dashboard') }}" title="Áttekintés">
                <svg class="ic"><use href="#i-dashboard"></use></svg><span class="nav-text">Áttekintés</span>
            </a>
            <div class="nav-label">Tárhely</div>
            <a class="nav-item {{ request()->routeIs('sites.*') ? 'active' : '' }}" href="{{ route('sites.index') }}" title="Weboldalak">
                <svg class="ic"><use href="#i-globe"></use></svg><span class="nav-text">Weboldalak</span>
                @if ($badge($nav['sites'] ?? 0))<span class="nav-badge">{{ $nav['sites'] }}</span>@endif
            </a>
            <a class="nav-item {{ request()->routeIs('databases.*') ? 'active' : '' }}" href="{{ route('databases.index') }}" title="Adatbázisok">
                <svg class="ic"><use href="#i-database"></use></svg><span class="nav-text">Adatbázisok</span>
                @if ($badge($nav['databases'] ?? 0))<span class="nav-badge">{{ $nav['databases'] }}</span>@endif
            </a>
            <a class="nav-item {{ request()->routeIs('dns.*') ? 'active' : '' }}" href="{{ route('dns.index') }}" title="DNS zónák">
                <svg class="ic"><use href="#i-dns"></use></svg><span class="nav-text">DNS zónák</span>
                @if ($badge($nav['zones'] ?? 0))<span class="nav-badge">{{ $nav['zones'] }}</span>@endif
            </a>
            <a class="nav-item {{ request()->routeIs('mail.*') ? 'active' : '' }}" href="{{ route('mail.index') }}" title="Levelezés">
                <svg class="ic"><use href="#i-mail"></use></svg><span class="nav-text">Levelezés</span>
                @if ($badge($nav['mailboxes'] ?? 0))<span class="nav-badge">{{ $nav['mailboxes'] }}</span>@endif
            </a>
            <a class="nav-item {{ request()->routeIs('ftp.*') ? 'active' : '' }}" href="{{ route('ftp.index') }}" title="FTP fiókok">
                <svg class="ic"><use href="#i-folder"></use></svg><span class="nav-text">FTP fiókok</span>
                @if ($badge($nav['ftp'] ?? 0))<span class="nav-badge">{{ $nav['ftp'] }}</span>@endif
            </a>
            <div class="nav-label">Biztonság</div>
            <a class="nav-item {{ request()->routeIs('firewall.*') ? 'active' : '' }}" href="{{ route('firewall.index') }}" title="Tűzfal">
                <svg class="ic"><use href="#i-firewall"></use></svg><span class="nav-text">Tűzfal</span>
            </a>
            <a class="nav-item {{ request()->routeIs('certs.*') ? 'active' : '' }}" href="{{ route('certs.index') }}" title="Tanúsítványok">
                <svg class="ic"><use href="#i-shield-check"></use></svg><span class="nav-text">Tanúsítványok</span>
                @if ($badge($nav['certs'] ?? 0))<span class="nav-badge">{{ $nav['certs'] }}</span>@endif
            </a>
            <div class="nav-label">Üzemeltetés</div>
            <a class="nav-item {{ request()->routeIs('system.index') ? 'active' : '' }}" href="{{ route('system.index') }}" title="Rendszerállapot">
                <svg class="ic"><use href="#i-activity"></use></svg><span class="nav-text">Rendszerállapot</span>
            </a>
            <a class="nav-item {{ request()->routeIs('services.index') ? 'active' : '' }}" href="{{ route('services.index') }}" title="Szolgáltatások">
                <svg class="ic"><use href="#i-server"></use></svg><span class="nav-text">Szolgáltatások</span>
            </a>
            <a class="nav-item {{ request()->routeIs('backup.*') ? 'active' : '' }}" href="{{ route('backup.index') }}" title="Biztonsági mentés">
                <svg class="ic"><use href="#i-archive"></use></svg><span class="nav-text">Biztonsági mentés</span>
            </a>
            <a class="nav-item {{ request()->routeIs('maintenance.*') ? 'active' : '' }}" href="{{ route('maintenance.index') }}" title="Karbantartás">
                <svg class="ic"><use href="#i-wrench"></use></svg><span class="nav-text">Karbantartás</span>
            </a>
            <a class="nav-item {{ request()->routeIs('audit.index') ? 'active' : '' }}" href="{{ route('audit.index') }}" title="Naplók">
                <svg class="ic"><use href="#i-file"></use></svg><span class="nav-text">Naplók</span>
                @if ($unreadAudit > 0)<span class="nav-badge unread" title="{{ $unreadAudit }} olvasatlan naplóbejegyzés">{{ $unreadAuditLabel }}</span>@endif
            </a>
            <div class="nav-label">Fiók</div>
            <a class="nav-item {{ request()->routeIs('settings.index') ? 'active' : '' }}" href="{{ route('settings.index') }}" title="Beállítások">
                <svg class="ic"><use href="#i-sliders"></use></svg><span class="nav-text">Beállítások</span>
            </a>
        </nav>
        <div class="sidebar-footer">
            <span class="status-dot {{ $agentOk ? '' : 'down' }}"></span>
            <div class="sf-text">
                <div class="sf-title">{{ $topbar['hostname'] ?? 'szerver' }}</div>
                <div class="sf-sub">{{ $agentOk ? 'Online' : 'Agent offline' }} · v{{ config('dokypanel.version') }}</div>
            </div>
        </div>
    </aside>
    <div class="nav-backdrop" id="nav-backdrop" aria-hidden="true"></div>

    <div class="main">
        <header class="topbar">
            <button type="button" class="icon-btn nav-toggle" id="nav-toggle" aria-controls="sidebar" aria-expanded="false" aria-label="Menü megnyitása" title="Menü">
                <svg class="ic"><use href="#i-menu"></use></svg>
            </button>
            <div class="topbar-title">
                <h1>@yield('title')</h1>
                <div class="sub">@yield('subtitle')</div>
            </div>
            <div class="topbar-right">
                <button type="button" class="icon-btn topbar-search" data-search-open aria-label="Keresés" title="Keresés">
                    <svg class="ic"><use href="#i-search"></use></svg>
                </button>
                @if ($agentOk)
                    @if ($allActive)
                        <div class="pill success" title="{{ $statusTitle }}"><span class="status-dot"></span><span class="pill-text">{{ $statusTitle }}</span></div>
                    @else
                        <div class="pill warn" title="{{ $statusTitle }}"><span class="status-dot down"></span><span class="pill-text">{{ $statusTitle }}</span></div>
                    @endif
                @else
                    <div class="pill danger" title="{{ $statusTitle }}"><span class="status-dot down"></span><span class="pill-text">Agent offline</span></div>
                @endif
                <a class="icon-btn topbar-bell{{ $unreadAudit > 0 ? ' has-unread' : '' }}" href="{{ route('audit.index') }}" title="Műveletek naplója{{ $unreadAudit > 0 ? ' – '.$unreadAudit.' új bejegyzés' : '' }}" aria-label="Műveletek naplója{{ $unreadAudit > 0 ? ', '.$unreadAudit.' olvasatlan bejegyzés' : '' }}">
                    <svg class="ic"><use href="#i-bell"></use></svg>
                    @if ($unreadAudit > 0)
                        <span class="notif-badge" aria-hidden="true">{{ $unreadAuditLabel }}</span>
                    @endif
                </a>
                <div class="user-chip">
                    <div class="avatar">{{ $initial }}</div>
                    <div>
                        <div class="user-name">{{ $user->name }}</div>
                        <div class="user-role">Adminisztrátor</div>
                    </div>
                </div>
                <form method="POST" action="{{ route('logout') }}" class="inline-form">
                    @csrf
                    <button type="submit" class="icon-btn" title="Kijelentkezés" aria-label="Kijelentkezés">
                        <svg class="ic"><use href="#i-logout"></use></svg>
                    </button>
                </form>
            </div>
        </header>

        <main class="content">
            @php
                $currentSupportBanner = is_array($supportBanner ?? null) ? $supportBanner : null;
                $currentSupportBannerFingerprint = $supportBannerFingerprint ?? \App\Support\SupportAccess::fingerprint($currentSupportBanner);
                $supportBannerHidden = ! empty($hideSupportBanner);
            @endphp
            <div class="support-banner-slot" data-support-banner-slot data-support-banner-hidden="{{ $supportBannerHidden ? '1' : '0' }}" data-support-fingerprint="{{ $currentSupportBannerFingerprint }}" data-support-active="{{ ! empty($currentSupportBanner['active']) ? '1' : '0' }}">
                @if (! $supportBannerHidden && ! empty($currentSupportBanner['active']))
                    @include('partials.support-banner', ['support' => $currentSupportBanner])
                @endif
            </div>
            @if (session('success') || session('error') || session('warning'))
                <div class="flash-stack">
                    @if (session('success'))
                        <div class="alert success" role="status">
                            <svg class="ic"><use href="#i-check"></use></svg>
                            <div>{{ session('success') }}</div>
                        </div>
                    @endif
                    @if (session('warning'))
                        <div class="alert" role="status">
                            <svg class="ic"><use href="#i-alert"></use></svg>
                            <div>{{ session('warning') }}</div>
                        </div>
                    @endif
                    @if (session('error'))
                        <div class="alert error" role="alert">
                            <svg class="ic"><use href="#i-alert"></use></svg>
                            <div>{{ session('error') }}</div>
                        </div>
                    @endif
                </div>
            @endif
            @yield('content')
        </main>
    </div>
</div>
<div class="search-overlay" data-search-dialog hidden>
    <div class="search-modal" role="dialog" aria-modal="true" aria-label="Keresés a DokyPanel felületén">
        <div class="search-input-wrap">
            <svg class="ic"><use href="#i-search"></use></svg>
            <input type="search" id="dp-search-input" placeholder="Keress oldalt, beállítást vagy műveletet…" autocomplete="off" spellcheck="false" aria-label="Keresés" data-search-input>
            <kbd>Esc</kbd>
        </div>
        <div class="search-results" data-search-results role="listbox" aria-label="Keresési találatok"></div>
        <div class="search-foot"><span><b>↑ ↓</b> választás</span><span><b>Enter</b> megnyitás</span><span><b>Esc</b> bezárás</span></div>
    </div>
</div>
<script type="application/json" id="dp-search-index">{!! json_encode($searchItems, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>
<script src="{{ asset('js/dokypanel.js') }}?v={{ filemtime(public_path('js/dokypanel.js')) }}" defer></script>
</body>
</html>
