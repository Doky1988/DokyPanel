package main

import (
	"os"
	"path/filepath"
	"testing"
	"time"
)

func stubDpkgVersions(t *testing.T, version *string) {
	t.Helper()
	oldPath, oldFn := dpkgStatusPath, dpkgVersionFn
	t.Cleanup(func() {
		dpkgStatusPath = oldPath
		dpkgVersionFn = oldFn
	})
	p := filepath.Join(t.TempDir(), "status")
	if err := os.WriteFile(p, []byte("initial\n"), 0644); err != nil {
		t.Fatal(err)
	}
	dpkgStatusPath = p
	dpkgVersionFn = func(pkg string) string {
		switch pkg {
		case "rspamd":
			return *version
		case "php8.4-fpm":
			return "8.4.29-1"
		case "php8.5-fpm":
			return "8.5.14-1"
		default:
			return ""
		}
	}
}

func TestVersionCacheRefreshesWhenDpkgStatusChanges(t *testing.T) {
	version := "4.3.4"
	stubDpkgVersions(t, &version)

	c := newVersionCache()
	if got := c.packageVersion("rspamd"); got != version {
		t.Fatalf("initial rspamd = %q, want %q", got, version)
	}

	// Ugyanaz a dpkg stamp és még él a TTL: a cache marad.
	if got := c.packageVersion("rspamd"); got != version {
		t.Fatalf("cached rspamd = %q, want %q", got, version)
	}

	// Új csomagverzió + megváltozott /var/lib/dpkg/status -> azonnali frissítés.
	version = "4.3.5"
	if err := os.WriteFile(dpkgStatusPath, []byte("updated\n"), 0644); err != nil {
		t.Fatal(err)
	}
	future := time.Now().Add(2 * time.Second)
	if err := os.Chtimes(dpkgStatusPath, future, future); err != nil {
		t.Fatal(err)
	}
	if got := c.packageVersion("rspamd"); got != version {
		t.Fatalf("rspamd after dpkg change = %q, want %q", got, version)
	}

	// Explicit invalidate() is immediate, even if the file did not change.
	version = "4.3.6"
	c.invalidate()
	if got := c.packageVersion("rspamd"); got != version {
		t.Fatalf("rspamd after invalidate = %q, want %q", got, version)
	}
}

func TestInvalidateCachesClearsServicesStatusAppInfoAndPackageCache(t *testing.T) {
	a := &Agent{cache: newVersionCache()}
	future := time.Now().Add(time.Hour)
	a.servicesExpires = future
	a.statusExpires = future
	a.appInfoExpires = future
	a.cache.expires = future

	a.invalidateCaches()

	if !a.servicesExpires.IsZero() || !a.statusExpires.IsZero() || !a.appInfoExpires.IsZero() || !a.cache.expires.IsZero() {
		t.Fatalf("caches not invalidated: services=%v status=%v app=%v version=%v",
			a.servicesExpires, a.statusExpires, a.appInfoExpires, a.cache.expires)
	}
}

func TestCachedAppInfoRefreshesWhenDpkgStatusChanges(t *testing.T) {
	version := "4.3.4"
	stubDpkgVersions(t, &version)

	a := &Agent{cache: newVersionCache()}
	if info := a.cachedAppInfo(); info.Rspamd != "4.3.4" {
		t.Fatalf("initial Rspamd = %q", info.Rspamd)
	}

	version = "4.3.5"
	if err := os.WriteFile(dpkgStatusPath, []byte("updated\n"), 0644); err != nil {
		t.Fatal(err)
	}
	future := time.Now().Add(2 * time.Second)
	if err := os.Chtimes(dpkgStatusPath, future, future); err != nil {
		t.Fatal(err)
	}
	if info := a.cachedAppInfo(); info.Rspamd != "4.3.5" {
		t.Fatalf("Rspamd after dpkg change = %q", info.Rspamd)
	}
}

func TestCachedAppInfoRefreshesWhenPmaOrRoundcubeDirChanges(t *testing.T) {
	version := "4.3.4"
	stubDpkgVersions(t, &version)
	oldPma, oldRc := pmaDir, rcDir
	t.Cleanup(func() { pmaDir, rcDir = oldPma, oldRc })
	pmaDir = t.TempDir()
	rcDir = t.TempDir()
	if err := os.WriteFile(filepath.Join(pmaDir, "RELEASE-DATE-5.2.3"), nil, 0644); err != nil {
		t.Fatal(err)
	}

	a := &Agent{cache: newVersionCache()}
	if info := a.cachedAppInfo(); info.PhpMyAdmin != "5.2.3" {
		t.Fatalf("initial phpMyAdmin = %q", info.PhpMyAdmin)
	}

	// A phpMyAdmin frissítés könyvtárcserével jár: az appinfo cache-nek frissülnie kell.
	newPma := t.TempDir()
	if err := os.WriteFile(filepath.Join(newPma, "RELEASE-DATE-5.2.4"), nil, 0644); err != nil {
		t.Fatal(err)
	}
	pmaDir = newPma
	future := time.Now().Add(2 * time.Second)
	if err := os.Chtimes(newPma, future, future); err != nil {
		t.Fatal(err)
	}
	if info := a.cachedAppInfo(); info.PhpMyAdmin != "5.2.4" {
		t.Fatalf("phpMyAdmin after dir change = %q", info.PhpMyAdmin)
	}
}
