@php
    $maintenanceFile = public_path('dokypanel-maintenance.html');
    $maintenanceHtml = is_file($maintenanceFile) ? file_get_contents($maintenanceFile) : null;
@endphp
@if ($maintenanceHtml)
{!! $maintenanceHtml !!}
@else
<!doctype html>
<html lang="hu">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>A DokyPanel frissül · DokyPanel</title>
</head>
<body style="margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#0b1220;color:#e2e8f0;font-family:system-ui,sans-serif;text-align:center">
    <div>
        <h1>A DokyPanel frissül</h1>
        <p>Éppen egy új verzió telepítése zajlik. Az oldal automatikusan újratöltődik, amikor elkészült.</p>
    </div>
</body>
</html>
@endif
