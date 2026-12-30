package main

import (
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"sync"
	"time"
)

// A frissítéskezeléshez használt útvonalak/URL-ek. Csomagszintű változók, hogy a
// tesztek átirányíthassák őket egy ideiglenes könyvtárba / teszt-szerverre.
var (
	pmaDir           = "/usr/share/phpmyadmin"
	pmaConfigTarget  = "/etc/phpmyadmin/config.inc.php"
	pmaBackupDir     = "/var/backups/dokypanel"
	pmaVersionURL    = "https://www.phpmyadmin.net/home_page/version.json"
	pmaDownloadBase  = "https://files.phpmyadmin.net/phpMyAdmin"
	updateLogDir     = "/var/log/dokypanel/updates"
	panelEnvFile     = "/opt/dokypanel/panel/.env"
	pmaAfterSwapHook func() error // csak tesztben állítjuk be (rollback gyakorlása)
	pmaReloadFPMHook func() error // nil = rendes systemctl reload
)

// ---------- verziókezelés ----------

var pmaVersionRe = regexp.MustCompile(`^\d+\.\d+\.\d+$`)

func validPmaVersion(v string) bool {
	return pmaVersionRe.MatchString(v)
}

// compareVersions compares two dotted numeric versions (-1, 0, 1).
func compareVersions(a, b string) int {
	pa := strings.Split(strings.TrimPrefix(strings.TrimSpace(a), "v"), ".")
	pb := strings.Split(strings.TrimPrefix(strings.TrimSpace(b), "v"), ".")
	n := len(pa)
	if len(pb) > n {
		n = len(pb)
	}
	for i := 0; i < n; i++ {
		va, vb := 0, 0
		if i < len(pa) {
			va, _ = strconv.Atoi(pa[i])
		}
		if i < len(pb) {
			vb, _ = strconv.Atoi(pb[i])
		}
		if va < vb {
			return -1
		}
		if va > vb {
			return 1
		}
	}
	return 0
}

func majorOf(v string) string {
	if s := strings.Split(strings.TrimSpace(v), "."); len(s) > 0 {
		return s[0]
	}
	return ""
}

// phpMyAdminVersionIn reads the phpMyAdmin version from an installation directory.
func phpMyAdminVersionIn(dir string) string {
	matches, _ := filepath.Glob(filepath.Join(dir, "RELEASE-DATE-*"))
	sort.Strings(matches)
	for _, m := range matches {
		v := strings.TrimPrefix(filepath.Base(m), "RELEASE-DATE-")
		if validPmaVersion(v) {
			return v
		}
	}
	if b, err := os.ReadFile(filepath.Join(dir, "package.json")); err == nil {
		var pkg struct {
			Version string `json:"version"`
		}
		if json.Unmarshal(b, &pkg) == nil && validPmaVersion(pkg.Version) {
			return pkg.Version
		}
	}
	if b, err := os.ReadFile(filepath.Join(dir, "README")); err == nil {
		for _, line := range strings.Split(string(b), "\n") {
			line = strings.TrimSpace(line)
			if strings.HasPrefix(line, "Version ") {
				v := strings.TrimSpace(strings.TrimPrefix(line, "Version "))
				if validPmaVersion(v) {
					return v
				}
			}
		}
	}
	return ""
}

func phpMyAdminInstalledVersion() string {
	return phpMyAdminVersionIn(pmaDir)
}

// ---------- legújabb phpMyAdmin verzió (6 órás cache) ----------

type phpMyAdminRelease struct {
	Version string `json:"version"`
	Date    string `json:"date"`
}

const versionFetchFailTTL = 60 * time.Second

type pmaLatestCache struct {
	mu        sync.Mutex
	expires   time.Time
	failUntil time.Time
	lastErr   string
	info      phpMyAdminRelease
}

var pmaCache = &pmaLatestCache{}

