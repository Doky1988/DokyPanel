package main

import (
	"errors"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"syscall"
	"testing"
)

func TestSiteVhostTemplateUsesSymlinkSafeApacheOptions(t *testing.T) {
	for _, ssl := range []bool{false, true} {
		p := SitePayload{
			ID: 1, Domain: "example.com", PHPVersion: "8.4",
			User: "web1", Home: "/var/www/example.com", Enabled: true, SSL: ssl,
		}
		vhost := siteVhostTemplate(p)
		for _, want := range []string{
			"Options -Indexes -Includes -ExecCGI -MultiViews -FollowSymLinks +SymLinksIfOwnerMatch",
			"AllowOverride FileInfo AuthConfig Limit Indexes Options=Indexes",
		} {
			if !strings.Contains(vhost, want) {
				t.Errorf("ssl=%v vhost missing %q", ssl, want)
			}
		}
		if strings.Contains(vhost, "+FollowSymLinks") || strings.Contains(vhost, "AllowOverride All") {
			t.Errorf("ssl=%v vhost still allows unrestricted symlinks/htaccess overrides", ssl)
		}
	}
}

func TestHardenSiteVhostContent(t *testing.T) {
	old := `# legacy
<Directory /var/www/example.com/public>
        Options -Indexes +FollowSymLinks
        AllowOverride All
        Require all granted
</Directory>
<Directory /var/lib/acme/.well-known/acme-challenge>
        Options FollowSymLinks
        AllowOverride None
</Directory>
RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=301,L]
`
	updated, changed := hardenSiteVhostContent(old)
	if !changed {
		t.Fatal("legacy vhost was not changed")
	}
	for _, want := range []string{
		"Options -Indexes -Includes -ExecCGI -MultiViews -FollowSymLinks +SymLinksIfOwnerMatch",
		"Options -FollowSymLinks +SymLinksIfOwnerMatch",
		"AllowOverride FileInfo AuthConfig Limit Indexes Options=Indexes",
		"RewriteRule ^ https://%{SERVER_NAME}%{REQUEST_URI} [R=301,L]",
	} {
		if !strings.Contains(updated, want) {
			t.Errorf("hardened vhost missing %q:\n%s", want, updated)
		}
	}
	if strings.Contains(updated, "+FollowSymLinks") || strings.Contains(updated, "AllowOverride All") || strings.Contains(updated, "%{HTTP_HOST}") {
		t.Errorf("hardened vhost still contains legacy directives:\n%s", updated)
	}
	if again, changed := hardenSiteVhostContent(updated); changed || again != updated {
		t.Fatalf("hardening must be idempotent")
	}
}

func TestHardenSiteVhostsAtValidatesAndRestoresOnFailure(t *testing.T) {
	oldTest, oldReload := siteApacheConfigTest, siteApacheReload
	t.Cleanup(func() { siteApacheConfigTest, siteApacheReload = oldTest, oldReload })

	dir := t.TempDir()
	legacy := "Options -Indexes +FollowSymLinks\nAllowOverride All\n"
	siteConf := filepath.Join(dir, "dokypanel-site-1.conf")
	if err := os.WriteFile(siteConf, []byte(legacy), 0644); err != nil {
		t.Fatal(err)
	}
	other := filepath.Join(dir, "other.conf")
	if err := os.WriteFile(other, []byte(legacy), 0644); err != nil {
		t.Fatal(err)
	}

	siteApacheConfigTest = func() (string, error) { return "Syntax OK", nil }
	n, err := hardenSiteVhostsAt(dir)
	if err != nil || n != 1 {
		t.Fatalf("harden = %d, %v; want 1, nil", n, err)
	}
	got, _ := os.ReadFile(siteConf)
	if !strings.Contains(string(got), "SymLinksIfOwnerMatch") || strings.Contains(string(got), "AllowOverride All") {
		t.Fatalf("site vhost not hardened: %s", got)
	}
	otherGot, _ := os.ReadFile(other)
	if string(otherGot) != legacy {
		t.Fatalf("unrelated vhost must not be modified")
	}

	// Validation failure restores the original file.
	if err := os.WriteFile(siteConf, []byte(legacy), 0644); err != nil {
		t.Fatal(err)
	}
	siteApacheConfigTest = func() (string, error) { return "Syntax error", errors.New("exit 1") }
	if _, err := hardenSiteVhostsAt(dir); err == nil {
		t.Fatal("configtest failure must be reported")
	}
	restored, _ := os.ReadFile(siteConf)
	if string(restored) != legacy {
		t.Fatalf("failed configtest must restore the legacy vhost, got: %s", restored)
	}
}

