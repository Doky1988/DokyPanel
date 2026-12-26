<?php

namespace App\Http\Controllers;

use Illuminate\View\View;

class PlaceholderController extends Controller
{
    public const MODULES = [
        'backup' => ['title' => 'Biztonsági mentés', 'icon' => 'i-archive', 'milestone' => 'M3', 'text' => 'Napi helyi és opcionális offsite mentés a weboldalakról, postafiókokról, adatbázisokról és konfigurációkról, visszaállítással.'],
        'tuzfal' => ['title' => 'Tűzfal', 'icon' => 'i-firewall', 'milestone' => 'M3', 'text' => 'UFW szabályok kezelése védelmi zárakkal, hogy ne lehessen kizárni magunkat a szerverről.'],
    ];

    public function show(string $slug): View
    {
        abort_unless(isset(self::MODULES[$slug]), 404);
        $module = self::MODULES[$slug];
        $module['slug'] = $slug;

        return view('placeholder', ['module' => $module]);
    }
}