func fetchPmaLatest(force bool) (phpMyAdminRelease, error) {
	pmaCache.mu.Lock()
	defer pmaCache.mu.Unlock()
	now := time.Now()
	if !force && now.Before(pmaCache.failUntil) && pmaCache.lastErr != "" {
		return phpMyAdminRelease{}, errors.New(pmaCache.lastErr)
	}
	if !force && now.Before(pmaCache.expires) && pmaCache.info.Version != "" {
		return pmaCache.info, nil
	}
	out, err := runCmd(20*time.Second, "curl", "-fsSL", "--max-time", "15", pmaVersionURL)
	if err != nil {
		msg := "a phpMyAdmin legújabb verziójának lekérdezése sikertelen (phpmyadmin.net nem érhető el)"
		pmaCache.failUntil = time.Now().Add(versionFetchFailTTL)
		pmaCache.lastErr = msg
		return phpMyAdminRelease{}, errors.New(msg)
	}
	var info phpMyAdminRelease
	if err := json.Unmarshal([]byte(out), &info); err != nil || !validPmaVersion(info.Version) {
		msg := "a phpMyAdmin verzióinformáció értelmezhetetlen"
		pmaCache.failUntil = time.Now().Add(versionFetchFailTTL)
		pmaCache.lastErr = msg
		return phpMyAdminRelease{}, errors.New(msg)
	}
	pmaCache.info = info
	pmaCache.expires = time.Now().Add(6 * time.Hour)
	pmaCache.failUntil = time.Time{}
	pmaCache.lastErr = ""
	return info, nil
}

// phpMyAdminStatus describes the installed and the latest available phpMyAdmin version.
func phpMyAdminStatus() map[string]any {
	installed := phpMyAdminInstalledVersion()
	out := map[string]any{
		"installed": installed, "latest": "", "date": "",
		"update_available": false, "can_update": false, "major_update": false, "reachable": false,
	}
	latest, err := fetchPmaLatest(false)
	if err != nil {
		out["error"] = err.Error()
		return out
	}
	out["reachable"] = true
	out["latest"] = latest.Version
	out["date"] = latest.Date
	if installed != "" && compareVersions(latest.Version, installed) > 0 {
		out["update_available"] = true
		if majorOf(latest.Version) == majorOf(installed) {
			out["can_update"] = true
		} else {
			out["major_update"] = true
		}
	}
	return out
}

func (a *Agent) pmaInfo() map[string]any {
	return phpMyAdminStatus()
}

func (a *Agent) handlePmaInfo(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodGet {
		writeJSONError(w, http.StatusMethodNotAllowed, "method not allowed")
		return
	}
	writeJSON(w, http.StatusOK, a.pmaInfo())
}

// ---------- panel környezet és HTTP ellenőrzés ----------

func envValue(path, key string) string {
	b, err := os.ReadFile(path)
	if err != nil {
		return ""
	}
	for _, line := range strings.Split(string(b), "\n") {
		line = strings.TrimSpace(line)
		if strings.HasPrefix(line, key+"=") {
			v := strings.TrimSpace(strings.TrimPrefix(line, key+"="))
			return strings.Trim(v, `"'`)
		}
	}
	return ""
}

func panelHost() string      { return envValue(panelEnvFile, "DOKYPANEL_PANEL_HOST") }
func serverHostname() string { return envValue(panelEnvFile, "DOKYPANEL_SERVER_HOSTNAME") }

// localHTTPStatus asks the local web server (127.0.0.1, with the real Host/SNI) for a path.
// Returns -1 when the host is unknown (check skipped) and 0 when the request failed.
func localHTTPStatus(host, path string) int {
	if host == "" {
		return -1
	}
	out, err := runCmd(15*time.Second, "curl", "-sk", "-o", "/dev/null", "-w", "%{http_code}",
		"--max-time", "10", "--resolve", host+":443:127.0.0.1", "https://"+host+path)
	code, _ := strconv.Atoi(strings.TrimSpace(lastNonEmptyLine(out)))
	if err != nil && code == 0 {
		return 0
	}
	return code
}

func lastNonEmptyLine(s string) string {
	lines := strings.Split(strings.TrimSpace(s), "\n")
	for i := len(lines) - 1; i >= 0; i-- {
		if l := strings.TrimSpace(lines[i]); l != "" {
			return l
		}
	}
	return ""
}

// ---------- egészségügyi ellenőrzés frissítés után ----------

