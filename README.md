<p align="center">
  <img src="panel/public/pwa/icon-192.png" alt="DokyPanel logó" width="96" height="96">
</p>

<h1 align="center">DokyPanel</h1>

<p align="center">
  Magyar nyelvű szerverkezelő panel Debian 13 szerverekhez.
</p>

<p align="center">
  <a href="https://github.com/Doky1988/DokyPanel/releases/latest"><img src="https://img.shields.io/github/v/release/Doky1988/DokyPanel?label=kiad%C3%A1s" alt="Legfrissebb kiadás"></a>
  <a href="LICENSE"><img src="https://img.shields.io/badge/licenc-AGPL--3.0-blue.svg" alt="AGPL-3.0 licenc"></a>
  <img src="https://img.shields.io/badge/Debian-13-A81D33?logo=debian&logoColor=white" alt="Debian 13">
</p>

<p align="center">
  <strong>Aktuális verzió:</strong> v0.19.27
</p>

<p align="center">
  <a href="#telepítés">Telepítés</a> ·
  <a href="#mit-tud">Funkciók</a> ·
  <a href="#képernyőképek">Képernyőképek</a> ·
  <a href="#dokumentáció">Dokumentáció</a> ·
  <a href="#hibabejelentés">Hibabejelentés</a> ·
  <a href="https://github.com/Doky1988/DokyPanel/releases">Kiadások</a>
</p>

<p align="center">
  <img src="docs/screenshots/dashboard-desktop.png" alt="DokyPanel áttekintés oldal" width="100%">
</p>

## Mi ez?

A DokyPanel egy magyar nyelvű kezelőfelület Debian 13 szerverekhez. Weboldalakat, adatbázisokat,
DNS-zónákat, levelezést, FTP-fiókokat és tanúsítványokat lehet vele kezelni, emellett mentéseket és
rendszerfrissítéseket indítani.

A telepítő egy tiszta szerverre teszi fel a szükséges szolgáltatásokat (Apache, PHP, MariaDB, BIND,
Postfix, Dovecot, Rspamd, ClamAV, ProFTPD, Roundcube), az admin fiókot pedig létrehozza. A repóban
nincsenek előre beállított domainek vagy jelszavak.

## Mit tud?

**Weboldalak és domainek**

- Minden weboldal saját rendszerfelhasználóval és PHP-FPM pool-lal fut. A PHP 8.4 és a 8.5 oldalanként
  választható.
- Alias domainek adhatók hozzá, az oldal letiltható vagy törölhető. A tanúsítványt a panel igényli a
  Let’s Encrypttől, és automatikusan megújítja.
- Az Apache virtuális hosztok `.htaccess` fájlt is olvasnak, biztonsági korlátozásokkal.

**Adatbázisok**

- MariaDB adatbázis és hozzá tartozó felhasználó hozható létre. A jelszó cserélhető, az adatbázis
  SQL formátumban letölthető vagy törölhető.
- A phpMyAdmin a panelből külön jelszó nélkül nyitható meg.

**DNS**

- BIND zónák és rekordok kezelhetők (A, AAAA, CNAME, MX, NS, TXT, SPF, DKIM, DMARC, CAA).
- Minden módosítás előtt a panel ellenőrzi a zónát, hiba esetén pedig visszaállítja az előző állapotot.

**Levelezés**

- Levelezési domainek, postafiókok, aliasok és catch-all címek hozhatók létre. A DKIM kulcsot a panel
  generálja.
- A postafiókokhoz automatikus válasz állítható be. A levelezést a Postfix, a Dovecot, a Rspamd és a
  ClamAV kezeli, a webmail pedig a Roundcube.
- A panel ellenőrzi a szükséges DNS rekordokat (MX, SPF, DKIM, DMARC, PTR), és ha a domain a szerver
  BIND zónájában van, a rekordokat automatikusan beírja.

**FTP**

- Az FTP fiókok FTPS-sel, titkosított kapcsolattal használhatók. A fiók a kiválasztott weboldal
  `public/` mappájába van zárva.
- A tanúsítványról a panel gondoskodik.

**Biztonság és üzemeltetés**

- A tűzfal a panelről kezelhető, az SSH-t védő szabályok pedig nem törölhetők.
- Bejelentkezéshez kétfaktoros hitelesítés kapcsolható be. A belépési próbálkozásokat a fail2ban és a
  panel naplózása is figyeli.
- A műveletek naplója kereshető, a rendszernaplók a panelen olvashatók.
- Napi biztonsági mentés készül, amelyből a weboldalak, adatbázisok, levelezés vagy konfigurációk külön
  is visszaállíthatók.
