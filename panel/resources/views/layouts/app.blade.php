<!doctype html>
<html lang="hu">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex,nofollow">
    <title>@yield('title') · DokyPanel</title>
    <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
    <link rel="stylesheet" href="{{ asset('css/dokypanel.css') }}?v={{ filemtime(public_path('css/dokypanel.css')) }}">
</head>
<body>
@include('partials.icons')
@php
    $user = auth()->user();
    $initial = mb_strtoupper(mb_substr($user->name ?? 'A', 0, 1));
    $isModule = fn (string $slug) => request()->routeIs('module') && request()->route('slug') === $slug;
@endphp
<div class="app">
    <aside class="sidebar">
        <a class="brand" href="{{ route('dashboard') }}">
            <div class="brand-mark">D</div>
            <div class="brand-text">
                <div class="brand-name">DokyPanel</div>
                <div class="brand-sub">Server Control</div>
            </div>
        </a>
        <nav aria-label="Fő navigáció">
            <a class="nav-item {{ request()->routeIs('dashboard') ? 'active' : '' }}" href="{{ route('dashboard') }}" title="Áttekintés">
                <svg class="ic"><use href="#i-dashboard"></use></svg><span class="nav-text">Áttekintés</span>
            </a>
            <div class="nav-label">Tárhely és domain</div>
            <a class="nav-item {{ $isModule('weboldalak') ? 'active' : '' }}" href="{{ route('module', 'weboldalak') }}" title="Weboldalak">
                <svg class="ic"><use href="#i-globe"></use></svg><span class="nav-text">Weboldalak</span>
            </a>
            <a class="nav-item {{ $isModule('adatbazisok') ? 'active' : '' }}" href="{{ route('module', 'adatbazisok') }}" title="Adatbázisok">
                <svg class="ic"><use href="#i-database"></use></svg><span class="nav-text">Adatbázisok</span>
            </a>
            <a class="nav-item {{ $isModule('dns') ? 'active' : '' }}" href="{{ route('module', 'dns') }}" title="DNS zónák">
                <svg class="ic"><use href="#i-dns"></use></svg><span class="nav-text">DNS zónák</span>
            </a>
            <a class="nav-item {{ $isModule('levelezes') ? 'active' : '' }}" href="{{ route('module', 'levelezes') }}" title="Levelezés">
                <svg class="ic"><use href="#i-mail"></use></svg><span class="nav-text">Levelezés</span>
            </a>
            <a class="nav-item {{ $isModule('ftp') ? 'active' : '' }}" href="{{ route('module', 'ftp') }}" title="FTP fiókok">
                <svg class="ic"><use href="#i-folder"></use></svg><span class="nav-text">FTP fiókok</span>
            </a>
            <div class="nav-label">Biztonság</div>
            <a class="nav-item {{ $isModule('tanusitvanyok') ? 'active' : '' }}" href="{{ route('module', 'tanusitvanyok') }}" title="Tanúsítványok">
                <svg class="ic"><use href="#i-shield-check"></use></svg><span class="nav-text">Tanúsítványok</span>
            </a>
            <a class="nav-item {{ $isModule('backup') ? 'active' : '' }}" href="{{ route('module', 'backup') }}" title="Biztonsági mentés">
                <svg class="ic"><use href="#i-archive"></use></svg><span class="nav-text">Biztonsági mentés</span>
            </a>
            <a class="nav-item {{ $isModule('tuzfal') ? 'active' : '' }}" href="{{ route('module', 'tuzfal') }}" title="Tűzfal">
                <svg class="ic"><use href="#i-firewall"></use></svg><span class="nav-text">Tűzfal</span>
            </a>
            <div class="nav-label">Rendszer</div>
            <a class="nav-item {{ request()->routeIs('services.index') ? 'active' : '' }}" href="{{ route('services.index') }}" title="Szolgáltatások">
                <svg class="ic"><use href="#i-server"></use></svg><span class="nav-text">Szolgáltatások</span>
            </a>
            <a class="nav-item {{ request()->routeIs('audit.index') ? 'active' : '' }}" href="{{ route('audit.index') }}" title="Naplók">
                <svg class="ic"><use href="#i-file"></use></svg><span class="nav-text">Naplók</span>
            </a>
            <a class="nav-item {{ request()->routeIs('settings.index') ? 'active' : '' }}" href="{{ route('settings.index') }}" title="Beállítások">
                <svg class="ic"><use href="#i-sliders"></use></svg><span class="nav-text">Beállítások</span>
            </a>
        </nav>
        <div class="sidebar-footer">
            <span class="status-dot {{ ($topbar['agent_ok'] ?? false) ? '' : 'down' }}"></span>
            <div class="sf-text">
                <div class="sf-title">{{ $topbar['hostname'] ?? 'szerver' }}</div>
                <div class="sf-sub">{{ ($topbar['agent_ok'] ?? false) ? 'Online' : 'Agent offline' }} · v{{ config('dokypanel.version') }}</div>
            </div>
        </div>
    </aside>

    <div class="main">
        <header class="topbar">
            <div>
                <h1>@yield('title')</h1>
                <div class="sub">@yield('subtitle')</div>
            </div>
            <div class="topbar-right">
                @if ($topbar['agent_ok'] ?? false)
                    @if (($topbar['total'] ?? 0) > 0 && ($topbar['active'] ?? 0) === ($topbar['total'] ?? 0))
                        <div class="pill success"><span class="status-dot"></span><span class="pill-text">Minden szolgáltatás fut</span></div>
                    @else
                        <div class="pill warn"><span class="status-dot down"></span><span class="pill-text">{{ $topbar['active'] ?? 0 }} / {{ $topbar['total'] ?? 0 }} szolgáltatás fut</span></div>
                    @endif
                @else
                    <div class="pill danger"><span class="status-dot down"></span><span class="pill-text">Agent offline</span></div>
                @endif
                <a class="icon-btn" href="{{ route('audit.index') }}" title="Műveletek naplója" aria-label="Műveletek naplója">
                    <svg class="ic"><use href="#i-bell"></use></svg>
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
            @if (session('success') || session('error'))
                <div class="flash-stack">
                    @if (session('success'))
                        <div class="alert success" role="status">
                            <svg class="ic"><use href="#i-check"></use></svg>
                            <div>{{ session('success') }}</div>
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
<script src="{{ asset('js/dokypanel.js') }}?v={{ filemtime(public_path('js/dokypanel.js')) }}" defer></script>
</body>
</html>
