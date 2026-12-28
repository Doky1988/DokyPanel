package main

import (
	"encoding/json"
	"errors"
	"fmt"
	"html"
	"net/http"
	"os"
	"os/user"
	"path/filepath"
	"strconv"
	"strings"
	"sync"
	"syscall"
	"time"
)

const sitesBase = "/var/www"
const acmeWebroot = "/var/lib/acme"

var supportedPHPVersions = map[string]bool{"8.4": true, "8.5": true}

// A weboldalak fájlrendszer-műveletei és az egyszeri biztonsági migráció
// ugyanazon a záron futnak, hogy a migráció alatt ne indulhasson párhuzamos apply.
var siteFSMu sync.Mutex

var (
	siteIsolationMarker      = "/var/lib/dokypanel/site-isolation-v2"
	siteVhostHardeningMarker = "/var/lib/dokypanel/site-vhost-hardening-v2"
	siteVhostDir             = "/etc/apache2/sites-available"

	siteWWWIDs = func() (uid, gid int, err error) {
		u, err := user.Lookup("www-data")
		if err != nil {
			return 0, 0, err
		}
		uid, _ = strconv.Atoi(u.Uid)
		gid, _ = strconv.Atoi(u.Gid)
		if uid <= 0 || gid <= 0 {
			return 0, 0, fmt.Errorf("érvénytelen www-data azonosító")
		}
		return uid, gid, nil
	}
	siteSetfacl = func(args ...string) (string, error) {
		return runCmd(30*time.Second, "setfacl", args...)
	}
	siteChgrp = func(args ...string) (string, error) {
		return runCmd(60*time.Second, "chgrp", args...)
	}
	siteFind = func(args ...string) (string, error) {
		return runCmd(60*time.Second, "find", args...)
	}
	siteApacheConfigTest = func() (string, error) {
		return runCmd(20*time.Second, "apache2ctl", "configtest")
	}
	siteApacheReload = func() error {
		_, err := runCmd(30*time.Second, "systemctl", "reload", "apache2")
		return err
	}
	siteApacheRestart = func() error {
		_, err := runCmd(30*time.Second, "systemctl", "restart", "apache2")
		return err
	}
	siteFPMRestart = func(version string) error {
		_, err := runCmd(30*time.Second, "systemctl", "restart", "php"+version+"-fpm")
		return err
	}
)

type SitePayload struct {
	ID         int      `json:"id"`
	Domain     string   `json:"domain"`
	Aliases    []string `json:"aliases"`
	PHPVersion string   `json:"php_version"`
	User       string   `json:"user"`
	Home       string   `json:"home"`
	Enabled    bool     `json:"enabled"`
	SSL        bool     `json:"ssl"`
}

func siteSocketPath(id int, php string) string {
	return fmt.Sprintf("/run/php/dokypanel-site-%d-%s.sock", id, strings.ReplaceAll(php, ".", ""))
}
func sitePoolPath(id int, php string) string {
	return fmt.Sprintf("/etc/php/%s/fpm/pool.d/dokypanel-site-%d.conf", php, id)
}
func siteVhostPath(id int) string {
	return fmt.Sprintf("/etc/apache2/sites-available/dokypanel-site-%d.conf", id)
}
func siteEnabledPath(id int) string {
	return fmt.Sprintf("/etc/apache2/sites-enabled/dokypanel-site-%d.conf", id)
}
func siteLogPath(id int) (string, string) {
	return fmt.Sprintf("/var/log/apache2/dokypanel-site-%d.error.log", id), fmt.Sprintf("/var/log/apache2/dokypanel-site-%d.access.log", id)
}

func (p SitePayload) validate() error {
	if p.ID < 1 || p.ID > 99999 {
		return fmt.Errorf("érvénytelen oldal azonosító")
	}
	if !validDomain(p.Domain) {
		return fmt.Errorf("érvénytelen domain: %s", p.Domain)
	}
	if !userRe.MatchString(p.User) {
		return fmt.Errorf("érvénytelen felhasználónév")
	}
	if p.Home != sitesBase+"/"+p.Domain {
		return fmt.Errorf("érvénytelen könyvtár")
	}
	if !supportedPHPVersions[p.PHPVersion] {
		return fmt.Errorf("nem támogatott PHP verzió: %s", p.PHPVersion)
	}
	seen := map[string]bool{p.Domain: true}
	for _, a := range p.Aliases {
		a = strings.ToLower(strings.TrimSpace(a))
		if !validDomain(a) {
			return fmt.Errorf("érvénytelen alias domain: %s", a)
		}
		if seen[a] {
			return fmt.Errorf("duplikált domain vagy alias: %s", a)
		}
		seen[a] = true
	}
	return nil
}

func lookupUIDGID(username string) (int, int, error) {
	u, err := user.Lookup(username)
	if err != nil {
		return 0, 0, err
	}
	uid, _ := strconv.Atoi(u.Uid)
	gid, _ := strconv.Atoi(u.Gid)
	return uid, gid, nil
}

// ensureSiteUser creates the system user of a website (if missing), sets its home
// and shell, and makes sure www-data is NOT a member of its group. Apache access
// is granted only to the public/ directory via group ownership and the home ACL.
func ensureSiteUser(username, home string) error {
	if _, err := runCmd(10*time.Second, "id", username); err != nil {
		if out, err := runCmd(20*time.Second, "useradd", "--user-group", "--home-dir", home, "--shell", "/usr/sbin/nologin", "--no-create-home", username); err != nil {
			return fmt.Errorf("a felhasználó létrehozása sikertelen: %s", out)
		}
	} else {
		_, _ = runCmd(10*time.Second, "usermod", "-d", home, "-s", "/usr/sbin/nologin", username)
	}
	if _, err := removeGroupMember(username, "www-data"); err != nil {
		return fmt.Errorf("a www-data eltávolítása a(z) %s csoportból sikertelen: %v", username, err)
	}
	return nil
}