type HealthReport struct {
	OK               bool              `json:"ok"`
	ServicesTotal    int               `json:"services_total"`
	ServicesActive   int               `json:"services_active"`
	ServicesInactive []string          `json:"services_inactive"`
	ApacheConfigTest bool              `json:"apache_configtest"`
	PHPPools         map[string]string `json:"php_pools"`
	PanelHTTP        int               `json:"panel_http"`
	WebmailHTTP      int               `json:"webmail_http"`
	Problems         []string          `json:"problems"`
}

func collectHealth() HealthReport {
	h := HealthReport{
		ServicesInactive: []string{},
		PHPPools:         map[string]string{},
		Problems:         []string{},
		PanelHTTP:        -1,
		WebmailHTTP:      -1,
	}

	for _, s := range managedServices() {
		h.ServicesTotal++
		st := serviceState(s)
		if st.Active {
			h.ServicesActive++
		} else {
			h.ServicesInactive = append(h.ServicesInactive, s.Label+" ("+s.Name+")")
		}
	}
	if len(h.ServicesInactive) > 0 {
		h.Problems = append(h.Problems, "nem aktív szolgáltatás: "+strings.Join(h.ServicesInactive, ", "))
	}

	if out, err := runCmd(30*time.Second, "apache2ctl", "configtest"); err == nil && strings.Contains(out, "Syntax OK") {
		h.ApacheConfigTest = true
	} else {
		h.Problems = append(h.Problems, "az Apache konfigurációtesztje hibát jelzett")
	}

	// Minden telepített PHP-FPM verzió (8.4, 8.5, ...) fusson.
	phpDirs, _ := filepath.Glob("/etc/php/*/fpm")
	sort.Strings(phpDirs)
	for _, dir := range phpDirs {
		parts := strings.Split(filepath.ToSlash(dir), "/")
		if len(parts) < 4 {
			continue
		}
		version := parts[3]
		out, _ := runCmd(10*time.Second, "systemctl", "is-active", "php"+version+"-fpm")
		state := strings.TrimSpace(out)
		h.PHPPools[version] = state
		if state != "active" {
			h.Problems = append(h.Problems, "a PHP "+version+" FPM nem aktív")
		}
	}

	if host := panelHost(); host != "" {
		h.PanelHTTP = localHTTPStatus(host, "/up")
		if h.PanelHTTP != 200 {
			h.Problems = append(h.Problems, fmt.Sprintf("a panel nem válaszol megfelelően (HTTP %d)", h.PanelHTTP))
		}
		if srv := serverHostname(); srv != "" {
			h.WebmailHTTP = localHTTPStatus("mail."+srv, "/webmail/")
			if h.WebmailHTTP < 200 || h.WebmailHTTP >= 400 {
				h.Problems = append(h.Problems, fmt.Sprintf("a webmail nem válaszol megfelelően (HTTP %d)", h.WebmailHTTP))
			}
		}
	}

	h.OK = len(h.Problems) == 0
	return h
}

// ---------- PHP-FPM reload a panel pooljához ----------

// reloadPanelFPM reloads every PHP-FPM version that has a DokyPanel pool
// (panel, phpMyAdmin, site pools). Each systemd unit is reloaded once.
func reloadPanelFPM() error {
	if pmaReloadFPMHook != nil {
		return pmaReloadFPMHook()
	}
	poolFiles, _ := filepath.Glob("/etc/php/*/fpm/pool.d/dokypanel*.conf")
	sort.Strings(poolFiles)
	reloaded := map[string]bool{}
	var firstErr error
	for _, f := range poolFiles {
		parts := strings.Split(filepath.ToSlash(f), "/")
		if len(parts) < 4 {
			continue
		}
		unit := "php" + parts[3] + "-fpm"
		if reloaded[unit] {
			continue
		}
		reloaded[unit] = true
		if out, err := runCmd(30*time.Second, "systemctl", "reload", unit); err != nil {
			if firstErr == nil {
				firstErr = fmt.Errorf("%s újratöltése sikertelen: %s", unit, lastLines(out, 1))
			}
		}
	}
	return firstErr
}

