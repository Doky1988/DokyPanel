package main

import (
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strings"
	"sync"
	"time"
)

// Roundcube frissítő: a hivatalos GitHub-kiadásból telepít, SHA256 ellenőrzéssel,
// mentéssel és automatikus visszaállítással.
var (
	rcDir                  = "/opt/roundcube"
	rcConfigTarget         = "/etc/roundcube/config.inc.php"
	rcPasswordConfigTarget = "/etc/roundcube/plugins/password/config.inc.php"
	rcBackupDir            = "/var/backups/dokypanel"
	rcLatestURL            = "https://api.github.com/repos/roundcube/roundcubemail/releases/latest"
	rcAfterSwapHook        func() error
	rcDBDumpHook           = dumpRoundcubeDatabase
	rcDBRestoreHook        = restoreRoundcubeDatabase
	rcDBUpdateHook         = runRoundcubeDBUpdate
)

var rcVersionRe = regexp.MustCompile(`^\d+\.\d+\.\d+$`)
var rcDigestRe = regexp.MustCompile(`^sha256:([0-9a-fA-F]{64})$`)

var rcValidateDownloadURL = func(raw string) bool {
	u, err := url.Parse(strings.TrimSpace(raw))
	return err == nil && u.Scheme == "https" && u.Host == "github.com"
}

func validRcVersion(v string) bool { return rcVersionRe.MatchString(v) }

// roundcubeBranch returns the maintenance branch (first two numeric parts), e.g. 1.7.
func roundcubeBranch(v string) string {
	parts := strings.Split(strings.TrimSpace(strings.TrimPrefix(v, "v")), ".")
	if len(parts) < 2 {
		return strings.Join(parts, ".")
	}
	return parts[0] + "." + parts[1]
}

func roundcubeInstalledVersion() string {
	return roundcubeVersionFrom(filepath.Join(rcDir, "program", "lib", "Roundcube", "bootstrap.php"))
}

type roundcubeRelease struct {
	Version string `json:"version"`
	Date    string `json:"date"`
	URL     string `json:"url"`
	Digest  string `json:"digest"`
}

type rcLatestCache struct {
	mu        sync.Mutex
	expires   time.Time
	failUntil time.Time
	lastErr   string
	info      roundcubeRelease
}

var rcCache = &rcLatestCache{}

func parseRoundcubeRelease(data []byte) (roundcubeRelease, error) {
	var raw struct {
		TagName     string `json:"tag_name"`
		PublishedAt string `json:"published_at"`
		Assets      []struct {
			Name               string `json:"name"`
			BrowserDownloadURL string `json:"browser_download_url"`
			Digest             string `json:"digest"`
		} `json:"assets"`
	}
	if err := json.Unmarshal(data, &raw); err != nil {
		return roundcubeRelease{}, errors.New("a Roundcube verzióinformáció értelmezhetetlen")
	}
	v := strings.TrimPrefix(strings.TrimSpace(raw.TagName), "v")
	if !validRcVersion(v) {
		return roundcubeRelease{}, errors.New("a Roundcube legújabb verziója értelmezhetetlen")
	}
	tarName := "roundcubemail-" + v + "-complete.tar.gz"
	for _, a := range raw.Assets {
		if a.Name != tarName {
			continue
		}
		m := rcDigestRe.FindStringSubmatch(strings.TrimSpace(a.Digest))
		if m == nil {
			return roundcubeRelease{}, errors.New("a Roundcube csomag SHA256 lenyomata nem érhető el")
		}
		if !rcValidateDownloadURL(a.BrowserDownloadURL) {
			return roundcubeRelease{}, errors.New("a Roundcube letöltési címe nem megbízható")
		}
		date := raw.PublishedAt
		if len(date) >= 10 {
			date = date[:10]
		}
		return roundcubeRelease{
			Version: v,
			Date:    date,
			URL:     a.BrowserDownloadURL,
			Digest:  strings.ToLower(m[1]),
		}, nil
	}
	return roundcubeRelease{}, errors.New("a Roundcube kész csomag nem található a kiadásban")
}