// removeGroupMember removes a supplementary group membership. It returns true
// when www-data was actually a member before the call.
func removeGroupMember(group, member string) (bool, error) {
	out, err := runCmd(10*time.Second, "gpasswd", "-d", member, group)
	if err == nil {
		return true, nil
	}
	// A gpasswd nem nulla kóddal tér vissza, ha a tag eleve nem volt a csoportban.
	if groups, gerr := runCmd(5*time.Second, "id", "-nG", member); gerr == nil {
		for _, g := range strings.Fields(groups) {
			if g == group {
				return false, fmt.Errorf("%v: %s", err, strings.TrimSpace(out))
			}
		}
		return false, nil
	}
	return false, fmt.Errorf("%v: %s", err, strings.TrimSpace(out))
}

func openDirAt(parentFD int, name string, mode os.FileMode) (int, error) {
	flags := syscall.O_RDONLY | syscall.O_DIRECTORY | syscall.O_NOFOLLOW | syscall.O_CLOEXEC
	fd, err := syscall.Openat(parentFD, name, flags, 0)
	if err == nil {
		return fd, nil
	}
	if !errors.Is(err, syscall.ENOENT) {
		return -1, err
	}
	if err := syscall.Mkdirat(parentFD, name, uint32(mode.Perm())); err != nil && !errors.Is(err, syscall.EEXIST) {
		return -1, err
	}
	return syscall.Openat(parentFD, name, flags, 0)
}

func setDirPermsFD(fd, uid, gid int, mode uint32) error {
	if err := syscall.Fchown(fd, uid, gid); err != nil {
		return err
	}
	return syscall.Fchmod(fd, mode)
}

func ensureSiteDirs(username, home, domain string) error {
	uid, gid, err := lookupUIDGID(username)
	if err != nil {
		return fmt.Errorf("a felhasználó nem található: %v", err)
	}
	wwwUID, wwwGID, err := siteWWWIDs()
	if err != nil {
		return fmt.Errorf("a www-data felhasználó nem található: %v", err)
	}
	return ensureSiteDirsWithIDs(sitesBase, home, domain, uid, gid, wwwUID, wwwGID)
}

// ensureSiteDirsWithIDs prepares a website directory tree without ever following
// a symbolic link below the site home. The site user owns the home and public/
// trees, so any path-based chmod/chown here would be a root-escalation vector.
// Apache (www-data) only gets traverse access on home via ACL and read access to
// public/ through directory ownership (setgid public/ group www-data).
func ensureSiteDirsWithIDs(base, home, domain string, uid, gid, wwwUID, wwwGID int) error {
	base = filepath.Clean(base)
	home = filepath.Clean(home)
	if !validDomain(domain) || home != filepath.Join(base, domain) {
		return fmt.Errorf("érvénytelen weboldal könyvtár")
	}
	if fi, err := os.Lstat(base); err != nil {
		if !errors.Is(err, os.ErrNotExist) {
			return err
		}
		if err := os.MkdirAll(base, 0755); err != nil {
			return err
		}
	} else if fi.Mode()&os.ModeSymlink != 0 || !fi.IsDir() {
		return fmt.Errorf("a weboldalak gyökérkönyvtára nem szabályos könyvtár: %s", base)
	}
	if err := os.Chmod(base, 0755); err != nil {
		return err
	}

	baseFD, err := syscall.Open(base, syscall.O_RDONLY|syscall.O_DIRECTORY|syscall.O_NOFOLLOW|syscall.O_CLOEXEC, 0)
	if err != nil {
		return fmt.Errorf("a weboldalak gyökérkönyvtára nem nyitható meg: %v", err)
	}
	defer syscall.Close(baseFD)

	homeFD, err := openDirAt(baseFD, domain, 0750)
	if err != nil {
		return fmt.Errorf("a(z) %s weboldal könyvtára symlink vagy nem hozható létre: %v", domain, err)
	}
	defer syscall.Close(homeFD)
	if err := setDirPermsFD(homeFD, uid, gid, 0750); err != nil {
		return fmt.Errorf("a weboldal home könyvtárának beállítása sikertelen: %v", err)
	}

	publicFD, err := openDirAt(homeFD, "public", 0755)
	if err != nil {
		return fmt.Errorf("a(z) %s public könyvtára symlink vagy nem hozható létre: %v", domain, err)
	}
	defer syscall.Close(publicFD)

	logsFD, err := openDirAt(homeFD, "logs", 0750)
	if err != nil {
		return fmt.Errorf("a(z) %s logs könyvtára symlink vagy nem hozható létre: %v", domain, err)
	}
	defer syscall.Close(logsFD)
	if err := setDirPermsFD(logsFD, uid, gid, 0750); err != nil {
		return fmt.Errorf("a weboldal logs könyvtárának beállítása sikertelen: %v", err)
	}

	// public/: owner = site user, group = www-data, setgid so new files/subdirs
	// created by PHP/FTP inherit the www-data group and remain readable by Apache.
	if err := syscall.Fchown(publicFD, uid, wwwGID); err != nil {
		return fmt.Errorf("a public könyvtár tulajdonjogának beállítása sikertelen: %v", err)
	}
	if err := syscall.Fchmod(publicFD, 0755|syscall.S_ISGID); err != nil {
		return fmt.Errorf("a public könyvtár jogosultságának beállítása sikertelen: %v", err)
	}

	// /proc/<pid>/fd/<fd>/. anchors the following operations to the already
	// opened directory inode; the child traversal is physical (-P / find default)
	// so a symlink planted by the site user is never followed as root.
	homeRef := fmt.Sprintf("/proc/%d/fd/%d/.", os.Getpid(), homeFD)
	publicRef := fmt.Sprintf("/proc/%d/fd/%d/.", os.Getpid(), publicFD)

	if out, err := siteSetfacl("-m", fmt.Sprintf("u:%d:--x", wwwUID), homeRef); err != nil {
		return fmt.Errorf("a weboldal Apache átjárásának beállítása sikertelen: %s", lastLines(out, 3))
	}
	if out, err := siteChgrp("-R", "-P", strconv.Itoa(wwwGID), publicRef); err != nil {
		return fmt.Errorf("a public könyvtár csoportjának beállítása sikertelen: %s", lastLines(out, 3))
	}
	if out, err := siteFind(publicRef, "-type", "d", "-exec", "chmod", "g+s", "{}", "+"); err != nil {
		return fmt.Errorf("a public alkönyvtárak setgid beállítása sikertelen: %s", lastLines(out, 3))
	}

	// Starter page, only when the webroot has no index file yet. O_EXCL|O_NOFOLLOW
	// prevents overwriting or following a symlink planted by the site user.
	flags := syscall.O_WRONLY | syscall.O_CREAT | syscall.O_EXCL | syscall.O_NOFOLLOW | syscall.O_CLOEXEC
	fd, err := syscall.Openat(publicFD, "index.html", flags, 0644)
	if err == nil {
		f := os.NewFile(uintptr(fd), "index.html")
		_, werr := f.WriteString(starterPageHTML(domain))
		cerr := f.Chown(uid, gid)
		merr := f.Chmod(0644)
		closeErr := f.Close()
		if werr != nil || cerr != nil || merr != nil || closeErr != nil {
			return fmt.Errorf("a kezdőoldal létrehozása sikertelen")
		}
	} else if !errors.Is(err, syscall.EEXIST) && !errors.Is(err, syscall.ELOOP) {
		return fmt.Errorf("a kezdőoldal ellenőrzése sikertelen: %v", err)
	}
	return nil
}

