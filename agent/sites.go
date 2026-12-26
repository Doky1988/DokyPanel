package main

import (
	"encoding/json"
	"fmt"
	"net/http"
	"os"
	"os/user"
	"path/filepath"
	"strconv"
	"strings"
	"time"
)

const sitesBase = "/var/www/vhosts"
const acmeWebroot = "/var/www/acme"

var supportedPHPVersions = map[string]bool{"8.4": true, "8.5": true}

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
// and shell, and adds www-data to its group so Apache can read the files.
func ensureSiteUser(username, home string) error {
	if _, err := runCmd(10*time.Second, "id", username); err != nil {
		if out, err := runCmd(20*time.Second, "useradd", "--user-group", "--home-dir", home, "--shell", "/usr/sbin/nologin", "--no-create-home", username); err != nil {
			return fmt.Errorf("a felhasználó létrehozása sikertelen: %s", out)
		}
	} else {
		_, _ = runCmd(10*time.Second, "usermod", "--home-dir", home, "--shell", "/usr/sbin/nologin", username)
	}
	if out, err := runCmd(10*time.Second, "usermod", "-aG", username, "www-data"); err != nil {
		return fmt.Errorf("a www-data csoportba rendezés sikertelen: %s", out)
	}
	return nil
}

func ensureSiteDirs(username, home, domain string) error {
	uid, gid, err := lookupUIDGID(username)
	if err != nil {
		return fmt.Errorf("a felhasználó nem található: %v", err)
	}
	// The parent directory must be traversable for www-data (Apache); each site
	// home is still 0750 and only its own group (with www-data) can enter it.
	if err := os.MkdirAll(sitesBase, 0755); err != nil {
		return err
	}
	if err := os.Chmod(sitesBase, 0755); err != nil {
		return err
	}
	for _, d := range []struct {
		path string
		mode os.FileMode
	}{
		{home, 0750},
		{filepath.Join(home, "public"), 0755},
		{filepath.Join(home, "logs"), 0750},
	} {
		if err := os.MkdirAll(d.path, d.mode); err != nil {
			return err
		}
		if err := os.Chmod(d.path, d.mode); err != nil {
			return err
		}
		if err := os.Chown(d.path, uid, gid); err != nil {
			return err
		}
	}
	// Starter page, only when the webroot has no index file yet.
	idx := filepath.Join(home, "public", "index.html")
	if _, err := os.Stat(idx); os.IsNotExist(err) {
		page := fmt.Sprintf(`<!doctype html>
<html lang="hu">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>%s</title></head>
<body style="margin:0;font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:#f5f7fb;color:#0f172a;display:grid;place-items:center;min-height:100vh">
<div style="text-align:center;padding:24px">
<h1 style="margin:0 0 8px;font-size:28px">%s</h1>
<p style="margin:0;color:#64748b">A weboldal elkészült. Töltsd fel a tartalmat a <code>public/</code> könyvtárba (FTP-vel vagy SFTP-vel).</p>
</div>
</body>
</html>
`, domain, domain)
		if err := os.WriteFile(idx, []byte(page), 0644); err == nil {
			_ = os.Chown(idx, uid, gid)
		}
	}
	return nil
}

