package main

import (
	"net/http"
	"os"
	"path/filepath"
	"regexp"
	"runtime"
	"sort"
	"strings"
	"time"
)

var roundcubeVersionRe = regexp.MustCompile(`define\('RCUBE_VERSION',\s*'([^']+)'\)`)
var trailingLetterVersionRe = regexp.MustCompile(`^(\d+(?:\.\d+)+)\.([a-z])$`)
var phpBinaryTargetRe = regexp.MustCompile(`^php(\d+\.\d+)$`)
var defaultPHPBinary = "/usr/bin/php"

// normalizeAppVersion turns a Debian package version into a short display version:
//
//	1:9.20.30-1~deb13u1          -> 9.20.30
//	1:11.8.9+ds-0+deb13u1        -> 11.8.9
//	1.3.8.c+dfsg-4+deb13u5       -> 1.3.8c
//	1:2.4.1+dfsg1-6+deb13u7      -> 2.4.1
//	4.3.4-1~861c9d4~trixie       -> 4.3.4
func normalizeAppVersion(raw string) string {
	v := strings.TrimSpace(raw)
	if v == "" {
		return ""
	}
	if i := strings.Index(v, ":"); i >= 0 {
		v = v[i+1:]
	}
	if i := strings.Index(v, "-"); i >= 0 {
		v = v[:i]
	}
	if i := strings.Index(v, "+"); i >= 0 {
		v = v[:i]
	}
	if m := trailingLetterVersionRe.FindStringSubmatch(v); m != nil {
		v = m[1] + m[2]
	}
	return v
}

func cleanKernelVersion(raw string) string {
	v := strings.TrimSpace(raw)
	if i := strings.Index(v, "+"); i > 0 {
		v = v[:i]
	}
	return v
}

func roundcubeVersionFrom(path string) string {
	data, err := os.ReadFile(path)
	if err != nil {
		return ""
	}
	m := roundcubeVersionRe.FindSubmatch(data)
	if m == nil {
		return ""
	}
	return string(m[1])
}

func appPackageVersion(pkg string) string {
	out, err := runCmd(5*time.Second, "dpkg-query", "-W", "-f=${Version}", pkg)
	if err != nil {
		return ""
	}
	return normalizeAppVersion(out)
}

// defaultPHPFromTarget derives the default PHP version from the resolved
// /usr/bin/php symlink target (e.g. php8.4) and the available version map.
func defaultPHPFromTarget(target string, versions map[string]string) string {
	m := phpBinaryTargetRe.FindStringSubmatch(filepath.Base(target))
	if m == nil {
		return ""
	}
	return normalizeAppVersion(versions[m[1]])
}

func defaultPHPVersion(a *Agent) string {
	versions := map[string]string{}
	if a != nil && a.cache != nil {
		versions = a.cache.phpVersions()
	}
	if target, err := filepath.EvalSymlinks(defaultPHPBinary); err == nil {
		if v := defaultPHPFromTarget(target, versions); v != "" {
			return v
		}
	}
	if out, err := runCmd(5*time.Second, "php", "-r", "echo PHP_VERSION;"); err == nil {
		if v := normalizeAppVersion(strings.TrimSpace(out)); v != "" {
			return v
		}
	}
	keys := make([]string, 0, len(versions))
	for k := range versions {
		keys = append(keys, k)
	}
	sort.Strings(keys)
	for _, k := range keys {
		if v := normalizeAppVersion(versions[k]); v != "" {
			return v
		}
	}
	return ""
}

type AppInfo struct {
	OS         string            `json:"os"`
	Arch       string            `json:"arch"`
	Kernel     string            `json:"kernel"`
	Go         string            `json:"go"`
	Apache     string            `json:"apache"`
	Bind       string            `json:"bind"`
	PHP        map[string]string `json:"php"`
	DefaultPHP string            `json:"default_php"`
	MariaDB    string            `json:"mariadb"`
	ProFTPD    string            `json:"proftpd"`
	Postfix    string            `json:"postfix"`
	Dovecot    string            `json:"dovecot"`
	Rspamd     string            `json:"rspamd"`
	ClamAV     string            `json:"clamav"`
	PhpMyAdmin string            `json:"phpmyadmin"`
	Roundcube  string            `json:"roundcube"`
	OpenSSL    string            `json:"openssl"`
	Curl       string            `json:"curl"`
	Redis      string            `json:"redis"`
	Certbot    string            `json:"certbot"`
}

// packageVersionCached uses the shared 10-minute VersionCache for packages that
// are already tracked there (services and PHP), avoiding repeated dpkg-query runs.
func (a *Agent) packageVersionCached(pkg string) string {
	if a != nil && a.cache != nil {
		if v := normalizeAppVersion(a.cache.packageVersion(pkg)); v != "" {
			return v
		}
	}
	return appPackageVersion(pkg)
}

func collectAppInfo(a *Agent) AppInfo {
	php := map[string]string{}
	if a != nil && a.cache != nil {
		for k, v := range a.cache.phpVersions() {
			if nv := normalizeAppVersion(v); nv != "" {
				php[k] = nv
			}
		}
	}
	pkg := func(name string) string {
		if a != nil {
			return a.packageVersionCached(name)
		}
		return appPackageVersion(name)
	}
	pma := phpMyAdminInstalledVersion()
	return AppInfo{
		OS:         readOSRelease(),
		Arch:       runtime.GOARCH,
		Kernel:     cleanKernelVersion(readKernel()),
		Go:         normalizeGoVersion(goRuntimeVersion()),
		Apache:     pkg("apache2"),
		Bind:       pkg("bind9"),
		PHP:        php,
		DefaultPHP: defaultPHPVersion(a),
		MariaDB:    pkg("mariadb-server"),
		ProFTPD:    pkg("proftpd-core"),
		Postfix:    pkg("postfix"),
		Dovecot:    pkg("dovecot-core"),
		Rspamd:     pkg("rspamd"),
		ClamAV:     pkg("clamav-daemon"),
		PhpMyAdmin: pma,
		Roundcube:  roundcubeInstalledVersion(),
		OpenSSL:    pkg("openssl"),
		Curl:       pkg("curl"),
		Redis:      pkg("redis-server"),
		Certbot:    pkg("certbot"),
	}
}

// cachedAppInfo caches the installed application versions for 5 minutes.
func (a *Agent) cachedAppInfo() AppInfo {
	a.appInfoMu.Lock()
	defer a.appInfoMu.Unlock()
	stamp := currentAppVersionStamp()
	if time.Now().Before(a.appInfoExpires) && stamp == a.appInfoStamp {
		return a.appInfoCache
	}
	info := collectAppInfo(a)
	a.appInfoCache = info
	a.appInfoStamp = stamp
	a.appInfoExpires = time.Now().Add(5 * time.Minute)
	return info
}

// handleAppInfo returns the installed versions of the server software shown in
// the panel's "Alkalmazások" card.
func (a *Agent) handleAppInfo(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodGet {
		writeJSONError(w, http.StatusMethodNotAllowed, "method not allowed")
		return
	}
	writeJSON(w, http.StatusOK, map[string]any{"ok": true, "info": a.cachedAppInfo()})
}
