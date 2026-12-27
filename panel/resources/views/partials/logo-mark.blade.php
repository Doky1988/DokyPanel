@php($gradId = $id ?? 'dp-logo-grad')
<svg class="{{ $class ?? 'brand-svg' }}" viewBox="0 0 64 64" aria-hidden="true" focusable="false">
    <defs>
        <linearGradient id="{{ $gradId }}" x1="4" y1="4" x2="60" y2="60" gradientUnits="userSpaceOnUse">
            <stop offset="0" stop-color="#0f9488"/>
            <stop offset=".48" stop-color="#14b8a6"/>
            <stop offset="1" stop-color="#22d3ee"/>
        </linearGradient>
    </defs>
    <rect width="64" height="64" rx="15" fill="url(#{{ $gradId }})"/>
    <path fill="#fff" d="M13.8 15.6c.3-1.6 1.6-2.7 3.2-2.7l14.4-.4c13.2 0 21.4 7.3 21.4 18.4 0 11.5-8.2 19.1-21.4 19.1H17.2c-1.7 0-2.6-1.5-1.6-2.8l4.2-4.9h11.9c7.7-.2 12.1-4.2 12.2-11.2.1-6.7-4.1-11.1-11.9-11.1l-14.5 1.4c-1.8.2-3-1.1-2.7-2.8Z"/>
    <path fill="#fff" d="M18.3 24.6c.2-1.4 1.3-2.4 2.8-2.5l4.4-.2c1.5 0 2.4 1.1 2.1 2.6l-3.7 17.5c-.3 1.5-1.7 2.5-3.2 2.5h-2.5c-1.5 0-2.5-1.3-2.1-2.7l2.2-17.2Z"/>
    <circle cx="39.2" cy="20.9" r="3" fill="#0f9488"/>
</svg>