func sitePoolTemplate(p SitePayload) string {
	docroot := filepath.Join(p.Home, "public")
	socket := siteSocketPath(p.ID, p.PHPVersion)
	return fmt.Sprintf(`; DokyPanel által kezelt PHP-FPM pool – ne szerkeszd kézzel.
[dokypanel-site-%d]
user = %s
group = %s
listen = %s
listen.owner = %s
listen.group = www-data
listen.mode = 0660

pm = dynamic
pm.max_children = 10
pm.start_servers = 2
pm.min_spare_servers = 1
pm.max_spare_servers = 3
pm.max_requests = 500

chdir = %s
php_admin_value[open_basedir] = %s:/tmp:/usr/share/php
php_admin_value[upload_tmp_dir] = /tmp
php_admin_value[session.save_path] = /tmp
php_admin_value[error_log] = %s
php_admin_flag[log_errors] = on
php_admin_flag[display_errors] = off
php_admin_value[memory_limit] = 256M
php_admin_value[upload_max_filesize] = 64M
php_admin_value[post_max_size] = 64M
php_admin_value[max_execution_time] = 120
php_admin_flag[expose_php] = off
`, p.ID, p.User, p.User, socket, p.User, docroot, p.Home, filepath.Join(p.Home, "logs", "php-error.log"))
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
        Options -Indexes +FollowSymLinks
        AllowOverride All
        Require all granted
    </Directory>`, docroot)

	if !p.SSL {
		return fmt.Sprintf(`# DokyPanel weboldal: %s
<VirtualHost *:80>
    ServerName %s%s
    DocumentRoot %s

    Alias /.well-known/acme-challenge/ %s/.well-known/acme-challenge/
    <Directory %s>
        Options FollowSymLinks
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
        Options FollowSymLinks
        AllowOverride None
        Require all granted
    </Directory>

    RewriteEngine On
    RewriteCond %%{REQUEST_URI} !^/\.well-known/acme-challenge/
    RewriteRule ^ https://%%{HTTP_HOST}%%{REQUEST_URI} [R=301,L]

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
        Options FollowSymLinks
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

// removeStalePools removes pool files of this site that belong to other PHP versions
// and reloads those FPM services, so only the selected PHP version serves the site.
func (a *Agent) removeStalePools(id int, keepVersion string) {
	for v := range supportedPHPVersions {
		if v == keepVersion {
			continue
		}
		path := sitePoolPath(id, v)
		if _, err := os.Stat(path); err == nil {
			if err := removeIfExists(path); err == nil {
				a.logger.Printf("site %d: removed stale php%s pool", id, v)
				_, _ = reloadService("php"+v+"-fpm", "reload")
			}
		}
	}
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

func reloadService(name, action string) (string, error) {
	return runCmd(30*time.Second, "systemctl", action, name)
}

func (a *Agent) handleSiteApply(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		writeJSONError(w, http.StatusMethodNotAllowed, "method not allowed")
		return
	}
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
	a.removeStalePools(p.ID, p.PHPVersion)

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
		for _, v := range removeAllPools(p.ID) {
			_, _ = reloadService("php"+v+"-fpm", "reload")
		}
		_, err1 := reloadService(fpmService, "reload")
		_, err2 := reloadService("apache2", "reload")
		if err1 != nil || err2 != nil {
			restore()
			_, _ = reloadService(fpmService, "reload")
			_, _ = reloadService("apache2", "reload")
			writeJSONError(w, http.StatusInternalServerError, "a szolgáltatások újratöltése sikertelen")
			return
		}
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

	if err := writeFile(poolPath, []byte(sitePoolTemplate(p)), 0644); err != nil {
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

	if out, err := reloadService(fpmService, "reload"); err != nil {
		restore()
		_, _ = reloadService(fpmService, "reload")
		writeJSONError(w, http.StatusInternalServerError, "PHP-FPM újratöltés sikertelen: %s", lastLines(out, 5))
		return
	}
	if out, err := reloadService("apache2", "reload"); err != nil {
		restore()
		_, _ = reloadService(fpmService, "reload")
		_, _ = reloadService("apache2", "reload")
		writeJSONError(w, http.StatusInternalServerError, "Apache újratöltés sikertelen: %s", lastLines(out, 5))
		return
	}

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
	for _, v := range removeAllPools(req.ID) {
		_, _ = reloadService("php"+v+"-fpm", "reload")
	}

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
	for v := range supportedPHPVersions {
		_, _ = reloadService("php"+v+"-fpm", "reload")
	}
	_, _ = reloadService("apache2", "reload")
	writeJSON(w, http.StatusOK, map[string]any{"ok": true})
}

func lastLines(s string, n int) string {
	lines := strings.Split(strings.TrimSpace(s), "\n")
	if len(lines) > n {
		lines = lines[len(lines)-n:]
	}
	return strings.Join(lines, " | ")
}