const starterLogoSVG = `<svg class="%s" viewBox="0 0 64 64" aria-hidden="true" focusable="false"><defs><linearGradient id="%s" x1="4" y1="4" x2="60" y2="60" gradientUnits="userSpaceOnUse"><stop offset="0" stop-color="#0f9488"/><stop offset=".48" stop-color="#14b8a6"/><stop offset="1" stop-color="#22d3ee"/></linearGradient></defs><rect width="64" height="64" rx="15" fill="url(#%s)"/><path fill="#fff" d="M13.8 15.6c.3-1.6 1.6-2.7 3.2-2.7l14.4-.4c13.2 0 21.4 7.3 21.4 18.4 0 11.5-8.2 19.1-21.4 19.1H17.2c-1.7 0-2.6-1.5-1.6-2.8l4.2-4.9h11.9c7.7-.2 12.1-4.2 12.2-11.2.1-6.7-4.1-11.1-11.9-11.1l-14.5 1.4c-1.8.2-3-1.1-2.7-2.8Z"/><path fill="#fff" d="M18.3 24.6c.2-1.4 1.3-2.4 2.8-2.5l4.4-.2c1.5 0 2.4 1.1 2.1 2.6l-3.7 17.5c-.3 1.5-1.7 2.5-3.2 2.5h-2.5c-1.5 0-2.5-1.3-2.1-2.7l2.2-17.2Z"/><circle cx="39.2" cy="20.9" r="3" fill="#0f9488"/></svg>`