// ---------- phpMyAdmin frissítés ----------

func (a *Agent) handlePmaUpdate(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		writeJSONError(w, http.StatusMethodNotAllowed, "method not allowed")
		return
	}
	var body struct {
		Force   bool   `json:"force"`
		Version string `json:"version"`
	}
	if r.Body != nil {
		_ = json.NewDecoder(io.LimitReader(r.Body, 1<<16)).Decode(&body)
	}
	st, ok := a.jobRunner().start("phpmyadmin", func() (map[string]any, error) {
		lock, lerr := acquireMaintenanceLock()
		if lerr != nil {
			return map[string]any{"error": lerr.Error()}, lerr
		}
		defer releaseMaintenanceLock(lock)
		defer a.invalidateCaches()
		return runPmaUpdate(body.Force, body.Version)
	})
	if !ok {
		writeJSONError(w, http.StatusConflict, "már fut egy karbantartási feladat")
		return
	}
	writeJSON(w, http.StatusAccepted, map[string]any{"ok": true, "job": st})
}

func fileSHA256(path string) (string, error) {
	f, err := os.Open(path)
	if err != nil {
		return "", err
	}
	defer f.Close()
	h := sha256.New()
	if _, err := io.Copy(h, f); err != nil {
		return "", err
	}
	return hex.EncodeToString(h.Sum(nil)), nil
}

// prunePmaBackups keeps the newest two phpMyAdmin backup archives.
func prunePmaBackups(dir string) {
	matches, _ := filepath.Glob(filepath.Join(dir, "phpmyadmin-*.tar.gz"))
	sort.Strings(matches)
	for len(matches) > 2 {
		_ = os.Remove(matches[0])
		matches = matches[1:]
	}
}

