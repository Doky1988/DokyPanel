<div class="tabs">
    <a class="tab {{ request()->routeIs('audit.index') ? 'active' : '' }}" href="{{ route('audit.index') }}">
        <svg class="ic"><use href="#i-file"></use></svg>Műveletek naplója
    </a>
    <a class="tab {{ request()->routeIs('logs.system') ? 'active' : '' }}" href="{{ route('logs.system') }}">
        <svg class="ic"><use href="#i-terminal"></use></svg>Rendszernaplók
    </a>
</div>