func fetchRoundcubeLatest(force bool) (roundcubeRelease, error) {
	rcCache.mu.Lock()
	defer rcCache.mu.Unlock()
	now := time.Now()
	if !force && now.Before(rcCache.failUntil) && rcCache.lastErr != "" {
		return roundcubeRelease{}, errors.New(rcCache.lastErr)
	}
	if !force && now.Before(rcCache.expires) && rcCache.info.Version != "" {
		return rcCache.info, nil
	}
	out, err := runCmd(20*time.Second, "curl", "-fsSL", "--max-time", "15",
		"-H", "Accept: application/vnd.github+json", "-H", "User-Agent: dokypanel", rcLatestURL)
	if err != nil {
		msg := "a Roundcube legújabb verziójának lekérdezése sikertelen (GitHub nem érhető el)"
		rcCache.failUntil = time.Now().Add(versionFetchFailTTL)
		rcCache.lastErr = msg
		return roundcubeRelease{}, errors.New(msg)
	}
	info, err := parseRoundcubeRelease([]byte(out))
	if err != nil {
		rcCache.failUntil = time.Now().Add(versionFetchFailTTL)
		rcCache.lastErr = err.Error()
		return roundcubeRelease{}, err
	}
	rcCache.info = info
	rcCache.expires = time.Now().Add(6 * time.Hour)
	rcCache.failUntil = time.Time{}
	rcCache.lastErr = ""
	return info, nil
}

func roundcubeStatus() map[string]any {
	installed := roundcubeInstalledVersion()
	out := map[string]any{
		"installed": installed, "latest": "", "date": "",
		"update_available": false, "can_update": false, "major_update": false, "reachable": false,
	}
	latest, err := fetchRoundcubeLatest(false)
	if err != nil {
		out["error"] = err.Error()
		return out
	}
	out["reachable"] = true
	out["latest"] = latest.Version
	out["date"] = latest.Date
	if installed != "" && compareVersions(latest.Version, installed) > 0 {
		out["update_available"] = true
		if roundcubeBranch(latest.Version) == roundcubeBranch(installed) {
			out["can_update"] = true
		} else {
			out["major_update"] = true
		}
	}
	return out
}

func (a *Agent) handleRoundcubeInfo(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodGet {
		writeJSONError(w, http.StatusMethodNotAllowed, "method not allowed")
		return
	}
	writeJSON(w, http.StatusOK, roundcubeStatus())
}

func (a *Agent) handleRoundcubeUpdate(w http.ResponseWriter, r *http.Request) {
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
	st, ok := a.jobRunner().start("roundcube", func() (map[string]any, error) {
		lock, lerr := acquireMaintenanceLock()
		if lerr != nil {
			return map[string]any{"error": lerr.Error()}, lerr
		}
		defer releaseMaintenanceLock(lock)
		defer a.invalidateCaches()
		return runRoundcubeUpdate(body.Force, body.Version)
	})
	if !ok {
		writeJSONError(w, http.StatusConflict, "már fut egy karbantartási feladat")
		return
	}
	writeJSON(w, http.StatusAccepted, map[string]any{"ok": true, "job": st})
}

func dumpRoundcubeDatabase(path string) error {
	out, err := runCmd(300*time.Second, "sh", "-c",
		`set -o pipefail; exec mariadb-dump --single-transaction --quick dokypanel_webmail | gzip -c > "$1"`,
		"sh", path)
	if err != nil {
		return fmt.Errorf("a Roundcube adatbázis mentése sikertelen: %s", lastLines(out, 2))
	}
	return nil
}

func restoreRoundcubeDatabase(path string) error {
	out, err := runCmd(300*time.Second, "sh", "-c",
		`set -o pipefail; gunzip -c "$1" | mariadb dokypanel_webmail`,
		"sh", path)
	if err != nil {
		return fmt.Errorf("a Roundcube adatbázis visszaállítása sikertelen: %s", lastLines(out, 2))
	}
	return nil
}

func runRoundcubeDBUpdate(dir string) error {
	out, err := runCmd(180*time.Second, "sudo", "-u", "www-data", "php8.4",
		filepath.Join(dir, "bin", "updatedb.sh"), "--package=roundcube", "--dir="+filepath.Join(dir, "SQL"))
	if err != nil {
		return fmt.Errorf("a Roundcube adatbázis-séma frissítése sikertelen: %s", lastLines(out, 3))
	}
	return nil
}

func pruneRoundcubeBackups(dir string) {
	for _, pattern := range []string{"roundcube-*.tar.gz", "roundcube-db-*.sql.gz"} {
		matches, _ := filepath.Glob(filepath.Join(dir, pattern))
		sort.Strings(matches)
		for len(matches) > 2 {
			_ = os.Remove(matches[0])
			matches = matches[1:]
		}
	}
}

