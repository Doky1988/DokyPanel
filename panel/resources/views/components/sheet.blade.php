@props([
    'id',
    'title',
    'subtitle' => null,
    'icon' => null,
    'open' => false,
])

@php
    $showFlashError = $open && session('error');
@endphp

<dialog class="sheet" id="{{ $id }}" data-sheet{{ $open ? ' data-auto-open' : '' }} aria-labelledby="{{ $id }}-title">
    <div class="sheet-panel">
        <div class="sheet-head">
            <div class="sheet-head-main">
                <div class="card-title" id="{{ $id }}-title">
                    @if ($icon)
                        <svg class="ic"><use href="#{{ $icon }}"></use></svg>
                    @endif
                    {{ $title }}
                </div>
                @if ($subtitle)
                    <div class="card-sub">{{ $subtitle }}</div>
                @endif
            </div>
            <button type="button" class="icon-btn sheet-close" data-sheet-close aria-label="Bezárás" title="Bezárás">
                <svg class="ic"><use href="#i-x"></use></svg>
            </button>
        </div>
        <div class="sheet-body">
            @if ($showFlashError)
                <div class="alert error" role="alert">
                    <svg class="ic"><use href="#i-alert"></use></svg>
                    <div>{{ session('error') }}</div>
                </div>
            @endif
            {{ $slot }}
        </div>
    </div>
</dialog>
