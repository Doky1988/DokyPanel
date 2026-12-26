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
<body class="auth-body">
@include('partials.icons')
@yield('content')
<script src="{{ asset('js/dokypanel.js') }}?v={{ filemtime(public_path('js/dokypanel.js')) }}" defer></script>
</body>
</html>
