package main

import (
	"bytes"
	"context"
	"encoding/json"
	"fmt"
	"log"
	"net/http"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"sort"
	"strings"
	"sync"
	"time"
)

const (
	backupRoot = "/var/backups/dokypanel"
	backupKeep = 7
)

var (
	backupMu   sync.Mutex
	backupIDRe = regexp.MustCompile(`^\d{8}-\d{6}$`)
)

type BackupManifest struct {
	ID        string           `json:"id"`
	CreatedAt string           `json:"created_at"`
	Hostname  string           `json:"hostname"`
	SizeBytes int64            `json:"size_bytes"`
	Parts     []string         `json:"parts"`
	Sizes     map[string]int64 `json:"sizes"`
}

func fileSize(path string) int64 {
	if fi, err := os.Stat(path); err == nil {
		return fi.Size()
	}
	return 0
}

// runShellToFile runs a bash command with pipefail and writes its stdout into path.
func runShellToFile(path string, timeout time.Duration, script string, args ...string) error {
	f, err := os.OpenFile(path, os.O_WRONLY|os.O_CREATE|os.O_TRUNC, 0600)
	if err != nil {
		return err
	}
	if err := f.Chmod(0600); err != nil {
		_ = f.Close()
		return err
	}
	defer f.Close()

	ctx, cancel := context.WithTimeout(context.Background(), timeout)
	defer cancel()
	cmd := exec.CommandContext(ctx, "/bin/bash", append([]string{"-o", "pipefail", "-c", script, "bash"}, args...)...)
	cmd.Stdout = f
	var stderr bytes.Buffer
	cmd.Stderr = &stderr
	cmd.Env = append(os.Environ(), "LC_ALL=C")
	if err := cmd.Run(); err != nil {
		return fmt.Errorf("%v: %s", err, lastLines(stderr.String(), 3))
	}
	return nil
}

// runBackupLocked creates a full backup. The caller must hold backupMu.
func runBackupLocked() (*BackupManifest, error) {
	if err := os.MkdirAll(backupRoot, 0700); err != nil {
		return nil, err
	}
	if err := os.Chmod(backupRoot, 0700); err != nil {
		return nil, err
	}
	now := time.Now()
	id := now.Format("20060102-150405")
	dir := filepath.Join(backupRoot, id)
	if err := os.MkdirAll(dir, 0700); err != nil {
		return nil, err
	}
	if err := os.Chmod(dir, 0700); err != nil {
		return nil, err
	}
	m := &BackupManifest{ID: id, CreatedAt: now.Format(time.RFC3339), Hostname: displayHostname(), Sizes: map[string]int64{}}

	fail := func(err error) (*BackupManifest, error) {
		_ = os.RemoveAll(dir)
		return nil, err
	}

	// 1) Databases
	sqlPath := filepath.Join(dir, "databases.sql.gz")
	if err := runShellToFile(sqlPath, 30*time.Minute,
		`mariadb-dump --all-databases --single-transaction --quick --routines --triggers --events --default-character-set=utf8mb4 | gzip -c > "$1"`, sqlPath); err != nil {
		return fail(fmt.Errorf("adatbázis mentés: %v", err))
	}
	m.Sizes["databases"] = fileSize(sqlPath)
	m.Parts = append(m.Parts, "databases")

	// 2) Websites: /var/www/<domain> (az Apache alap html mappa és az esetleges régi acme kihagyva)
	if _, err := os.Stat("/var/www"); err == nil {
		wwwPath := filepath.Join(dir, "www.tar.gz")
		if err := runShellToFile(wwwPath, 60*time.Minute, `tar --ignore-failed-read --exclude=var/www/html --exclude=var/www/acme -czf "$1" -C / var/www`, wwwPath); err != nil {
			return fail(fmt.Errorf("weboldalak mentése: %v", err))
		}
		m.Sizes["www"] = fileSize(wwwPath)
		m.Parts = append(m.Parts, "www")
	}

	// 3) Mail
	if _, err := os.Stat("/var/vmail"); err == nil {
		mailPath := filepath.Join(dir, "mail.tar.gz")
		if err := runShellToFile(mailPath, 60*time.Minute, `tar --ignore-failed-read -czf "$1" -C / var/vmail`, mailPath); err != nil {
			return fail(fmt.Errorf("levelezés mentése: %v", err))
		}
		m.Sizes["mail"] = fileSize(mailPath)
		m.Parts = append(m.Parts, "mail")
	}

	// 4) Configuration
	etcPath := filepath.Join(dir, "etc.tar.gz")
	etcPaths := []string{}
	for _, p := range []string{
		"etc/apache2", "etc/bind", "etc/php", "etc/postfix", "etc/dovecot", "etc/rspamd",
		"etc/roundcube", "etc/proftpd", "etc/letsencrypt", "etc/dokypanel", "etc/fail2ban",
		"etc/systemd/system/dokypanel-agent.service", "etc/systemd/system/dokypanel-backup.service",
		"etc/systemd/system/dokypanel-backup.timer", "etc/cron.d/dokypanel", "etc/default/ufw",
		"etc/ssh/sshd_config", "etc/security", "etc/sysctl.d/90-dokypanel.conf",
	} {
		if _, err := os.Stat("/" + p); err == nil {
			etcPaths = append(etcPaths, p)
		}
	}
	args := append([]string{etcPath, "/"}, etcPaths...)
	if err := runShellToFile(etcPath, 10*time.Minute, `tar --ignore-failed-read -czf "$1" -C "$2" "${@:3}"`, args...); err != nil {
		return fail(fmt.Errorf("konfiguráció mentése: %v", err))
	}
	m.Sizes["etc"] = fileSize(etcPath)
	m.Parts = append(m.Parts, "etc")

	var total int64
	for _, s := range m.Sizes {
		total += s
	}
	m.SizeBytes = total
	manifestData, _ := json.MarshalIndent(m, "", "  ")
	if err := os.WriteFile(filepath.Join(dir, "manifest.json"), manifestData, 0600); err != nil {
		return fail(err)
	}

	pruneBackups()
	log.Printf("backup done: %s (%d bytes, parts: %s)", id, total, strings.Join(m.Parts, ","))
	return m, nil
}

