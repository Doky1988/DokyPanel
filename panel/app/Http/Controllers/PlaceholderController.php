<?php

namespace App\Http\Controllers;

use Illuminate\View\View;

class PlaceholderController extends Controller
{
    public const MODULES = [
        'weboldalak' => ['title' => 'Weboldalak', 'icon' => 'i-globe', 'milestone' => 'M1', 'text' => 'Weboldalak kezelése: Apache virtuális hosztok, saját rendszerfelhasználó, PHP-FPM pool, PHP 8.4/8.5 oldalanként és Let\'s Encrypt tanúsítvány.'],
        'adatbazisok' => ['title' => 'Adatbázisok', 'icon' => 'i-database', 'milestone' => 'M1', 'text' => 'MariaDB adatbázisok és felhasználók, jogosultságok, mentés és a phpMyAdmin 5.2.3 egyszeri bejelentkezéssel.'],
        'dns' => ['title' => 'DNS zónák', 'icon' => 'i-dns', 'milestone' => 'M1', 'text' => 'BIND zónák és rekordok kezelése (A, AAAA, CNAME, MX, TXT, SPF, DKIM, DMARC, CAA, SRV), zónateszt és biztonságos újratöltés.'],
        'levelezes' => ['title' => 'Levelezés', 'icon' => 'i-mail', 'milestone' => 'M2', 'text' => 'Postfix és Dovecot virtuális domainek, postafiókok, aliasok, továbbítások, kvóta és automatikus válasz, DKIM aláírás, Rspamd + ClamAV védelem és Roundcube webmail.'],
        'ftp' => ['title' => 'FTP fiókok', 'icon' => 'i-folder', 'milestone' => 'M1', 'text' => 'ProFTPD virtuális fiókok a weboldalak könyvtárába zárva, FTPS támogatással.'],
        'tanusitvanyok' => ['title' => 'Tanúsítványok', 'icon' => 'i-shield-check', 'milestone' => 'M1', 'text' => 'Let\'s Encrypt tanúsítványok kiállítása, megújítása és telepítése weboldalakhoz és a panelhez.'],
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
