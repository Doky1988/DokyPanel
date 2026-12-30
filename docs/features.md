# DokyPanel funkciók

A DokyPanel kezelőfelületén a szerver üzemeltetéséhez szükséges feladatok egy helyen elvégezhetők.
Az alábbiakban azok a funkciók szerepelnek, amelyeket a panel használata közben látni fogsz.

## Kezelőfelület

- A felület magyar nyelvű, és telefonon is használható. A menü tetején lévő gyorskereső
  (Ctrl+K) segít megtalálni az oldalakat és a beállítási részeket.
- Belépés e-mail címmel és jelszóval. Kétfaktoros hitelesítés (TOTP) és helyreállítási kódok
  kapcsolhatók be. „Emlékezz rám” esetén a 2FA-val megerősített eszköz 30 napig megbízható marad,
  a Beállításokban pedig látható és visszavonható.
- Az áttekintés oldalon látszik a processzor, a memória, a lemez és a hálózat terhelése, a legutóbbi
  műveletek, a tanúsítványok és a telepített alkalmazások verziója.
- A Rendszerállapot oldalon biztonsági ellenőrzőlista, szolgáltatásállapotok, tanúsítványok és
  frissítési információk vannak.
- A naplók oldalon a műveletek naplója kereshető, a rendszernaplók pedig szolgáltatásonként
  olvashatók.
- A Beállítások füles felépítésű: külön része van a fióknak, a biztonságnak, a mobilalkalmazásnak,
  a rendszerinformációknak és a támogatási hozzáférésnek.
- Az űrlapok mobilbarát panelen nyílnak meg, hiba esetén a mező mellett magyar hibaüzenet jelenik meg.

## Weboldalak és domainek

- Minden weboldal saját rendszerfelhasználóval, PHP-FPM pool-lal és Apache virtuális hoszttal fut.
- A PHP 8.4 és a PHP 8.5 oldalanként választható.
- Alias domainek adhatók hozzá, a weboldal letiltható, újra engedélyezhető vagy törölhető.
- Let’s Encrypt tanúsítvány igényelhető, amelyet a certbot automatikusan megújít. HTTPS esetén a HTTP
  forgalom átirányítódik.
- A weboldal gyökere a `/var/www/<domain>/public` mappa.

## Adatbázisok

- MariaDB adatbázis és saját felhasználó hozható létre, a jelszó később is módosítható.
- Az adatbázis SQL fájlként letölthető és törölhető.
- A phpMyAdmin külön jelszó nélkül, a panelből nyitható meg.

## DNS

- BIND zónák és rekordok kezelhetők: A, AAAA, CNAME, MX, NS, TXT, SPF, DKIM, DMARC, CAA.
- A panel minden módosítás előtt ellenőrzi a zónát. Ha az ellenőrzés hibát talál, a korábbi beállítás
  marad érvényben.

## Levelezés

- Levelezési domainek, postafiókok, aliasok és catch-all címek kezelhetők.
- A panel domainenként DKIM kulcsot generál, és kimutatja a szükséges MX, SPF, DKIM és DMARC
  rekordokat.
- A postafiókokhoz kvóta, jelszó, aktív állapot és automatikus válasz állítható be. A kvótát a
  Dovecot kényszeríti ki.
- A levelezési DNS rekordok állapota a Levelezés oldalon ellenőrizhető. Ha a domain a panel BIND
  zónájában van, a rekordok egy gombbal beírhatók.
- A webmail a Roundcube, a levélküldést és fogadást a Postfix, a Dovecot, a Rspamd és a ClamAV végzi.

## FTP

- Az FTP fiókok FTPS-sel használhatók. A fiók a kiválasztott weboldal `public/` mappájába van zárva.
- A passzív kapcsolatokhoz használt porttartományt és a tanúsítványt a panel kezeli.

## Biztonság és karbantartás

- A tűzfal szabályai a panelről kezelhetők. Az SSH portját védő szabály nem törölhető, és a tűzfal
  innen nem kapcsolható ki.
- A belépési próbálkozásokat a fail2ban és a panel naplózása is figyeli. A műveletek bekerülnek a
  műveleti naplóba. A kétfaktoros kódok és a helyreállítási kódok csak egyszer használhatók, a
  bejelentkezési folyamat rövid ideig érvényes, a jelszópróbálkozások pedig korlátozottak.
- A panel kijelentkezésekor a phpMyAdmin munkamenet is megszűnik, és a megbízható eszközök tokenje
  minden használatkor kicserélődik a változatlan lejárati idő mellett.
- A panel naponta biztonsági mentést készít. A mentésből az adatbázisok, weboldalak, levelezés vagy
  konfigurációk külön-külön is visszaállíthatók.
- A csomagfrissítések automatikusan települnek, az új függőséget igénylő biztonsági frissítésekkel
  együtt, de a szerver nem indul újra magától. A kézi frissítés a Rendszerállapot oldalon indítható,
  előtte mentés készül, hiba esetén pedig visszaáll az előző állapot.
- A phpMyAdmin és a Roundcube a panelről frissíthető, szintén mentéssel és automatikus
  visszaállítással.
- A Rendszerállapot oldal mutatja az agentet fordító Go verzióját, jelzi, ha az már nem támogatott,
  és egy rövid útmutató összefoglalja, mi frissül automatikusan, mi indítható a panelről, és mi kér
  kézi lépést.
- Az automatikus karbantartás időpontja, értesítési címe és a futásáról szóló e-mail a Karbantartás
  oldalon állítható be.
- A panel saját magát is frissíti a GitHubon közzétett kiadásokból. Frissítés közben karbantartási
  képernyő látszik, és ha valami hiba történik, a régi verzió áll vissza.
- Szükség esetén ideiglenes támogatási hozzáférés nyitható. A hozzáférés jelszóval indítható,
  bármikor megszakítható, és lejárat után automatikusan megszűnik. A csatlakozási csomag rögzített
  hostkulcsot tartalmaz, a visszavonás pedig csak akkor fejeződik be, ha minden folyamat leállt.