// runBackup creates a backup while holding the backup mutex.
func runBackup() (*BackupManifest, error) {
	backupMu.Lock()
	defer backupMu.Unlock()
	return runBackupLocked()
}

func listBackups() []BackupManifest {
	entries, err := os.ReadDir(backupRoot)
	if err != nil {
		return []BackupManifest{}
	}
	out := make([]BackupManifest, 0)
	for _, e := range entries {
		if !e.IsDir() || !backupIDRe.MatchString(e.Name()) {
			continue
		}
		data, err := os.ReadFile(filepath.Join(backupRoot, e.Name(), "manifest.json"))
		if err != nil {
			continue
		}
		var m BackupManifest
		if json.Unmarshal(data, &m) == nil {
			m.ID = e.Name()
			out = append(out, m)
		}
	}
	sort.Slice(out, func(i, j int) bool { return out[i].ID > out[j].ID })
	return out
}

func pruneBackups() {
	list := listBackups()
	for i := backupKeep; i < len(list); i++ {
		_ = os.RemoveAll(filepath.Join(backupRoot, list[i].ID))
	}
}

func (a *Agent) handleBackupRun(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		writeJSONError(w, http.StatusMethodNotAllowed, "method not allowed")
		return
	}
	defer a.invalidateCaches()
	m, err := runBackup()
	if err != nil {
		writeJSONError(w, http.StatusInternalServerError, "a mentés sikertelen: %v", err)
		return
	}
	writeJSON(w, http.StatusOK, map[string]any{"ok": true, "backup": m})
}

func (a *Agent) handleBackupList(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodGet {
		writeJSONError(w, http.StatusMethodNotAllowed, "method not allowed")
		return
	}
	writeJSON(w, http.StatusOK, map[string]any{"ok": true, "backups": listBackups(), "keep": backupKeep})
}