const starterPageTemplate = `<!doctype html>
<html lang="hu">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light dark">
<meta name="theme-color" content="#f5f7fb">
<title>__DOMAIN__ – DokyPanel</title>
<style>
*{box-sizing:border-box}
body{margin:0;min-height:100vh;min-height:100dvh;font-family:Inter,ui-sans-serif,system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif;color:#0f172a;background:#f5f7fb;display:grid;place-items:center;padding:clamp(1rem,4vw,2rem);position:relative;overflow-x:hidden}
body::before{content:"";position:fixed;inset:0;background:radial-gradient(60rem 40rem at 50% -10%,rgba(20,184,166,.24),transparent 65%),radial-gradient(30rem 30rem at 100% 100%,rgba(34,211,238,.12),transparent 70%);pointer-events:none}
body::after{content:"";position:fixed;inset:0;background-image:radial-gradient(rgba(13,148,136,.16) 1px,transparent 1px);background-size:1.25rem 1.25rem;-webkit-mask-image:linear-gradient(180deg,rgba(0,0,0,.55),transparent 60%);mask-image:linear-gradient(180deg,rgba(0,0,0,.55),transparent 60%);pointer-events:none}
.card{position:relative;width:min(34rem,100%);background:rgba(255,255,255,.94);border:1px solid #e6eaf2;border-radius:1.5rem;box-shadow:0 1.5rem 4rem -2rem rgba(15,23,42,.28),0 .125rem .5rem rgba(15,23,42,.04);padding:clamp(1.5rem,5vw,2.75rem);text-align:center;backdrop-filter:blur(.5rem)}
.brand{display:flex;align-items:center;justify-content:center;gap:.875rem;text-align:left;margin-bottom:1rem}
.mark{width:3.5rem;height:3.5rem;border-radius:.9rem;box-shadow:0 .625rem 1.5rem -.5rem rgba(20,184,166,.55);flex:0 0 auto}
.brand-name{font-size:clamp(1.5rem,3vw,1.75rem);font-weight:800;letter-spacing:-.02em;line-height:1.05;color:#0b1220}
.brand-sub{font-size:.8125rem;color:#64748b;margin-top:.25rem;letter-spacing:.02em}
.status{display:inline-flex;align-items:center;gap:.5rem;padding:.4rem .85rem;border-radius:999rem;background:#ecfdf5;border:1px solid #a7f3d0;color:#047857;font-size:.8125rem;font-weight:600}
.dot{width:.5rem;height:.5rem;border-radius:50%;background:#22c55e;box-shadow:0 0 0 .2rem rgba(34,197,94,.16)}
h1{font-size:clamp(2rem,7vw,3rem);line-height:1.05;letter-spacing:-.03em;font-weight:800;color:#0b1220;margin:1.25rem 0 .75rem;overflow-wrap:anywhere}
.lead{margin:0 auto 1.75rem;max-width:26rem;color:#64748b;font-size:clamp(.875rem,2.4vw,.95rem);line-height:1.55}
code{font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:.88em;background:#eef2f7;color:#0f172a;padding:.12rem .35rem;border-radius:.375rem}
.steps{list-style:none;margin:0;padding:0;display:grid;gap:.75rem;text-align:left}
.step{display:grid;grid-template-columns:auto minmax(0,1fr);align-items:center;gap:.875rem;padding:.85rem .95rem;border:1px solid #e6eaf2;border-radius:1rem;background:#fff;box-shadow:0 .25rem 1rem -.75rem rgba(15,23,42,.18)}
.tile{width:2.75rem;height:2.75rem;border-radius:.8rem;background:#e6fbf8;color:#0d9488;display:grid;place-items:center;flex:0 0 auto}
.tile svg{width:1.35rem;height:1.35rem;fill:none;stroke:currentColor;stroke-width:2;stroke-linecap:round;stroke-linejoin:round}
.step-title{font-size:.9rem;font-weight:700;color:#0f172a;line-height:1.25}
.step-desc{font-size:.78125rem;color:#64748b;line-height:1.45;margin-top:.15rem}
.panel-link{display:inline-flex;align-items:center;gap:.35rem;margin-top:.45rem;color:#0d9488;font-weight:600;font-size:.78125rem;text-decoration:none;border-bottom:1px solid rgba(13,148,136,.35);padding-bottom:.05rem}
.panel-link:hover{color:#0f766e;border-color:currentColor}
footer{margin-top:1.75rem;padding-top:1.1rem;border-top:1px solid #e6eaf2;display:flex;align-items:center;justify-content:center;gap:.5rem;flex-wrap:wrap;color:#94a3b8;font-size:.71875rem;line-height:1.4}
.mini{width:1.15rem;height:1.15rem;border-radius:.32rem;flex:0 0 auto}
@media (prefers-color-scheme:dark){
html{color-scheme:dark}
body{background:#07111f;color:#e2e8f0}
body::before{background:radial-gradient(60rem 40rem at 50% -10%,rgba(20,184,166,.18),transparent 65%),radial-gradient(30rem 30rem at 100% 100%,rgba(34,211,238,.08),transparent 70%)}
body::after{background-image:radial-gradient(rgba(94,234,212,.12) 1px,transparent 1px)}
.card{background:rgba(15,27,45,.94);border-color:#1e293b;box-shadow:0 1.5rem 4rem -2rem rgba(0,0,0,.7)}
.brand-name,h1,.step-title{color:#f8fafc}
.brand-sub,.lead,.step-desc{color:#94a3b8}
.status{background:rgba(16,185,129,.14);border-color:rgba(52,211,153,.35);color:#6ee7b7}
code{background:#1e293b;color:#e2e8f0}
.step{background:#132238;border-color:#1e293b;box-shadow:none}
.tile{background:rgba(20,184,166,.16);color:#5eead4}
.panel-link{color:#5eead4;border-color:rgba(94,234,212,.35)}
footer{border-color:#1e293b;color:#64748b}
}
@media (max-width:26rem){
.step{padding:.75rem;gap:.625rem}
.tile{width:2.35rem;height:2.35rem;border-radius:.7rem}
.brand{gap:.625rem;margin-bottom:.875rem}
.mark{width:3rem;height:3rem}
}
</style>
</head>
<body>
<main class="card">
  <header class="brand">
    __LOGO__
    <div><div class="brand-name">DokyPanel</div><div class="brand-sub">Webtárhely</div></div>
  </header>
  <div class="status"><span class="dot"></span>A weboldal elkészült</div>
  <h1>__DOMAIN__</h1>
  <p class="lead">Ez a weboldal már a <strong>DokyPanel</strong> szerverén fut. Töltsd fel a tartalmat a <code>public/</code> könyvtárba.</p>
  <ul class="steps">
    <li class="step">
      <span class="tile"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 16V4m0 0L7.5 8.5M12 4l4.5 4.5"/><path d="M4 16v2.5A1.5 1.5 0 0 0 5.5 20h13a1.5 1.5 0 0 0 1.5-1.5V16"/></svg></span>
      <div><div class="step-title">Fájlok feltöltése</div><div class="step-desc">FTP/FTPS kapcsolattal a <code>public/</code> könyvtárba.</div></div>
    </li>
    <li class="step">
      <span class="tile"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="5" y="10" width="14" height="10" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3M12 14v2.5"/></svg></span>
      <div><div class="step-title">HTTPS</div><div class="step-desc">Let’s Encrypt tanúsítvány a panelről.</div></div>
    </li>
    <li class="step">
      <span class="tile"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h9M17 7h3M4 12h3M11 12h9M4 17h11M19 17h1"/><circle cx="15" cy="7" r="2"/><circle cx="9" cy="12" r="2"/><circle cx="17" cy="17" r="2"/></svg></span>
      <div><div class="step-title">Kezelés</div><div class="step-desc">Minden beállítás a DokyPanelban.</div>__PANEL_CTA__</div>
    </li>
  </ul>
  <footer>__MINI_LOGO__<span>DokyPanel · A weboldal elkészítve · __YEAR__</span></footer>
</main>
</body>
</html>
`

// starterPageHTML returns the self-contained DokyPanel starter page of a new website.
func starterPageHTML(domain string) string {
	esc := html.EscapeString(domain)
	logo := fmt.Sprintf(starterLogoSVG, "mark", "dpLogoGrad", "dpLogoGrad")
	mini := fmt.Sprintf(starterLogoSVG, "mini", "dpMiniGrad", "dpMiniGrad")
	cta := ""
	if host := strings.TrimSpace(panelHost()); host != "" {
		cta = fmt.Sprintf(` <a class="panel-link" href="https://%s">DokyPanel megnyitása <span aria-hidden="true">→</span></a>`, html.EscapeString(host))
	}
	return strings.NewReplacer(
		"__DOMAIN__", esc,
		"__LOGO__", logo,
		"__MINI_LOGO__", mini,
		"__PANEL_CTA__", cta,
		"__YEAR__", strconv.Itoa(time.Now().Year()),
	).Replace(starterPageTemplate)
}

// A régi kezdőoldal pontos azonosítói: csak az ilyen, még érintetlen
// kezdőoldalakat cseréljük le az agent frissítésekor.
const (
	legacyStarterBrandCSS = `.brand{display:inline-flex;align-items:center;gap:.875rem;text-align:left;margin-bottom:1.5rem}`
	legacyStarterFooter   = `DokyPanel · A weboldal elkészítve · `
)

func isLegacyStarterPage(data []byte) bool {
	s := string(data)
	return strings.Contains(s, legacyStarterBrandCSS) &&
		strings.Contains(s, legacyStarterFooter) &&
		strings.Contains(s, "A weboldal elkészült")
}