// runRoundcubeUpdate downloads, verifies and installs the latest Roundcube
// release within the same maintenance branch (e.g. 1.7.x), with a full file and
// database backup and automatic rollback on failure.
func runRoundcubeUpdate(force bool, wantVersion string) (map[string]any, error) {
	installed := roundcubeInstalledVersion()
	if installed == "" {
		return nil, fmt.Errorf("a Roundcube nem található itt: %s", rcDir)
	}

	latest, err := fetchRoundcubeLatest(true)
	if err != nil {
		return nil, err
	}
	target := strings.TrimSpace(wantVersion)
	if target == "" {
		target = latest.Version
	}
	if !validRcVersion(target) {
		return nil, errors.New("érvénytelen Roundcube verzió")
	}
	if target != latest.Version {
		return nil, fmt.Errorf("csak a legújabb elérhető Roundcube verzió (%s) telepíthető", latest.Version)
	}
	if compareVersions(target, installed) < 0 {
		return nil, fmt.Errorf("a kért verzió (%s) régebbi a telepítettnél (%s)", target, installed)
	}
	if compareVersions(target, installed) == 0 && !force {
		return nil, fmt.Errorf("a Roundcube már naprakész (%s)", installed)
	}
	if roundcubeBranch(target) != roundcubeBranch(installed) {
		return nil, fmt.Errorf("a(z) %s újabb főverzió – ez csak kézi frissítéssel telepíthető", target)
	}

	// 1) letöltés ideiglenes könyvtárba
	tmpDir, err := os.MkdirTemp("", "dokypanel-rc-*")
	if err != nil {
		return nil, fmt.Errorf("ideiglenes könyvtár nem hozható létre: %v", err)
	}
	defer os.RemoveAll(tmpDir)

	tarPath := filepath.Join(tmpDir, "roundcube.tar.gz")
	curlArgs := []string{"-fsSL", "--max-time", "220", "-o", tarPath}
	if strings.HasPrefix(latest.URL, "https://") {
		curlArgs = append(curlArgs, "--proto", "=https", "--proto-redir", "=https")
	}
	curlArgs = append(curlArgs, "--", latest.URL)
	if out, err := runCmd(240*time.Second, "curl", curlArgs...); err != nil {
		return nil, fmt.Errorf("a Roundcube %s letöltése sikertelen: %s", target, lastLines(out, 1))
	}

	// 2) SHA256 kötelező ellenőrzés
	actual, err := fileSHA256(tarPath)
	if err != nil {
		return nil, fmt.Errorf("a letöltött fájl nem olvasható: %v", err)
	}
	if actual != latest.Digest {
		return nil, errors.New("a letöltött Roundcube csomag SHA256 ellenőrzése sikertelen – a frissítés megszakítva")
	}

	// 3) kicsomagolás külön könyvtárba és próba
	parent := filepath.Dir(rcDir)
	newDir := filepath.Join(parent, fmt.Sprintf(".roundcube-new-%d", time.Now().UnixNano()))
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
		return nil, fmt.Errorf("a Roundcube kicsomagolása sikertelen: %s", lastLines(out, 1))
	}
	if got := roundcubeVersionFrom(filepath.Join(newDir, "program", "lib", "Roundcube", "bootstrap.php")); got != target {
		return nil, fmt.Errorf("a kicsomagolt csomag verziója (%s) nem egyezik a kérttel (%s) – a frissítés megszakítva", got, target)
	}
	if out, err := runCmd(90*time.Second, "sh", "-c",
		`chown -R root:root "$1" && find "$1" -type d -exec chmod 0755 {} + && find "$1" -type f -exec chmod 0644 {} +`,
		"sh", newDir); err != nil {
		return nil, fmt.Errorf("a jogosultságok beállítása sikertelen: %s", lastLines(out, 1))
	}
	if err := os.Symlink(rcConfigTarget, filepath.Join(newDir, "config", "config.inc.php")); err != nil {
		return nil, fmt.Errorf("a konfigurációs symlink nem hozható létre: %v", err)
	}
	if err := os.Symlink(rcPasswordConfigTarget, filepath.Join(newDir, "plugins", "password", "config.inc.php")); err != nil {
		return nil, fmt.Errorf("a jelszó-plugin symlink nem hozható létre: %v", err)
	}

	// 4) a jelenlegi verzió és az adatbázis mentése
	if err := os.MkdirAll(rcBackupDir, 0700); err != nil {
		return nil, fmt.Errorf("a mentési könyvtár nem hozható létre: %v", err)
	}
	stamp := time.Now().Format("20060102-150405")
	backupPath := filepath.Join(rcBackupDir, fmt.Sprintf("roundcube-%s-%s.tar.gz", installed, stamp))
	dbBackupPath := filepath.Join(rcBackupDir, fmt.Sprintf("roundcube-db-%s-%s.sql.gz", installed, stamp))
	if out, err := runCmd(300*time.Second, "tar", "-czf", backupPath, "-C", parent, filepath.Base(rcDir)); err != nil {
		return nil, fmt.Errorf("a jelenlegi Roundcube mentése sikertelen: %s", lastLines(out, 1))
	}
	if err := rcDBDumpHook(dbBackupPath); err != nil {
		_ = os.Remove(backupPath)
		return nil, err
	}

	// 5) csere
	oldDir := filepath.Join(parent, fmt.Sprintf(".roundcube-old-%d", time.Now().UnixNano()))
	if err := os.Rename(rcDir, oldDir); err != nil {
		return nil, fmt.Errorf("a jelenlegi Roundcube félretevése sikertelen: %v", err)
	}
	if err := os.Rename(newDir, rcDir); err != nil {
		_ = os.Rename(oldDir, rcDir)
		return nil, fmt.Errorf("az új Roundcube behelyezése sikertelen: %v", err)
	}
	cleanupNew = false

	dbTouched := false
	rollback := func(reason string) (map[string]any, error) {
		_ = os.RemoveAll(rcDir)
		if rerr := os.Rename(oldDir, rcDir); rerr != nil {
			return map[string]any{"backup": backupPath, "db_backup": dbBackupPath},
				fmt.Errorf("%s; a visszaállítás is sikertelen: %v (a régi verzió itt maradt: %s)", reason, rerr, oldDir)
		}
		if dbTouched {
			if derr := rcDBRestoreHook(dbBackupPath); derr != nil {
				return map[string]any{"backup": backupPath, "db_backup": dbBackupPath, "rolled_back": true},
					fmt.Errorf("%s – a fájlok visszaállítva, de az adatbázis visszaállítása sikertelen: %v", reason, derr)
			}
		}
		_ = reloadPanelFPM()
		return map[string]any{"backup": backupPath, "db_backup": dbBackupPath, "rolled_back": true},
			fmt.Errorf("%s – a korábbi verzió (%s) visszaállítva", reason, installed)
	}

	// 6) adatbázis-séma frissítése
	dbTouched = true
	if err := rcDBUpdateHook(rcDir); err != nil {
		return rollback(err.Error())
	}

	// 7) utóellenőrzés; hiba esetén automatikus visszaállítás
	if rcAfterSwapHook != nil {
		if err := rcAfterSwapHook(); err != nil {
			return rollback("a frissítés utáni ellenőrzés sikertelen: " + err.Error())
		}
	}
	if got := roundcubeInstalledVersion(); got != target {
		return rollback(fmt.Sprintf("a telepített verzió (%s) nem egyezik a kérttel (%s)", got, target))
	}
	if link, err := os.Readlink(filepath.Join(rcDir, "config", "config.inc.php")); err != nil || link != rcConfigTarget {
		return rollback("a Roundcube konfigurációs symlinkje nem a helyén van")
	}
	if link, err := os.Readlink(filepath.Join(rcDir, "plugins", "password", "config.inc.php")); err != nil || link != rcPasswordConfigTarget {
		return rollback("a Roundcube jelszó-plugin symlinkje nem a helyén van")
	}
	if err := reloadPanelFPM(); err != nil {
		return rollback("a PHP-FPM újratöltése sikertelen: " + err.Error())
	}
	time.Sleep(500 * time.Millisecond)
	if host := panelHost(); host != "" {
		if srv := serverHostname(); srv != "" {
			code := localHTTPStatus("mail."+srv, "/webmail/")
			if code < 200 || code >= 400 {
				return rollback(fmt.Sprintf("a webmail a frissítés után nem válaszol megfelelően (HTTP %d)", code))
			}
		}
	}

	_ = os.RemoveAll(oldDir)
	pruneRoundcubeBackups(rcBackupDir)
	return map[string]any{
		"previous":  installed,
		"installed": target,
		"backup":    backupPath,
		"db_backup": dbBackupPath,
		"verified":  true,
	}, nil
}