func TestEnsureSiteDirsRejectsSymlinkedHomePublicAndLogs(t *testing.T) {
	if _, err := os.Stat("/proc/self/fd"); err != nil {
		t.Skip("/proc/self/fd not available")
	}
	uid, gid := os.Getuid(), os.Getgid()

	t.Run("home symlink", func(t *testing.T) {
		base := t.TempDir()
		outside := t.TempDir()
		if err := os.Symlink(outside, filepath.Join(base, "example.com")); err != nil {
			t.Fatal(err)
		}
		err := ensureSiteDirsWithIDs(base, filepath.Join(base, "example.com"), "example.com", uid, gid, uid, gid)
		if err == nil {
			t.Fatal("symlinked home must be rejected")
		}
		fi, _ := os.Lstat(outside)
		if fi.Mode()&os.ModeSymlink != 0 || !fi.IsDir() {
			t.Fatalf("outside target modified in an unexpected way")
		}
	})

	t.Run("public symlink", func(t *testing.T) {
		base := t.TempDir()
		home := filepath.Join(base, "example.com")
		if err := os.MkdirAll(home, 0750); err != nil {
			t.Fatal(err)
		}
		outside := t.TempDir()
		if err := os.Symlink(outside, filepath.Join(home, "public")); err != nil {
			t.Fatal(err)
		}
		err := ensureSiteDirsWithIDs(base, home, "example.com", uid, gid, uid, gid)
		if err == nil {
			t.Fatal("symlinked public must be rejected")
		}
		var st syscall.Stat_t
		if err := syscall.Stat(outside, &st); err != nil {
			t.Fatal(err)
		}
		if int(st.Uid) != uid || int(st.Gid) != gid {
			t.Fatalf("outside directory ownership changed")
		}
	})

	t.Run("logs symlink", func(t *testing.T) {
		base := t.TempDir()
		home := filepath.Join(base, "example.com")
		if err := os.MkdirAll(filepath.Join(home, "public"), 0755); err != nil {
			t.Fatal(err)
		}
		outside := t.TempDir()
		if err := os.Symlink(outside, filepath.Join(home, "logs")); err != nil {
			t.Fatal(err)
		}
		if err := ensureSiteDirsWithIDs(base, home, "example.com", uid, gid, uid, gid); err == nil {
			t.Fatal("symlinked logs must be rejected")
		}
	})
}

func TestEnsureSiteDirsBuildsPublicAccessWithoutWWWDataGroup(t *testing.T) {
	oldSetfacl, oldChgrp, oldFind := siteSetfacl, siteChgrp, siteFind
	oldEnv := panelEnvFile
	t.Cleanup(func() {
		siteSetfacl, siteChgrp, siteFind = oldSetfacl, oldChgrp, oldFind
		panelEnvFile = oldEnv
	})
	panelEnvFile = filepath.Join(t.TempDir(), "panel.env")
	if err := os.WriteFile(panelEnvFile, []byte("DOKYPANEL_PANEL_HOST=panel.example.com\n"), 0644); err != nil {
		t.Fatal(err)
	}

	var calls [][]string
	siteSetfacl = func(args ...string) (string, error) {
		calls = append(calls, append([]string{"setfacl"}, args...))
		return "", nil
	}
	siteChgrp = func(args ...string) (string, error) {
		calls = append(calls, append([]string{"chgrp"}, args...))
		return "", nil
	}
	siteFind = func(args ...string) (string, error) {
		calls = append(calls, append([]string{"find"}, args...))
		return "", nil
	}

	base := t.TempDir()
	home := filepath.Join(base, "example.com")
	uid, gid := os.Getuid(), os.Getgid()
	if err := ensureSiteDirsWithIDs(base, home, "example.com", uid, gid, uid, gid); err != nil {
		t.Fatalf("ensureSiteDirsWithIDs: %v", err)
	}
	fi, err := os.Stat(filepath.Join(home, "public"))
	if err != nil || !fi.IsDir() {
		t.Fatalf("public directory missing: %v", err)
	}
	if fi.Mode()&os.ModeSetgid == 0 {
		t.Errorf("public directory must have setgid bit, mode=%v", fi.Mode())
	}
	if fi, err := os.Stat(filepath.Join(home, "logs")); err != nil || !fi.IsDir() {
		t.Fatalf("logs directory missing: %v", err)
	}
	idx, err := os.ReadFile(filepath.Join(home, "public", "index.html"))
	if err != nil || !strings.Contains(string(idx), "example.com") {
		t.Fatalf("starter page missing/invalid: %v", err)
	}

	var setfaclArgs, chgrpArgs, findArgs []string
	for _, c := range calls {
		switch c[0] {
		case "setfacl":
			setfaclArgs = c
		case "chgrp":
			chgrpArgs = c
		case "find":
			findArgs = c
		}
	}
	if len(setfaclArgs) == 0 || !strings.Contains(strings.Join(setfaclArgs, " "), "u:"+strconv.Itoa(uid)+":--x") {
		t.Errorf("home ACL traverse for www-data missing: %v", setfaclArgs)
	}
	if !strings.Contains(strings.Join(setfaclArgs, " "), "/proc/"+strconv.Itoa(os.Getpid())+"/fd/") {
		t.Errorf("setfacl must be anchored to an opened directory fd: %v", setfaclArgs)
	}
	if len(chgrpArgs) == 0 || !strings.Contains(strings.Join(chgrpArgs, " "), "-R -P "+strconv.Itoa(gid)) {
		t.Errorf("recursive public chgrp missing: %v", chgrpArgs)
	}
	if len(findArgs) == 0 || !strings.Contains(strings.Join(findArgs, " "), "chmod g+s") {
		t.Errorf("public setgid propagation missing: %v", findArgs)
	}
}

func TestSiteIsolationMigrationMarkerIsBumpedToV2(t *testing.T) {
	// A v1 marker a setgid hibás migráció után is kiíródott, ezért a javított
	// migrációnak új markernel kell újra lefutnia a meglévő szervereken.
	if siteIsolationMarker != "/var/lib/dokypanel/site-isolation-v2" {
		t.Fatalf("siteIsolationMarker = %q, want /var/lib/dokypanel/site-isolation-v2", siteIsolationMarker)
	}
}