func replaceFileKeepingOwner(path string, data []byte, perm os.FileMode, uid, gid int) error {
	dir := filepath.Dir(path)
	tmp, err := os.CreateTemp(dir, ".starter-*.tmp")
	if err != nil {
		return err
	}
	tmpName := tmp.Name()
	defer os.Remove(tmpName)
	if _, err := tmp.Write(data); err != nil {
		_ = tmp.Close()
		return err
	}
	if err := tmp.Chmod(perm); err != nil {
		_ = tmp.Close()
		return err
	}
	if err := tmp.Chown(uid, gid); err != nil {
		_ = tmp.Close()
		return err
	}
	if err := tmp.Close(); err != nil {
		return err
	}
	return os.Rename(tmpName, path)
}

// upgradeStarterPages frissíti a korábbi DokyPanel kezdőoldalakat az új
// sablonra. A saját tartalmú vagy módosított index.html fájlokhoz nem nyúl,
// és szimbolikus linkeket sem követ.
func upgradeStarterPages(base string) int {
	entries, err := os.ReadDir(base)
	if err != nil {
		return 0
	}
	upgraded := 0
	for _, e := range entries {
		if !e.IsDir() || !validDomain(e.Name()) {
			continue
		}
		home := filepath.Join(base, e.Name())
		publicDir := filepath.Join(home, "public")
		pfi, err := os.Lstat(publicDir)
		if err != nil || !pfi.IsDir() {
			continue
		}
		idx := filepath.Join(publicDir, "index.html")
		fi, err := os.Lstat(idx)
		if err != nil || !fi.Mode().IsRegular() {
			continue
		}
		st, ok := fi.Sys().(*syscall.Stat_t)
		if !ok {
			continue
		}
		data, err := os.ReadFile(idx)
		if err != nil || !isLegacyStarterPage(data) {
			continue
		}
		if err := replaceFileKeepingOwner(idx, []byte(starterPageHTML(e.Name())), fi.Mode().Perm(), int(st.Uid), int(st.Gid)); err != nil {
			continue
		}
		upgraded++
	}
	return upgraded
}

func systemMemoryMB() int {
	data, err := os.ReadFile("/proc/meminfo")
	if err != nil {
		return 1024
	}
	for _, line := range strings.Split(string(data), "\n") {
		if strings.HasPrefix(line, "MemTotal:") {
			fields := strings.Fields(line)
			if len(fields) >= 2 {
				if kb, err := strconv.Atoi(fields[1]); err == nil && kb > 0 {
					return kb / 1024
				}
			}
		}
	}
	return 1024
}

// phpMaxChildrenForRAM adja a weboldal PHP-FPM pooljának alap pm.max_children értékét.
func phpMaxChildrenForRAM(memMB int) int {
	switch {
	case memMB <= 2048:
		return 3
	case memMB <= 4096:
		return 5
	case memMB <= 8192:
		return 6
	case memMB <= 16384:
		return 8
	default:
		return 10
	}
}

func sitePoolTemplate(p SitePayload, maxChildren int) string {
	docroot := filepath.Join(p.Home, "public")
	socket := siteSocketPath(p.ID, p.PHPVersion)
	startServers, maxSpare := 1, 2
	return fmt.Sprintf(`; DokyPanel által kezelt PHP-FPM pool – ne szerkeszd kézzel.
[dokypanel-site-%d]
user = %s
group = %s
listen = %s
listen.owner = %s
listen.group = www-data
listen.mode = 0660

pm = dynamic
pm.max_children = %d
pm.start_servers = %d
pm.min_spare_servers = 1
pm.max_spare_servers = %d
pm.max_requests = 500

chdir = %s
php_admin_value[open_basedir] = %s:/tmp:/usr/share/php
php_admin_value[upload_tmp_dir] = /tmp
php_admin_value[session.save_path] = /tmp
php_admin_value[error_log] = %s
php_admin_flag[log_errors] = on
php_admin_flag[display_errors] = off
php_admin_value[memory_limit] = 1G
php_admin_value[upload_max_filesize] = 512M
php_admin_value[post_max_size] = 550M
php_admin_value[max_execution_time] = 300
php_admin_value[max_input_time] = 300
php_admin_value[max_input_vars] = 5000
php_admin_flag[expose_php] = off
`, p.ID, p.User, p.User, socket, p.User, maxChildren, startServers, maxSpare, docroot, p.Home, filepath.Join(p.Home, "logs", "php-error.log"))
}

func siteVhostTemplate(p SitePayload) string {
	docroot := filepath.Join(p.Home, "public")
	errLog, accLog := siteLogPath(p.ID)
	aliases := ""
	if len(p.Aliases) > 0 {
		aliases = "\n    ServerAlias " + strings.Join(p.Aliases, " ")
	}
	phpHandler := fmt.Sprintf(`    <FilesMatch \.php$>
        SetHandler "proxy:unix:%s|fcgi://localhost"
    </FilesMatch>`, siteSocketPath(p.ID, p.PHPVersion))
	dirBlock := fmt.Sprintf(`    <Directory %s>
        Options -Indexes -Includes -ExecCGI -MultiViews -FollowSymLinks +SymLinksIfOwnerMatch
        AllowOverride FileInfo AuthConfig Limit Indexes Options=Indexes
        Require all granted
    </Directory>`, docroot)

	if !p.SSL {
		return fmt.Sprintf(`# DokyPanel weboldal: %s
<VirtualHost *:80>
    ServerName %s%s
    DocumentRoot %s

    Alias /.well-known/acme-challenge/ %s/.well-known/acme-challenge/
    <Directory %s>
        Options -FollowSymLinks +SymLinksIfOwnerMatch
        AllowOverride None
        Require all granted
    </Directory>

%s

%s

    ErrorLog %s
    CustomLog %s combined
</VirtualHost>
`, p.Domain, p.Domain, aliases, docroot, acmeWebroot, acmeWebroot, dirBlock, phpHandler, errLog, accLog)
	}

	certDir := "/etc/letsencrypt/live/" + p.Domain
	return fmt.Sprintf(`# DokyPanel weboldal: %s (HTTPS)
<VirtualHost *:80>
    ServerName %s%s

    Alias /.well-known/acme-challenge/ %s/.well-known/acme-challenge/
    <Directory %s>
        Options -FollowSymLinks +SymLinksIfOwnerMatch
        AllowOverride None
        Require all granted
    </Directory>

    RewriteEngine On
    RewriteCond %%{REQUEST_URI} !^/\.well-known/acme-challenge/
    RewriteRule ^ https://%%{SERVER_NAME}%%{REQUEST_URI} [R=301,L]

    ErrorLog %s
    CustomLog %s combined
</VirtualHost>

<VirtualHost *:443>
    ServerName %s%s
    DocumentRoot %s

    SSLEngine on
    SSLCertificateFile %s/fullchain.pem
    SSLCertificateKeyFile %s/privkey.pem
    SSLProtocol -all +TLSv1.2 +TLSv1.3
    SSLCompression off
    SSLHonorCipherOrder off
    SSLUseStapling off
    SSLSessionTickets off

    Alias /.well-known/acme-challenge/ %s/.well-known/acme-challenge/
    <Directory %s>
        Options -FollowSymLinks +SymLinksIfOwnerMatch
        AllowOverride None
        Require all granted
    </Directory>

%s

%s

    ErrorLog %s
    CustomLog %s combined
</VirtualHost>
`, p.Domain, p.Domain, aliases, acmeWebroot, acmeWebroot, errLog, accLog,
		p.Domain, aliases, docroot, certDir, certDir, acmeWebroot, acmeWebroot, dirBlock, phpHandler, errLog, accLog)
}