- A rendszer csomagjai automatikusan frissülnek, de a szerver nem indul újra magától. A panelet a
  Rendszerállapot oldalról lehet frissíteni; hiba esetén visszaáll az előző verzió.
- Az automatikus karbantartás időpontja és értesítési címe a panelen állítható be.
- Ha segítségre van szükség, ideiglenes támogatási hozzáférés nyitható, amely jelszóval indítható,
  bármikor megszakítható és automatikusan lejár.
- A felület telefonon és asztali gépen is használható, telepíthető webalkalmazásként is.

## Képernyőképek

A fenti kép a dashboardot mutatja. Az alábbi felvételek is demó adatokkal készültek: az IP-cím
(`192.0.2.10`), a domainek és a többi adat kitalált.

<details>
<summary>További képernyőképek megnyitása</summary>

### Weboldalak – új weboldal panel

![Weboldalak oldal nyitott új weboldal panellel](docs/screenshots/weboldalak-desktop.png)

### Rendszerállapot

![Rendszerállapot oldal](docs/screenshots/rendszerallapot-desktop.png)

### Levelezés mobil nézetben

<p align="center">
  <img src="docs/screenshots/levelezes-mobile.png" alt="Levelezés mobil nézetben, új postafiók panel" width="200">
</p>

</details>

## Telepítés

### 1. Előkészítés

- **Debian 13 (trixie)** tiszta rendszer, root hozzáféréssel.
- Nyilvános IPv4-cím, legalább 2 GB memória (4 GB ajánlott) és 20 GB szabad hely a lemezen.
- A panel hosztneve, a `mail.<szerver>` hosztnév és a szerver saját hosztneve mutasson a szerver
  IPv4-címére. A PTR rekord egyezzen a szerver hosztnevével.
- A 25-ös kimenő port legyen nyitva. Külső tűzfal esetén engedélyezni kell az SSH-portot
  (alapértelmezés: 22), valamint a 80, 443, 21, 40110–40210, 53, 25, 465, 587, 993, 995, 110 és
  143 portokat.

### 2. Telepítés

```bash
curl -fsSL https://raw.githubusercontent.com/Doky1988/DokyPanel/main/install.sh -o /tmp/dokypanel-install.sh && sudo bash /tmp/dokypanel-install.sh
```

A script letölti a legfrissebb kiadást, ellenőrzi annak aláírását és SHA256 összegét, kicsomagolja
a `/opt/dokypanel/repo` mappába, majd elindítja a telepítőt.
Kérdésre megadható a panel hosztneve, a szerver hosztneve és az admin e-mail cím. A telepítő naplója a
`/var/log/dokypanel/install.log` fájlba kerül.

További kapcsolók: `--skip-acme`, `--yes`, `--verbose`, `--no-color`. A részletes útmutató
(konfigurációs fájl, szakaszok újrafuttatása, hibakeresés) a [docs/install.md](docs/install.md)
fájlban található.

### 3. Belépés

- A panel a `https://<PANEL_HOST>` címen érhető el. A belépési adatokat a telepítő kiírja, és elmenti
  a `/etc/dokypanel/credentials.txt` fájlba (csak root olvashatja).
- Első belépés után érdemes jelszót cserélni és bekapcsolni a kétfaktoros hitelesítést a Beállítások
  oldalon.
- A webmail a `https://mail.<SERVER_HOSTNAME>/` címen nyílik meg.
- Weboldalak, adatbázisok, DNS, levelezés és FTP fiókok a panel menüjéből hozhatók létre.

## Dokumentáció

- [docs/install.md](docs/install.md) – telepítés, beállítások, hibakeresés
- [docs/features.md](docs/features.md) – a panel funkciói részletesebben
- [GitHub Releases](https://github.com/Doky1988/DokyPanel/releases) – kiadások és letöltések

## Hibabejelentés

Ha hibát találsz vagy ötleted van, írd meg a [GitHub Issues](https://github.com/Doky1988/DokyPanel/issues)
oldalon. Hasznos, ha melléírod a panel verzióját és hogyan lehet a hibát előidézni.

## Licenc

A DokyPanel a GNU Affero General Public License v3.0 (AGPL-3.0) licenc alatt érhető el.
Copyright © 2026 Orosz Zsolt.

A licenc szövege a [LICENSE](LICENSE) fájlban van. Ha módosítod a programot és hálózaton keresztül
másoknak is elérhetővé teszed, a módosított forráskódot is közzé kell tenned az AGPL-3.0 szerint.