// runPmaUpdate downloads, verifies and installs a phpMyAdmin release. Only
// releases within the installed major version are accepted; the previous
// installation is backed up and restored automatically when a post-check fails.
func runPmaUpdate(force bool, wantVersion string) (map[string]any, error) {
	installed := phpMyAdminInstalledVersion()
	if installed == "" {
		return nil, fmt.Errorf("a phpMyAdmin nem található itt: %s", pmaDir)
	}

	target := strings.TrimSpace(wantVersion)
	if target == "" {
		latest, err := fetchPmaLatest(true)
		if err != nil {
			return nil, err
		}
		target = latest.Version
	}
	if !validPmaVersion(target) {
		return nil, errors.New("érvénytelen phpMyAdmin verzió")
	}
	if compareVersions(target, installed) < 0 {
		return nil, fmt.Errorf("a kért verzió (%s) régebbi a telepítettnél (%s)", target, installed)
	}
	if compareVersions(target, installed) == 0 && !force {
		return nil, fmt.Errorf("a phpMyAdmin már naprakész (%s)", installed)
	}
	if majorOf(target) != majorOf(installed) {
		return nil, fmt.Errorf("a(z) %s újabb főverzió – ez csak kézi frissítéssel telepíthető", target)
	}

	// 1) letöltés ideiglenes könyvtárba
	tmpDir, err := os.MkdirTemp("", "dokypanel-pma-*")
	if err != nil {
		return nil, fmt.Errorf("ideiglenes könyvtár nem hozható létre: %v", err)
	}
	defer os.RemoveAll(tmpDir)

	tarName := fmt.Sprintf("phpMyAdmin-%s-all-languages.tar.gz", target)
	baseURL := strings.TrimRight(pmaDownloadBase, "/") + "/" + target + "/" + tarName
	tarPath := filepath.Join(tmpDir, tarName)
	if out, err := runCmd(240*time.Second, "curl", "-fsSL", "--max-time", "220", "-o", tarPath, baseURL); err != nil {
		return nil, fmt.Errorf("a phpMyAdmin %s letöltése sikertelen: %s", target, lastLines(out, 1))
	}

	// 2) SHA256 kötelező ellenőrzés
	shaOut, err := runCmd(30*time.Second, "curl", "-fsSL", "--max-time", "20", baseURL+".sha256")
	if err != nil || strings.TrimSpace(shaOut) == "" {
		return nil, fmt.Errorf("a phpMyAdmin %s SHA256 ellenőrzőösszege nem érhető el – a frissítés megszakítva", target)
	}
	expected := strings.ToLower(strings.Fields(shaOut)[0])
	actual, err := fileSHA256(tarPath)
	if err != nil {
		return nil, fmt.Errorf("a letöltött fájl nem olvasható: %v", err)
	}
	if actual != expected {
		return nil, fmt.Errorf("a letöltött phpMyAdmin csomag SHA256 ellenőrzése sikertelen – a frissítés megszakítva")
	}

	// 3) kicsomagolás külön könyvtárba és próba
	parent := filepath.Dir(pmaDir)
	newDir := filepath.Join(parent, fmt.Sprintf(".phpmyadmin-new-%d", time.Now().UnixNano()))
	if err := os.MkdirAll(newDir, 0755); err != nil {
		return nil, fmt.Errorf("a célkönyvtár nem hozható létre: %v", err)
	}
	cleanupNew := true
	defer func() {
		if cleanupNew {
			_ = os.RemoveAll(newDir)
		}
	}()
	if out, err := runCmd(180*time.Second, "tar", "-xzf", tarPath, "-C", newDir, "--strip-components=1", "--no-same-owner"); err != nil {
		return nil, fmt.Errorf("a phpMyAdmin kicsomagolása sikertelen: %s", lastLines(out, 1))
	}
	if _, err := os.Stat(filepath.Join(newDir, "index.php")); err != nil {
		return nil, errors.New("a letöltött csomag nem tartalmaz index.php-t – a frissítés megszakítva")
	}
	if got := phpMyAdminVersionIn(newDir); got != target {
		return nil, fmt.Errorf("a kicsomagolt csomag verziója (%s) nem egyezik a kérttel (%s) – a frissítés megszakítva", got, target)
	}
	if out, err := runCmd(90*time.Second, "sh", "-c",
		`chown -R root:root "$1" && find "$1" -type d -exec chmod 0755 {} + && find "$1" -type f -exec chmod 0644 {} +`,
		"sh", newDir); err != nil {
		return nil, fmt.Errorf("a jogosultságok beállítása sikertelen: %s", lastLines(out, 1))
	}
	if err := os.Symlink(pmaConfigTarget, filepath.Join(newDir, "config.inc.php")); err != nil && !os.IsExist(err) {
		return nil, fmt.Errorf("a konfigurációs symlink nem hozható létre: %v", err)
	}

	// 4) a jelenlegi verzió mentése
	if err := os.MkdirAll(pmaBackupDir, 0700); err != nil {
		return nil, fmt.Errorf("a mentési könyvtár nem hozható létre: %v", err)
	}
	backupPath := filepath.Join(pmaBackupDir, fmt.Sprintf("phpmyadmin-%s-%s.tar.gz", installed, time.Now().Format("20060102-150405")))
	if out, err := runCmd(300*time.Second, "tar", "-czf", backupPath, "-C", parent, filepath.Base(pmaDir)); err != nil {
		return nil, fmt.Errorf("a jelenlegi phpMyAdmin mentése sikertelen: %s", lastLines(out, 1))
	}
	prunePmaBackups(pmaBackupDir)

	// 5) csere
	oldDir := filepath.Join(parent, fmt.Sprintf(".phpmyadmin-old-%d", time.Now().UnixNano()))
	if err := os.Rename(pmaDir, oldDir); err != nil {
		return nil, fmt.Errorf("a jelenlegi phpMyAdmin félretevése sikertelen: %v", err)
	}
	if err := os.Rename(newDir, pmaDir); err != nil {
		_ = os.Rename(oldDir, pmaDir)
		return nil, fmt.Errorf("az új phpMyAdmin behelyezése sikertelen: %v", err)
	}
	cleanupNew = false

	rollback := func(reason string) (map[string]any, error) {
		_ = os.RemoveAll(pmaDir)
		if rerr := os.Rename(oldDir, pmaDir); rerr != nil {
			return map[string]any{"backup": backupPath}, fmt.Errorf("%s; a visszaállítás is sikertelen: %v (a régi verzió itt maradt: %s)", reason, rerr, oldDir)
		}
		_ = reloadPanelFPM()
		return map[string]any{"backup": backupPath, "rolled_back": true}, fmt.Errorf("%s – a korábbi verzió (%s) visszaállítva", reason, installed)
	}

	// 6) utóellenőrzés; hiba esetén automatikus visszaállítás
	if pmaAfterSwapHook != nil {
		if err := pmaAfterSwapHook(); err != nil {
			return rollback("a frissítés utáni ellenőrzés sikertelen: " + err.Error())
		}
	}
	if got := phpMyAdminVersionIn(pmaDir); got != target {
		return rollback(fmt.Sprintf("a telepített verzió (%s) nem egyezik a kérttel (%s)", got, target))
	}
	if link, err := os.Readlink(filepath.Join(pmaDir, "config.inc.php")); err != nil || link != pmaConfigTarget {
		return rollback("a phpMyAdmin konfigurációs symlinkje nem a helyén van")
	}
	if err := reloadPanelFPM(); err != nil {
		return rollback("a PHP-FPM újratöltése sikertelen: " + err.Error())
	}
	time.Sleep(500 * time.Millisecond)
	if host := panelHost(); host != "" {
		code := localHTTPStatus(host, "/phpmyadmin/index.php")
		if code < 200 || code >= 400 {
			return rollback(fmt.Sprintf("a phpMyAdmin a frissítés után nem válaszol megfelelően (HTTP %d)", code))
		}
	}

	_ = os.RemoveAll(oldDir)
	return map[string]any{
		"previous":  installed,
		"installed": target,
		"backup":    backupPath,
		"verified":  true,
	}, nil
}

