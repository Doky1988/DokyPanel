# DokyPanel telepítése (Debian 13)

Ez az útmutató egy **friss, tiszta Debian 13 (trixie)** szerverre történő telepítést ír le. A
telepítő semmilyen adatot nem hoz magával: domaineket, e-mail címeket és jelszavakat nem tartalmaz,
minden szükséges értéket a telepítéskor vagy a panelen adsz meg. A meglévő adatokat (weboldalak,
adatbázisok, postafiókok, tanúsítványok) a telepítő soha nem írja felül.

## Előfeltételek

- **Debian 13 (trixie)**, tiszta alaprendszer, `root` hozzáférés (SSH vagy konzol).
- **Nyilvános IPv4 cím** a szerveren (a levelezéshez és a Let's Encrypthez; IPv6 nem kötelező).
- **Legalább 2 GB RAM** (a teljes csomaggal, ClamAV-val kényelmesen 4 GB felett), 20 GB szabad lemez.
- **Domain(ek)** és DNS-hozzáférés:
  - a panel hosztneve (pl. `panel.example.com`) → A rekord a szerver IPv4 címére,
  - a webmail hosztneve (`mail.example.com`) → A rekord a szerverre,
  - a szerver saját hosztneve (pl. `server.example.com` vagy a fő domain) → A rekord a szerverre,
    és a **PTR rekord** (reverse DNS) a tárhelyszolgáltatónál egyezzen ezzel a hosztnévvel.
- A 25-ös kimenő port legyen nyitva (a legtöbb szolgáltatónál kérvényezni kell; ha zárt, a levelek
  küldése nem működik, a fogadás igen).
- **Tűzfal a szolgáltatónál:** ha van külső tűzfal, engedélyezd az SSH-hoz használt portot
  (alapértelmezés: 22), a 80, 443, 25, 465, 587, 993, 995, 110, 143, 21 és 40110–40210 (TCP),
  valamint az 53 (TCP/UDP) portokat. A szerver saját UFW-je ezeket automatikusan beállítja; az
  SSH-portot a telepítő az `sshd -T` effektív beállításából olvassa ki.
- Ha a domain a panel **BIND** zónájában lesz: a domain névkiszolgálói a szerverre mutassanak
  (glue rekordok a regisztrátornál). Külső DNS-szolgáltató (Hetzner, Cloudflare stb.) is használható:
  akkor a DNS rekordokat ott kell felvenni, a BIND nem kötelező.

## 1. A kód letöltése

A repó **csak programkódot** tartalmaz (se `.env`, se `vendor/`, se adat, se tanúsítvány). Másold a
szerverre az egyik módon:

```bash
# git klón (ha van repository elérés)
git clone <repository-url> /root/dokypanel
cd /root/dokypanel

# vagy tömörített csomag (git archive) feltöltése és kicsomagolása
# tar -xzf dokypanel.tar.gz -C /root/dokypanel
```

## 2. Telepítés

A `README.md`-ben szereplő `install.sh` bootstrap letölti a legfrissebb kiadási csomagot, ellenőrzi
annak aláírását és SHA256 összegét, majd a kicsomagolt forrásból indítja a telepítőt. Az alábbi
módszer kézzel klónozott vagy kicsomagolt forrásból telepít.

### Interaktív (ajánlott)

```bash
cd /root/dokypanel
./installer/dokypanel-install.sh
```

A telepítő csak akkor kérdez, ha a válasz nincs megadva:

1. **A panel elérési címe** (pl. `panel.example.com`; a `https://` nélkül) – kötelező,
2. **A szerver teljes hosztneve (FQDN)** (alapértelmezés: a gép hosztneve),
3. **Admin e-mail cím** (ezzel léphetsz be a panelre; alapértelmezés: `admin@<szerver hosztnév>`).

A kérdések előtt a telepítő kiírja a szükséges DNS A rekordokat (panel, `mail.<szerver>`, szerver
hosztnév) a szerver IPv4 címével, a megerősítés után pedig ellenőrzi is őket a PTR rekorddal együtt.
Az ellenőrzés közvetlenül a nyilvános rezolvereket kérdezi (`1.1.1.1`, `8.8.8.8`, `9.9.9.9`), így sem
a `/etc/hosts`, sem a helyi stub resolver nem adhat téves helyi címet.

Utána végigfut az előellenőrzés (OS, internet, DNS és PTR figyelmeztetések), egy összegzés és
megerősítő kérdés, majd a hat szakasz (`base` → `stack` → `agent` → `panel` → `web` → `mail`)
számozott, színes kimenettel. A részletes napló: `/var/log/dokypanel/install.log`. A `--yes`
kihagyja a megerősítést, a `--verbose` a parancsok kimenetét is a képernyőre írja, a `--no-color`
(vagy `NO_COLOR=1`) kikapcsolja a színeket.

### Előre megadott válaszokkal

```bash
cp installer/config/dokypanel.conf.example /etc/dokypanel/install.conf
chmod 600 /etc/dokypanel/install.conf
nano /etc/dokypanel/install.conf        # PANEL_HOST, SERVER_HOSTNAME, ADMIN_EMAIL, ...

./installer/dokypanel-install.sh --config /etc/dokypanel/install.conf --non-interactive
```

A `/etc/dokypanel/install.conf` egy bash-változókat tartalmazó fájl; a lenti változók állíthatók:

| Változó | Leírás | Alapértelmezés |
|---|---|---|
| `PANEL_HOST` | a panel hosztneve (kötelező) | – |
| `SERVER_HOSTNAME` | a szerver FQDN-je (Postfix HELO, tanúsítványok, mail hoszt) | a gép hosztneve |
| `ADMIN_EMAIL` | admin e-mail cím (csak friss telepítésnél) | `admin@<SERVER_HOSTNAME>` |
| `ADMIN_NAME` | admin megjelenített neve | `Admin` |
| `TIMEZONE` | időzóna | `Europe/Budapest` |
| `PHP_VERSIONS` | telepítendő PHP verziók | `"8.4 8.5"` |
| `PHP_EXTS_EXTRA` | további PHP kiterjesztések szóközzel elválasztva (pl. `"pgsql ssh2"`) | üres |
| `DEFAULT_PHP` | alapértelmezett PHP CLI | `8.4` |
| `LETSENCRYPT_EMAIL` | e-mail a Let's Encrypt értesítésekhez | üres (e-mail nélküli regisztráció) |
| `SWAP_SIZE_MB` | swap fájl mérete MB-ban, `auto` = RAM-arányos, `0` = nincs | `auto` |
| `SKIP_ACME` | `yes` = ne kérjen Let's Encrypt tanúsítványt, önaláírtat használjon | `no` |

### Teljesítmény- és memóriaoptimalizálás

A telepítő a szerver RAM-jához igazítja a fő szolgáltatások memóriahasználatát (a meglévő aktív
swaphoz nem nyúl, és a szabad lemezterületet is figyeli):

| RAM | Swap (`auto`) | MariaDB InnoDB buffer pool | PHP-FPM `pm.max_children` / site | APCu |
|---|---|---|---|---|
| ≤ 2 GB | 2 GB | 256–512 MB | 3 | 64 MB |
| 2–4 GB | 4 GB | 512 MB–1 GB | 5 | 64 MB |
| 4–8 GB | 4 GB | 1–2 GB | 6 | 64 MB |
| 8–16 GB | 8 GB | 2 GB (plafon) | 8 | 64 MB |
| > 16 GB | 8 GB | 2 GB (plafon) | 10 | 64 MB |

- A swap csak akkor készül, ha nincs aktív swap és nincs `/swapfile`; létrehozás előtt legalább
  a lemez 10%-a (minimum 10 GB) szabad helyet hagy. Ha kevés a hely, a méret csökken, végső
  esetben a swap kimarad figyelmeztetéssel.
- A PHP OPcache (128 MB, 10000 fájl, `save_comments=1`), a realpath cache és az APCu (64 MB) minden
  telepített PHP verzióhoz beáll; az `apc.enable_cli=1` a CLI-ben (Nextcloud `occ`/cron) is él.
- A PHP-FPM poolok kevés tétlen workert tartanak (`start_servers=1`, `max_spare_servers=2`, a
  phpMyAdmin poolnál 1), így több weboldal esetén sem híznak feleslegesen a tétlen folyamatok.
- A ClamAV víruskeresés aktív marad; a `ConcurrentDatabaseReload no` beállítással a frissítéskor
  nem töltődik be egyszerre két teljes vírusadatbázis memóriába.
- Az Apache rövid KeepAlive időt (`3s`) használ; a weboldalak limitjei Nextcloud/WordPress-barátok
  (`memory_limit=1G`, `upload_max_filesize=512M`, `post_max_size=550M`, `max_execution_time=300`).
- Kernel tuning (`/etc/sysctl.d/91-dokypanel-tuning.conf`): hálózati párhuzamosság, `vm.swappiness=10`,
  lemez-írás simítás; BBR congestion control csak akkor, ha a kernel `tcp_bbr` modulja elérhető.
- A rendszerszintű beállítások a `base` és `stack` szakasz újrafuttatásával frissíthetők
  (pl. RAM-bővítés után); a meglévő weboldalak PHP-FPM poolja a panelen történő újramentéskor
  kapja meg az új RAM-arányos `pm.max_children` értéket. A DokyPanel panel önfrissítése a
  `web` szakaszban automatikusan alkalmazza a memória-beállításokat a meglévő szervereken is
  (MariaDB buffer pool plafon, ClamAV reload, PHP-FPM/APCu értékek).

### Ha a DNS még nem a szerverre mutat (vagy teszttelepítés)

A `--skip-acme` kapcsolóval (vagy `SKIP_ACME=yes`-sel) a telepítő **önaláírt tanúsítványt** készít a
panelhez, a webmailhez és a ProFTPD FTPS-hez, és így is teljesen feláll. Ugyanez történik
automatikusan, ha a Let's Encrypt igénylés nem sikerül (pl. a DNS még nem propagált): a telepítő
figyelmeztet és önaláírt tanúsítvánnyal folytatja. A rendes tanúsítvány később a DNS beállítása után
a panelről (Weboldalak, illetve tanúsítvány igénylés) vagy a `web`/`mail` szakasz újrafuttatásával
igényelhető. A ProFTPD FTPS tanúsítványa a szerver hosztnévre (`SERVER_HOSTNAME`) készül, külön
`dokypanel-ftp` certként, és a certbot megújításakor a deploy hook automatikusan átmásolja a
ProFTPD-hez.

### Szakaszok külön-külön

```bash
./installer/dokypanel-install.sh --config /etc/dokypanel/install.conf --stage stack
```

| Szakasz | Mit telepít / állít be |
|---|---|
| `base` | alaprendszer: csomagok, időzóna, RAM-arányos swap, biztonsági és tuning sysctl (BBR ha támogatott), LLMNR kikapcsolás, unattended-upgrades, fail2ban hardening (növekvő bantime, recidive), UFW (az `sshd -T` szerinti SSH-port, valamint 80/443), `dokypanel` user, könyvtárak, napi mentés timere (02:00) |
| `stack` | sury PHP 8.4/8.5, Apache + modulok + KeepAlive tuning, BIND, MariaDB (RAM-arányos buffer pool), ProFTPD, Postfix, Dovecot, Rspamd, ClamAV, Redis, Roundcube, certbot; UFW: FTP és DNS portok |
| `agent` | a hivatalos, SHA256-tal ellenőrzött Go toolchain telepítése, `dokypanel-agent` fordítása és systemd szolgáltatásként indítása, agent token |
| `panel` | panel alkalmazás (`/opt/dokypanel/panel`), `dokypanel` adatbázis, migrációk, admin fiók (csak ha még nincs felhasználó), phpMyAdmin 5.2.3 + SSO, ProFTPD SQL/FTPS, fail2ban `dokypanel-auth` jail, PHP-FPM pool, cron |
| `web` | panel vhost, TLS tanúsítvány (Let's Encrypt vagy önaláírt), ProFTPD FTPS Let's Encrypt tanúsítvány és megújítási hook, Apache/PHP biztonsági alapok, phpMyAdmin alias |
| `mail` | Postfix/Dovecot/Rspamd/Roundcube beállítás, mail tanúsítvány, webmail vhost, UFW levelező portok, fail2ban jail-ek |
| `migrate` | meglévő telepítések idempotens rendszerbeállítás-migrációi (`apply_existing_update_migrations()`); az önfrissítő is ezt futtatja a `web` és az `agent` szakasz között |

A szakaszok **idempotensek**: bármelyik újrafuttatható. A `panel` szakasz megőrzi az `APP_KEY`-t, az
adatbázis-jelszavakat, a szolgáltatásfiókokat, a phpMyAdmin/ProFTPD konfigurációt és a meglévő admin
fiókot (e-mail cím, jelszó, 2FA) – új admin csak akkor jön létre, ha még egyáltalán nincs felhasználó.

### Kód frissítése egy meglévő szerveren

```bash
git pull                                      # vagy az új csomag kicsomagolása
./installer/dokypanel-install.sh --config /etc/dokypanel/install.conf --stage agent
./installer/dokypanel-install.sh --config /etc/dokypanel/install.conf --stage panel
```

## 3. A telepítés után

- **Panel:** `https://<PANEL_HOST>` – a jelszó a telepítés végén a záró összegzésben egyszer
  megjelenik a képernyőn, és a belépési adatok elmentésre kerülnek a `/etc/dokypanel/credentials.txt`
  fájlba (csak root olvashatja). Első belépés után: jelszócsere, 2FA bekapcsolása (Beállítások).
- **Webmail:** `https://mail.<SERVER_HOSTNAME>/` (működik, amint van levelezési domain és postafiók).
- **Weboldalak, adatbázisok, DNS, levelezés, FTP:** a panel megfelelő menüpontjaiból hozhatók létre.
- **Levelezés DNS rekordok:** a Levelezés → domain oldal mutatja a szükséges rekordokat (MX, SPF,
  DKIM, DMARC) és a valós idejű DNS-ellenőrzést. Külső DNS-szolgáltatónál ezeket ott kell felvenni.
- **Biztonsági mentés:** napi automatikus mentés 02:00 körül (`dokypanel-backup.timer`), a panel
  „Biztonsági mentés” oldalán kézzel is indítható és visszaállítható.
- **Automatikus karbantartás:** naponta 03:30 körül (`dokypanel-maintenance.timer`): biztonsági mentés, ha
  frissíteni kell, csomagfrissítések, phpMyAdmin (5.x-en belül), utóellenőrzés és e-mail riport. A panel
  „Karbantartás” oldalán kikapcsolható, átidőzíthető, és ott láthatók az előzmények. A rendszer soha nem indul
  újra magától.
- **Frissítések:** a Debian és a Sury PHP biztonsági frissítéseit az `unattended-upgrades` naponta telepíti;
  a szerver soha nem indul újra magától. A maradék csomagfrissítést (előtte automatikus biztonsági mentéssel)
  és a phpMyAdmin frissítését a panel „Rendszerállapot” oldalán lehet indítani, utóellenőrzéssel; a
  phpMyAdmin hiba esetén automatikusan visszaáll a korábbi verzióra. A panel önfrissítése közben márkázott
  karbantartási oldal jelenik meg, amely a frissítés (vagy rollback) befejezése után automatikusan
  visszatölti az eredeti oldalt.
- **SSH:** a telepítő nem módosítja az SSH beállításait; a Rendszerállapot oldal jelzi, ha root- vagy
  jelszavas belépés engedélyezett.
- **Ideiglenes támogatási hozzáférés:** a Beállítások oldalon (alapból kikapcsolva) 1–12 órára
  nyitható egyszeri kulcsú SSH-hozzáférés diagnosztikához vagy javításhoz, jelszavas megerősítéssel;
  a panelen látható az aktív kapcsolat és a visszaszámláló, a megszakítás azonnali. A funkció nem
  módosítja a `root` `authorized_keys` fájlját, az `sshd_config`-ot vagy az UFW SSH-szabályát.

## Levelezés beüzemelése külső DNS-sel

A panel Levelezés oldalán a domain létrehozása után a „DNS ellenőrzés” kártya mutatja a hiányzó
rekordokat, a táblázatban pedig a felvenni szükséges pontos értékek vannak (másolás gombbal).
A levelezéshez a domain DNS-szolgáltatójánál (pl. Hetzner DNS) ez a négy rekord kell:

| Típus | Név | Érték |
|---|---|---|
| MX | `@` | `mail.<domain>` (a panelen megjelenő érték), prioritás 10 |
| TXT | `@` | `v=spf1 mx -all` |
| TXT | `_dmarc` | `v=DMARC1; p=none; rua=mailto:<cím>` |
| TXT | `dkim._domainkey` | `v=DKIM1; k=rsa; p=...` (a panelen másolható) |

Feltétel: a `mail.<domain>` A rekordja a szerver IPv4 címére mutasson, és a szerver PTR rekordja
egyezzen a szerver hosztnevével (Postfix HELO). A webmail és az IMAP/SMTP kliens címe a szerver
`mail.<szerver-host>` neve (ezen a néven van a tanúsítvány is). Ha a domain a panel BIND zónájában van,
a rekordokat a „BIND zóna frissítése” gomb írja be.

## Hibakeresés

- A telepítés naplója: `/var/log/dokypanel/install.log`.
- Ha egy szakasz elhasználódott, futtasd újra önmagában (`--stage ...`) – a hibaüzenet és a napló
  megmutatja az okot.
- A panel naplója: `/opt/dokypanel/panel/storage/logs/laravel.log`, az agent naplója:
  `journalctl -u dokypanel-agent`, a panelen: Naplók → Rendszernaplók.
- A panel, a webmail vagy a ProFTPD FTPS önaláírt tanúsítvánnyal fut? A panel Tanúsítványok oldalán
  látszik; a rendes tanúsítvány a DNS beállítása után a `web` (illetve `mail`) szakasz
  újrafuttatásával kérhető. A ProFTPD tanúsítványa a `web` szakasz futtatásakor, a `SERVER_HOSTNAME`
  névre készül (`dokypanel-ftp` cert), és a certbot timer automatikusan megújítja.

## Ellenőrzött telepítés (clean-room teszt)

A telepítő teljes folyamata végig van tesztelve egy tiszta Debian 13 konténerben (`debootstrap` +
`systemd-nspawn`, csak a git-tárból származó fájlokkal – `.env`, `vendor/` és adat nélkül –
`--skip-acme` kapcsolóval):

- mind a 13 szolgáltatás aktív, a panel, a weboldal és a webmail elérhető (önaláírt tanúsítvánnyal),
- weboldal (PHP 8.4 + FPM), adatbázis, DNS zóna és rekord (BIND), levelezési domain + postafiók +
  alias (SMTP 587 → IMAP 993, DKIM aláírással) és FTP (FTPS) létrehozása és működése a panelről,
- phpMyAdmin egyszeri bejelentkezés, biztonsági mentés, tűzfal-, rendszerállapot- és naplóoldalak,
- a `panel` szakasz újrafuttatása után is 1 admin és változatlan adatok (idempotencia),
- a konténer újraindítása után minden szolgáltatás és adat visszaállt.

A valódi Let's Encrypt igénylés nyilvános IP-t és a szerverre mutató DNS-t igényel; ez éles VPS-en
(másik gépen) az első telepítésnél ellenőrizhető.

## Ismert korlátok

- Támogatott rendszer: **Debian 13 (trixie)** (x86_64 vagy arm64). Más disztribúció nem támogatott.
- A levelezés és a tanúsítványok **IPv4**-re épülnek (a szervernek nyilvános IPv4 címe legyen).
- **Offsite mentés** nincs beépítve: a mentések a szerver lemezén készülnek (7 napos megőrzés).
  Külső másolat később rclone/restic alapon adható hozzá.
- A panel egy adminisztrátorra készült (nincs ügyfél/reseller kezelés).
- A telepítő a teljes szervert átállítja: tiszta, erre a célra szánt gépen használd.
- A **tiszta konténeres teszt** (debootstrap + systemd-nspawn) a telepítő teljes folyamatát lefedi
  `--skip-acme` mellett; a valódi Let's Encrypt igényléshez nyilvános IP és oda mutató DNS kell.