// hardenSiteVhostContent updates a previously generated website vhost to the
// symlink-safe Apache permission model.
func hardenSiteVhostContent(content string) (string, bool) {
	updated := strings.ReplaceAll(content,
		"Options -Indexes +FollowSymLinks",
		"Options -Indexes -Includes -ExecCGI -MultiViews -FollowSymLinks +SymLinksIfOwnerMatch")
	updated = strings.ReplaceAll(updated,
		"Options FollowSymLinks",
		"Options -FollowSymLinks +SymLinksIfOwnerMatch")
	updated = strings.ReplaceAll(updated,
		"AllowOverride All",
		"AllowOverride FileInfo AuthConfig Limit Indexes Options=Indexes")
	updated = strings.ReplaceAll(updated,
		"https://%{HTTP_HOST}%{REQUEST_URI}",
		"https://%{SERVER_NAME}%{REQUEST_URI}")
	return updated, updated != content
}

// hardenSiteVhostsAt rewrites existing legacy site vhosts and validates the
// Apache configuration; on validation failure every file is restored.
func hardenSiteVhostsAt(dir string) (int, error) {
	entries, err := os.ReadDir(dir)
	if err != nil {
		if errors.Is(err, os.ErrNotExist) {
			return 0, nil
		}
		return 0, err
	}
	type changedFile struct {
		path   string
		backup fileBackup
	}
	var changed []changedFile
	restore := func() {
		for _, c := range changed {
			c.backup.restore()
		}
	}
	for _, e := range entries {
		name := e.Name()
		if e.IsDir() || !strings.HasPrefix(name, "dokypanel-site-") || !strings.HasSuffix(name, ".conf") {
			continue
		}
		path := filepath.Join(dir, name)
		fi, err := os.Lstat(path)
		if err != nil || !fi.Mode().IsRegular() {
			continue
		}
		data, err := os.ReadFile(path)
		if err != nil {
			restore()
			return 0, err
		}
		updated, ok := hardenSiteVhostContent(string(data))
		if !ok {
			continue
		}
		b := backupFile(path)
		if err := writeFile(path, []byte(updated), 0644); err != nil {
			restore()
			return 0, err
		}
		changed = append(changed, changedFile{path: path, backup: b})
	}
	if len(changed) == 0 {
		return 0, nil
	}
	if out, err := siteApacheConfigTest(); err != nil {
		restore()
		return 0, fmt.Errorf("Apache konfigurációteszt sikertelen: %s", lastLines(out, 3))
	}
	return len(changed), nil
}