// ---------- csomagfrissítések (apt) ----------

func installedPackages() map[string]string {
	out, err := runCmd(30*time.Second, "dpkg-query", "-W", "-f=${Package}\t${Version}\n")
	pkgs := map[string]string{}
	if err != nil && out == "" {
		return pkgs
	}
	for _, line := range strings.Split(out, "\n") {
		parts := strings.SplitN(line, "\t", 2)
		if len(parts) == 2 && parts[0] != "" {
			pkgs[parts[0]] = parts[1]
		}
	}
	return pkgs
}

func packagesText(pkgs map[string]string) string {
	names := make([]string, 0, len(pkgs))
	for n := range pkgs {
		names = append(names, n)
	}
	sort.Strings(names)
	var b strings.Builder
	fmt.Fprintf(&b, "# csomagok %s\n", nowRFC3339())
	for _, n := range names {
		fmt.Fprintf(&b, "%s %s\n", n, pkgs[n])
	}
	return b.String()
}

// diffPackages returns human readable change lists between two dpkg snapshots.
func diffPackages(before, after map[string]string) (upgraded, added, removed []string) {
	upgraded, added, removed = []string{}, []string{}, []string{}
	for name, newVer := range after {
		oldVer, ok := before[name]
		if !ok {
			added = append(added, name+" "+newVer)
			continue
		}
		if oldVer != newVer {
			upgraded = append(upgraded, fmt.Sprintf("%s %s → %s", name, oldVer, newVer))
		}
	}
	for name, oldVer := range before {
		if _, ok := after[name]; !ok {
			removed = append(removed, name+" "+oldVer)
		}
	}
	sort.Strings(upgraded)
	sort.Strings(added)
	sort.Strings(removed)
	return upgraded, added, removed
}

func aptUpgradeArgs() []string {
	return []string{
		"-y",
		"--with-new-pkgs",
		"-o", "Dpkg::Options::=--force-confdef",
		"-o", "Dpkg::Options::=--force-confold",
		"upgrade",
	}
}