func (a *Agent) handleBackupDelete(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		writeJSONError(w, http.StatusMethodNotAllowed, "method not allowed")
		return
	}
	defer a.invalidateCaches()
	var req struct {
		ID string `json:"id"`
	}
	if err := json.NewDecoder(r.Body).Decode(&req); err != nil || !backupIDRe.MatchString(req.ID) {
		writeJSONError(w, http.StatusBadRequest, "érvénytelen mentés azonosító")
		return
	}
	dir := filepath.Join(backupRoot, req.ID)
	if _, err := os.Stat(dir); err != nil {
		writeJSONError(w, http.StatusNotFound, "a mentés nem található")
		return
	}
	if err := os.RemoveAll(dir); err != nil {
		writeJSONError(w, http.StatusInternalServerError, "a törlés sikertelen: %v", err)
		return
	}
	a.logger.Printf("backup deleted: %s", req.ID)
	writeJSON(w, http.StatusOK, map[string]any{"ok": true})
}

func (a *Agent) handleBackupRestore(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		writeJSONError(w, http.StatusMethodNotAllowed, "method not allowed")
		return
	}
	defer a.invalidateCaches()
	var req struct {
		ID    string   `json:"id"`
		Parts []string `json:"parts"`
	}
	if err := json.NewDecoder(r.Body).Decode(&req); err != nil || !backupIDRe.MatchString(req.ID) {
		writeJSONError(w, http.StatusBadRequest, "hibás kérés")
		return
	}
	dir := filepath.Join(backupRoot, req.ID)
	if _, err := os.Stat(filepath.Join(dir, "manifest.json")); err != nil {
		writeJSONError(w, http.StatusNotFound, "a mentés nem található")
		return
	}
	allowed := map[string]string{
		"databases": "databases.sql.gz", "www": "www.tar.gz", "mail": "mail.tar.gz", "etc": "etc.tar.gz",
	}
	var parts []string
	seen := map[string]bool{}
	for _, p := range req.Parts {
		if f, ok := allowed[p]; ok && !seen[p] {
			if _, err := os.Stat(filepath.Join(dir, f)); err != nil {
				writeJSONError(w, http.StatusBadRequest, "a mentés nem tartalmazza ezt a részt: %s", p)
				return
			}
			seen[p] = true
			parts = append(parts, p)
		}
	}
	if len(parts) == 0 {
		writeJSONError(w, http.StatusBadRequest, "válassz legalább egy visszaállítandó részt")
		return
	}

	backupMu.Lock()
	defer backupMu.Unlock()

	a.logger.Printf("backup restore started: %s parts=%s", req.ID, strings.Join(parts, ","))

	// Safety backup of the current state before overwriting anything.
	safety, err := runBackupLocked()
	if err != nil {
		writeJSONError(w, http.StatusInternalServerError, "a visszaállítás előtti biztonsági mentés sikertelen: %v", err)
		return
	}

	notes := []string{"Visszaállítás előtti biztonsági mentés: " + safety.ID}
	for _, part := range parts {
		file := filepath.Join(dir, allowed[part])
		switch part {
		case "databases":
			if out, err := runCmd(30*time.Minute, "/bin/bash", "-o", "pipefail", "-c", `gunzip -c "$1" | mariadb`, "bash", file); err != nil {
				writeJSON(w, http.StatusOK, map[string]any{"ok": false, "error": "adatbázis visszaállítás: " + lastLines(out, 3), "notes": notes, "safety_backup": safety.ID})
				return
			}
			notes = append(notes, "Adatbázisok visszaállítva.")
		case "www", "mail", "etc":
			if out, err := runCmd(60*time.Minute, "tar", "-xzpf", file, "-C", "/"); err != nil {
				writeJSON(w, http.StatusOK, map[string]any{"ok": false, "error": part + " visszaállítás: " + lastLines(out, 3), "notes": notes, "safety_backup": safety.ID})
				return
			}
			notes = append(notes, part+" visszaállítva.")
		}
	}

	// Reload services so restored configuration and mail data take effect.
	for _, svc := range []string{"apache2", "php8.4-fpm", "php8.5-fpm", "postfix", "dovecot", "rspamd", "named", "proftpd", "fail2ban"} {
		_, _ = runCmd(20*time.Second, "systemctl", "try-reload-or-restart", svc)
	}
	notes = append(notes, "A szolgáltatások újratöltve.")

	writeJSON(w, http.StatusOK, map[string]any{"ok": true, "notes": notes, "safety_backup": safety.ID})
}