// migrateSiteIsolation updates existing installations once:
//   - removes www-data from every site group,
//   - narrows www-data access to home (traverse) and public/ (read),
//   - rewrites legacy Apache vhosts to SymLinksIfOwnerMatch, no Options override,
//     canonical Host redirect and no HTTP_HOST based redirects.
func (a *Agent) migrateSiteIsolation() {
	siteMarkerDone := false
	if _, err := os.Stat(siteIsolationMarker); err == nil {
		siteMarkerDone = true
	}
	vhostMarkerDone := false
	if _, err := os.Stat(siteVhostHardeningMarker); err == nil {
		vhostMarkerDone = true
	}
	if siteMarkerDone && vhostMarkerDone {
		return
	}
	// Önfrissítés közben a panel karbantartási módban van. Várjuk meg, amíg
	// a frissítés befejeződik és az utóellenőrzés lefut, nehogy az Apache /
	// PHP-FPM újraindítás megszakítsa a panel válaszidejét.
	const maintenanceFlag = "/opt/dokypanel/panel/storage/framework/down"
	if _, err := os.Stat(maintenanceFlag); err == nil {
		deadline := time.Now().Add(10 * time.Minute)
		for time.Now().Before(deadline) {
			time.Sleep(2 * time.Second)
			if _, err := os.Stat(maintenanceFlag); errors.Is(err, os.ErrNotExist) {
				time.Sleep(5 * time.Second)
				break
			}
		}
	}
	siteFSMu.Lock()
	defer siteFSMu.Unlock()

	if !siteMarkerDone {
		if wwwUID, wwwGID, err := siteWWWIDs(); err != nil {
			if a.logger != nil {
				a.logger.Printf("site isolation migration skipped: %v", err)
			}
		} else {
			groupsChanged := false
			siteFailures := 0
			entries, err := os.ReadDir(sitesBase)
			if err != nil {
				if !errors.Is(err, os.ErrNotExist) {
					siteFailures++
					if a.logger != nil {
						a.logger.Printf("site isolation: cannot read %s: %v", sitesBase, err)
					}
				}
				entries = nil
			}
			for _, e := range entries {
				if !e.IsDir() || !validDomain(e.Name()) {
					continue
				}
				home := filepath.Join(sitesBase, e.Name())
				fi, err := os.Lstat(home)
				if err != nil || !fi.IsDir() || fi.Mode()&os.ModeSymlink != 0 {
					continue
				}
				st, ok := fi.Sys().(*syscall.Stat_t)
				if !ok {
					siteFailures++
					continue
				}
				u, err := user.LookupId(strconv.Itoa(int(st.Uid)))
				if err != nil || !userRe.MatchString(u.Username) {
					continue
				}
				if removed, err := removeGroupMember(u.Username, "www-data"); err != nil {
					siteFailures++
					if a.logger != nil {
						a.logger.Printf("site isolation: group cleanup for %s failed: %v", u.Username, err)
					}
				} else if removed {
					groupsChanged = true
				}
				if err := ensureSiteDirsWithIDs(sitesBase, home, e.Name(), int(st.Uid), int(st.Gid), wwwUID, wwwGID); err != nil {
					siteFailures++
					if a.logger != nil {
						a.logger.Printf("site isolation: %s not hardened: %v", e.Name(), err)
					}
				}
			}
			if groupsChanged {
				// A futó Apache és webmail PHP-FPM folyamatok csak újraindítással
				// veszik át a megváltozott csoporttagságot (a reload nem elég).
				if err := siteApacheRestart(); err != nil {
					if a.logger != nil {
						a.logger.Printf("site isolation: Apache restart failed: %v", err)
					}
				}
				for _, v := range []string{"8.4", "8.5"} {
					if _, err := os.Stat("/etc/php/" + v + "/fpm/pool.d/dokypanel-webmail.conf"); err == nil {
						if err := siteFPMRestart(v); err != nil && a.logger != nil {
							a.logger.Printf("site isolation: php%s-fpm restart failed: %v", v, err)
						}
					}
				}
			}
			if siteFailures == 0 {
				_ = os.MkdirAll(filepath.Dir(siteIsolationMarker), 0750)
				if err := os.WriteFile(siteIsolationMarker, []byte("1\n"), 0644); err != nil && a.logger != nil {
					a.logger.Printf("site isolation: marker write failed: %v", err)
				}
			} else if a.logger != nil {
				a.logger.Printf("site isolation: %d site(s) failed; will retry on next agent start", siteFailures)
			}
		}
	}

	if !vhostMarkerDone {
		vhostsChanged, verr := hardenSiteVhostsAt(siteVhostDir)
		if verr != nil {
			if a.logger != nil {
				a.logger.Printf("site isolation: vhost hardening failed: %v", verr)
			}
		} else {
			if vhostsChanged > 0 && a.logger != nil {
				a.logger.Printf("site isolation: hardened %d legacy site vhost(s)", vhostsChanged)
			}
			if vhostsChanged > 0 {
				if err := siteApacheReload(); err != nil && a.logger != nil {
					a.logger.Printf("site isolation: Apache reload failed: %v", err)
				}
			}
			_ = os.MkdirAll(filepath.Dir(siteVhostHardeningMarker), 0750)
			if err := os.WriteFile(siteVhostHardeningMarker, []byte("1\n"), 0644); err != nil && a.logger != nil {
				a.logger.Printf("site vhost hardening marker write failed: %v", err)
			}
		}
	}
}

// removeStalePools removes pool files of this site that belong to other PHP versions.
// It returns the FPM service names that need a deferred reload.
func (a *Agent) removeStalePools(id int, keepVersion string) []string {
	var services []string
	for v := range supportedPHPVersions {
		if v == keepVersion {
			continue
		}
		path := sitePoolPath(id, v)
		if _, err := os.Stat(path); err == nil {
			if err := removeIfExists(path); err == nil {
				a.logger.Printf("site %d: removed stale php%s pool", id, v)
				services = append(services, "php"+v+"-fpm")
			}
		}
	}
	return services
}

func removeAllPools(id int) []string {
	var removed []string
	for v := range supportedPHPVersions {
		if err := removeIfExists(sitePoolPath(id, v)); err == nil {
			removed = append(removed, v)
		}
	}
	return removed
}

func sitePoolChanged(path, content string) bool {
	old, err := os.ReadFile(path)
	return err != nil || string(old) != content
}

func reloadService(name, action string) (string, error) {
	return runCmd(30*time.Second, "systemctl", action, name)
}