func runPackageUpdates() (map[string]any, error) {
	if err := os.MkdirAll(updateLogDir, 0750); err != nil {
		return nil, fmt.Errorf("a naplókönyvtár nem hozható létre: %v", err)
	}
	id := time.Now().Format("20060102-150405")
	logPath := filepath.Join(updateLogDir, id+"-updates.log")
	var logBuf strings.Builder
	logf := func(format string, args ...any) {
		fmt.Fprintf(&logBuf, format+"\n", args...)
	}
	defer func() {
		_ = os.WriteFile(logPath, []byte(logBuf.String()), 0600)
	}()

	before := installedPackages()
	if len(before) == 0 {
		return nil, errors.New("a telepített csomagok listája nem olvasható")
	}
	_ = os.WriteFile(filepath.Join(updateLogDir, id+"-before.txt"), []byte(packagesText(before)), 0600)

	logf("== apt-get update (%s)", nowRFC3339())
	out, err := runCmd(180*time.Second, "apt-get", "update")
	logf("%s", out)
	if err != nil {
		return map[string]any{"output_tail": lastLines(out, 6)}, fmt.Errorf("az apt-get update sikertelen: %s", lastLines(out, 2))
	}

	logf("== apt-get --with-new-pkgs upgrade (%s)", nowRFC3339())
	out, err = runCmd(30*time.Minute, "apt-get", aptUpgradeArgs()...)
	logf("%s", out)
	if err != nil {
		health := collectHealth()
		return map[string]any{"health": health, "output_tail": lastLines(out, 10)},
			fmt.Errorf("az apt-get upgrade sikertelen: %s", lastLines(out, 2))
	}

	after := installedPackages()
	upgraded, added, removed := diffPackages(before, after)
	logf("== változások: %d frissített, %d új, %d eltávolított csomag", len(upgraded), len(added), len(removed))
	for _, u := range upgraded {
		logf("U %s", u)
	}
	for _, a := range added {
		logf("A %s", a)
	}
	for _, r := range removed {
		logf("R %s", r)
	}

	health := collectHealth()
	logf("== ellenőrzés: ok=%v problémák=%v", health.OK, health.Problems)

	return map[string]any{
		"upgraded":       upgraded,
		"upgraded_count": len(upgraded),
		"added":          added,
		"added_count":    len(added),
		"removed":        removed,
		"health":         health,
		"output_tail":    lastLines(out, 12),
		"log":            logPath,
	}, nil
}

func (a *Agent) handleUpdatesApply(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		writeJSONError(w, http.StatusMethodNotAllowed, "method not allowed")
		return
	}
	st, ok := a.jobRunner().start("updates", func() (map[string]any, error) {
		lock, lerr := acquireMaintenanceLock()
		if lerr != nil {
			return map[string]any{"output_tail": lerr.Error()}, lerr
		}
		defer releaseMaintenanceLock(lock)
		defer a.invalidateCaches()
		return runPackageUpdates()
	})
	if !ok {
		writeJSONError(w, http.StatusConflict, "már fut egy karbantartási feladat")
		return
	}
	writeJSON(w, http.StatusAccepted, map[string]any{"ok": true, "job": st})
}

func (a *Agent) handleJobStatus(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodGet {
		writeJSONError(w, http.StatusMethodNotAllowed, "method not allowed")
		return
	}
	job := a.jobRunner().status()
	if job == nil || !job.Running {
		if st := readPanelUpdateState(); st != nil {
			if panelStateRunning(st) {
				writeJSON(w, http.StatusOK, map[string]any{"job": panelJobFromState(st)})
				return
			}
			if job == nil && !st.Running && st.Finished != "" && panelStateFresh(st, 5) {
				writeJSON(w, http.StatusOK, map[string]any{"job": panelJobFromState(st)})
				return
			}
		}
	}
	writeJSON(w, http.StatusOK, map[string]any{"job": job})
}

// handleReboot schedules a reboot two seconds after responding, so the panel
// receives the confirmation. It is only ever triggered by an explicit panel action.
func (a *Agent) handleReboot(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		writeJSONError(w, http.StatusMethodNotAllowed, "method not allowed")
		return
	}
	cmd := exec.Command("sh", "-c", "sleep 2; systemctl reboot")
	if err := cmd.Start(); err != nil {
		writeJSONError(w, http.StatusInternalServerError, "az újraindítás nem indítható: %s", err.Error())
		return
	}
	go func() { _ = cmd.Wait() }()
	writeJSON(w, http.StatusOK, map[string]any{"ok": true, "message": "a szerver 2 másodperc múlva újraindul"})
}
