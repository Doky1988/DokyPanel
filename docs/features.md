# DokyPanel funkciók

Ez a dokumentum a DokyPanel felhasználói funkcióit foglalja össze. A telepítés részletei a
[docs/install.md](install.md) fájlban találhatók.

## Felület és kezelés

- Magyar nyelvű, reszponzív adminisztrációs felület mobil- és asztali nézettel.
- Bejelentkezés e-mail címmel és jelszóval, kétfaktoros hitelesítés (TOTP + helyreállítási kódok),
  jelszócsere és belépési e-mail módosítása.
- Dashboard: rendszerterhelés, memória, lemez, hálózati forgalom, legutóbbi műveletek,
  tanúsítványok, valamint az alkalmazások verziói és frissítésjelzései.
- Rendszerállapot: biztonsági ellenőrzőlista, szolgáltatások, tanúsítványok, levelezési sor,
  frissítések és mentések állapota.
- Naplók: kereshető műveleti napló és rendszernapló nézet a főbb szolgáltatásokhoz.
- Beállítások: fiókadatok, 2FA, PWA telepítés és támogatási hozzáférés.
- Csúszópaneles létrehozó űrlapok, kártyás táblázatok mobilon, magyar validációs üzenetek.
- Telepíthető webalkalmazás (PWA) offline képernyővel.

## Weboldalak és tárhely

- Weboldalak saját rendszerfelhasználóval, PHP-FPM pool-lal és Apache virtuális hoszttal.
- PHP 8.4 és PHP 8.5 oldalanként választható.
- Alias domainek, engedélyezés/letiltás, törlés és kezdőoldal.
- Let’s Encrypt tanúsítvány igénylés, automatikus megújítás és HTTPS-re irányítás.
- `.htaccess` támogatás biztonsági korlátozásokkal.

## Adatbázisok

- MariaDB adatbázis és saját felhasználó, jelszócsere, SQL mentés letöltése és törlés.
- phpMyAdmin egyszeri bejelentkezéssel, elkülönített futtatással.

## DNS

- BIND zónák és rekordok kezelése (A, AAAA, CNAME, MX, NS, TXT, SPF, DKIM, DMARC, CAA).
- Zónaellenőrzés minden módosítás előtt, hiba esetén automatikus visszaállítás.

## Levelezés

- Levelezési domainek, postafiókok, aliasok és catch-all kezelése.
- DKIM kulcs generálása, SPF/DKIM/DMARC rekordok kimutatása és valós idejű DNS-ellenőrzés.
- Postfix, Dovecot, Rspamd és ClamAV háttér, Roundcube webmail.
- Automatikus válasz postafiókonként, webmail jelszócsere és spamkezelés.

## FTP

- Kötelező FTPS, virtuális FTP fiókok a weboldal `public/` mappájába zárva.
- Passzív porttartomány és automatikusan kezelt tanúsítvány.

## Biztonság

- UFW tűzfal kezelése a panelről, védett SSH-szabállyal.
- Kétfaktoros hitelesítés, belépés-korlátozás, fail2ban és naplózás.
- Opcionális, ideiglenes támogatási hozzáférés jelszavas indítással, azonnali megszakítással és
  automatikus lejárattal.
- Izolált weboldalak és szolgáltatások, biztonsági HTTP-fejlécek, aláírt önfrissítés.

## Mentés és frissítés

- Napi automatikus biztonsági mentés, megőrzés és részleges visszaállítás a panelről.
- Automatikus biztonsági frissítések, automatikus újraindítás nélkül.
- Kézi csomagfrissítés, valamint phpMyAdmin és Roundcube frissítés mentéssel és automatikus
  visszaállítással hiba esetén.
- Ütemezhető automatikus karbantartás e-mail riporttal és előzményekkel.
- Panel önfrissítés aláírt kiadási csomagból, automatikus visszaállítással és karbantartási
  képernyővel.