func (a *Agent) handleSiteApply(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		writeJSONError(w, http.StatusMethodNotAllowed, "method not allowed")
		return
	}
	siteFSMu.Lock()
	defer siteFSMu.Unlock()
	var p SitePayload
	if err := json.NewDecoder(r.Body).Decode(&p); err != nil {
		writeJSONError(w, http.StatusBadRequest, "hibás kérés")
		return
	}
	// Normalise aliases (lowercase, trimmed).
	for i := range p.Aliases {
		p.Aliases[i] = strings.ToLower(strings.TrimSpace(p.Aliases[i]))
	}
	if err := p.validate(); err != nil {
		writeJSONError(w, http.StatusBadRequest, "%s", err.Error())
		return
	}

	fpmService := "php" + p.PHPVersion + "-fpm"
	poolPath := sitePoolPath(p.ID, p.PHPVersion)
	vhostPath := siteVhostPath(p.ID)
	enabledPath := siteEnabledPath(p.ID)

	// If the site moved to another PHP version, drop the old pool files first.
	stalePools := a.removeStalePools(p.ID, p.PHPVersion)

	// Backups for rollback.
	bPool := backupFile(poolPath)
	bVhost := backupFile(vhostPath)
	prevLink, linkExisted := "", false
	if target, err := os.Readlink(enabledPath); err == nil {
		prevLink, linkExisted = target, true
	}

	restore := func() {
		bPool.restore()
		bVhost.restore()
		_ = removeIfExists(enabledPath)
		if linkExisted {
			_ = os.Symlink(prevLink, enabledPath)
		}
	}

	a.logger.Printf("site apply: id=%d domain=%s enabled=%v ssl=%v php=%s", p.ID, p.Domain, p.Enabled, p.SSL, p.PHPVersion)

	if !p.Enabled {
		_ = removeIfExists(enabledPath)
		_ = removeIfExists(vhostPath)
		services := append([]string{}, stalePools...)
		for _, v := range removeAllPools(p.ID) {
			services = append(services, "php"+v+"-fpm")
		}
		if out, err := reloadService("apache2", "reload"); err != nil {
			restore()
			_, _ = reloadService("apache2", "reload")
			writeJSONError(w, http.StatusInternalServerError, "Apache újratöltés sikertelen: %s", lastLines(out, 5))
			return
		}
		a.scheduleReloads(services...)
		writeJSON(w, http.StatusOK, map[string]any{"ok": true, "enabled": false})
		return
	}

	if err := ensureSiteUser(p.User, p.Home); err != nil {
		writeJSONError(w, http.StatusInternalServerError, "%s", err.Error())
		return
	}
	if err := ensureSiteDirs(p.User, p.Home, p.Domain); err != nil {
		writeJSONError(w, http.StatusInternalServerError, "a könyvtárak létrehozása sikertelen: %v", err)
		return
	}

	if p.SSL {
		cert := "/etc/letsencrypt/live/" + p.Domain + "/fullchain.pem"
		key := "/etc/letsencrypt/live/" + p.Domain + "/privkey.pem"
		if _, err := os.Stat(cert); err != nil {
			writeJSONError(w, http.StatusBadRequest, "a tanúsítvány még nem létezik ehhez: %s – előbb igényeld", p.Domain)
			return
		}
		if _, err := os.Stat(key); err != nil {
			writeJSONError(w, http.StatusBadRequest, "a tanúsítvány kulcsa nem található")
			return
		}
	}

	newPool := sitePoolTemplate(p, phpMaxChildrenForRAM(systemMemoryMB()))
	poolChanged := sitePoolChanged(poolPath, newPool)
	if err := writeFile(poolPath, []byte(newPool), 0644); err != nil {
		writeJSONError(w, http.StatusInternalServerError, "a PHP pool írása sikertelen: %v", err)
		return
	}
	if err := writeFile(vhostPath, []byte(siteVhostTemplate(p)), 0644); err != nil {
		restore()
		writeJSONError(w, http.StatusInternalServerError, "a vhost írása sikertelen: %v", err)
		return
	}
	_ = removeIfExists(enabledPath)
	if err := os.Symlink(vhostPath, enabledPath); err != nil {
		restore()
		writeJSONError(w, http.StatusInternalServerError, "a vhost engedélyezése sikertelen: %v", err)
		return
	}

	// Validate before reloading.
	if out, err := runCmd(20*time.Second, "/usr/sbin/php-fpm"+p.PHPVersion, "-t"); err != nil {
		restore()
		writeJSONError(w, http.StatusUnprocessableEntity, "PHP-FPM konfiguráció hiba: %s", lastLines(out, 5))
		return
	}
	if out, err := runCmd(20*time.Second, "apache2ctl", "configtest"); err != nil {
		restore()
		writeJSONError(w, http.StatusUnprocessableEntity, "Apache konfiguráció hiba: %s", lastLines(out, 5))
		return
	}

	// Apache reloadja graceful, az aktuális kérést nem szakítja meg; a PHP-FPM
	// reload viszont csak a válasz után, késleltetve történik.
	if out, err := reloadService("apache2", "reload"); err != nil {
		restore()
		_, _ = reloadService("apache2", "reload")
		writeJSONError(w, http.StatusInternalServerError, "Apache újratöltés sikertelen: %s", lastLines(out, 5))
		return
	}
	services := append([]string{}, stalePools...)
	if poolChanged || a.hasPendingReload(fpmService) {
		services = append(services, fpmService)
	}
	a.scheduleReloads(services...)

	uid, gid, _ := lookupUIDGID(p.User)
	writeJSON(w, http.StatusOK, map[string]any{"ok": true, "enabled": true, "ssl": p.SSL, "uid": uid, "gid": gid})
}

type siteDeleteReq struct {
	ID         int    `json:"id"`
	Domain     string `json:"domain"`
	User       string `json:"user"`
	PHPVersion string `json:"php_version"`
}

func (a *Agent) handleSiteDelete(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		writeJSONError(w, http.StatusMethodNotAllowed, "method not allowed")
		return
	}
	siteFSMu.Lock()
	defer siteFSMu.Unlock()
	var req siteDeleteReq
	if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
		writeJSONError(w, http.StatusBadRequest, "hibás kérés")
		return
	}
	if req.ID < 1 || req.ID > 99999 || !validDomain(req.Domain) || !userRe.MatchString(req.User) || !supportedPHPVersions[req.PHPVersion] {
		writeJSONError(w, http.StatusBadRequest, "érvénytelen törlési kérés")
		return
	}
	home := sitesBase + "/" + req.Domain
	a.logger.Printf("site delete: id=%d domain=%s user=%s", req.ID, req.Domain, req.User)

	_ = removeIfExists(siteEnabledPath(req.ID))
	_ = removeIfExists(siteVhostPath(req.ID))
	removedVersions := removeAllPools(req.ID)

	// Remove the website user and its home directory (only below the sites base).
	if _, err := runCmd(10*time.Second, "id", req.User); err == nil {
		_, _ = runCmd(10*time.Second, "gpasswd", "-d", "www-data", req.User)
		if out, err := runCmd(30*time.Second, "userdel", "-r", req.User); err != nil {
			a.logger.Printf("site delete: userdel %s: %s", req.User, out)
		}
	}
	if strings.HasPrefix(home, sitesBase+"/") {
		_ = os.RemoveAll(home)
	}
	if _, err := os.Stat("/etc/letsencrypt/live/" + req.Domain); err == nil {
		_, _ = runCmd(60*time.Second, "certbot", "delete", "--cert-name", req.Domain, "--non-interactive")
	}
	_, _ = reloadService("apache2", "reload")
	services := make([]string, 0, len(removedVersions))
	for _, v := range removedVersions {
		services = append(services, "php"+v+"-fpm")
	}
	a.scheduleReloads(services...)
	writeJSON(w, http.StatusOK, map[string]any{"ok": true})
}

func lastLines(s string, n int) string {
	lines := strings.Split(strings.TrimSpace(s), "\n")
	if len(lines) > n {
		lines = lines[len(lines)-n:]
	}
	return strings.Join(lines, " | ")
}
