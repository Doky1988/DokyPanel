package main

import (
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"net/http"
	"net/http/httptest"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"testing"
)

func rcWriteBootstrap(t *testing.T, dir, version string) {
	t.Helper()
	path := filepath.Join(dir, "program", "lib", "Roundcube", "bootstrap.php")
	if err := os.MkdirAll(filepath.Dir(path), 0755); err != nil {
		t.Fatal(err)
	}
	content := "<?php\ndefine('RCUBE_VERSION', '" + version + "');\n"
	if err := os.WriteFile(path, []byte(content), 0644); err != nil {
		t.Fatal(err)
	}
}

func rcMakeReleaseTarball(t *testing.T, base, version string) (string, string) {
	t.Helper()
	src := filepath.Join(base, "src")
	root := filepath.Join(src, "roundcubemail-"+version)
	rcWriteBootstrap(t, root, version)
	for _, d := range []string{"config", "plugins/password", "bin", "SQL"} {
		if err := os.MkdirAll(filepath.Join(root, d), 0755); err != nil {
			t.Fatal(err)
		}
	}
	tarPath := filepath.Join(base, "roundcube-"+version+".tar.gz")
	if out, err := exec.Command("tar", "-czf", tarPath, "-C", src, "roundcubemail-"+version).CombinedOutput(); err != nil {
		t.Fatalf("tar failed: %v %s", err, out)
	}
	data, err := os.ReadFile(tarPath)
	if err != nil {
		t.Fatal(err)
	}
	sum := sha256.Sum256(data)
	return tarPath, hex.EncodeToString(sum[:])
}

type rcTestEnv struct {
	base         string
	restoreCalls int
	updateCalls  int
	server       *httptest.Server
}

func rcPrepareTest(t *testing.T, installed, latest string) *rcTestEnv {
	t.Helper()
	oldRC, oldConfig, oldPass, oldBackup, oldURL := rcDir, rcConfigTarget, rcPasswordConfigTarget, rcBackupDir, rcLatestURL
	oldDump, oldRestore, oldUpdate, oldAfter := rcDBDumpHook, rcDBRestoreHook, rcDBUpdateHook, rcAfterSwapHook
	oldFPM := pmaReloadFPMHook
	oldEnv := panelEnvFile
	oldCache := rcCache
	oldValidateURL := rcValidateDownloadURL
	t.Cleanup(func() {
		rcDir, rcConfigTarget, rcPasswordConfigTarget, rcBackupDir, rcLatestURL = oldRC, oldConfig, oldPass, oldBackup, oldURL
		rcDBDumpHook, rcDBRestoreHook, rcDBUpdateHook, rcAfterSwapHook = oldDump, oldRestore, oldUpdate, oldAfter
		pmaReloadFPMHook = oldFPM
		panelEnvFile = oldEnv
		rcCache = oldCache
		rcValidateDownloadURL = oldValidateURL
	})
	rcValidateDownloadURL = func(string) bool { return true }

	base := t.TempDir()
	rcDir = filepath.Join(base, "opt", "roundcube")
	rcWriteBootstrap(t, rcDir, installed)
	for _, d := range []string{"config", "plugins/password"} {
		if err := os.MkdirAll(filepath.Join(rcDir, d), 0755); err != nil {
			t.Fatal(err)
		}
	}
	rcConfigTarget = filepath.Join(base, "etc-config.php")
	rcPasswordConfigTarget = filepath.Join(base, "etc-password.php")
	_ = os.WriteFile(rcConfigTarget, []byte("<?php // config"), 0640)
	_ = os.WriteFile(rcPasswordConfigTarget, []byte("<?php // password"), 0640)
	rcBackupDir = filepath.Join(base, "backups")
	panelEnvFile = filepath.Join(base, "empty.env")
	_ = os.WriteFile(panelEnvFile, nil, 0644)
	rcCache = &rcLatestCache{}
	rcAfterSwapHook = nil
	pmaReloadFPMHook = func() error { return nil }

	env := &rcTestEnv{base: base}
	rcDBDumpHook = func(path string) error { return os.WriteFile(path, []byte("-- db dump"), 0600) }
	rcDBRestoreHook = func(path string) error {
		env.restoreCalls++
		return nil
	}
	rcDBUpdateHook = func(dir string) error {
		env.updateCalls++
		return nil
	}

	_, digest := rcMakeReleaseTarball(t, base, latest)
	tarPath := filepath.Join(base, "roundcube-"+latest+".tar.gz")
	env.server = httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		switch r.URL.Path {
		case "/releases/latest":
			resp := map[string]any{
				"tag_name":     latest,
				"published_at": "2026-12-01T10:00:00Z",
				"assets": []map[string]any{
					{
						"name":                 "roundcubemail-" + latest + "-complete.tar.gz",
						"browser_download_url": "http://" + r.Host + "/download/roundcube.tar.gz",
						"digest":               "sha256:" + digest,
					},
				},
			}
			_ = json.NewEncoder(w).Encode(resp)
		case "/download/roundcube.tar.gz":
			http.ServeFile(w, r, tarPath)
		default:
			http.NotFound(w, r)
		}
	}))
	t.Cleanup(env.server.Close)
	rcLatestURL = env.server.URL + "/releases/latest"
	return env
}

func TestRoundcubeBranchAndReleaseParsing(t *testing.T) {
	if roundcubeBranch("1.7.7") != "1.7" || roundcubeBranch("v1.8.0") != "1.8" {
		t.Errorf("branch parsing wrong")
	}
	body := `{"tag_name":"1.7.8","published_at":"2026-12-01T10:00:00Z","assets":[
		{"name":"roundcubemail-1.7.8-complete.tar.gz","browser_download_url":"https://github.com/roundcube/roundcubemail/releases/download/1.7.8/roundcubemail-1.7.8-complete.tar.gz","digest":"sha256:0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef"}]}`
	rel, err := parseRoundcubeRelease([]byte(body))
	if err != nil {
		t.Fatalf("parse failed: %v", err)
	}
	if rel.Version != "1.7.8" || rel.Date != "2026-12-01" || !strings.HasPrefix(rel.URL, "https://github.com/") || !strings.HasPrefix(rel.Digest, "0123456789") {
		t.Fatalf("unexpected release: %#v", rel)
	}
	if _, err := parseRoundcubeRelease([]byte(`{"tag_name":"1.7.8","assets":[{"name":"roundcubemail-1.7.8-complete.tar.gz","browser_download_url":"http://example.test/rc.tar.gz","digest":"sha256:0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef"}]}`)); err == nil {
		t.Errorf("non-GitHub download URL must be rejected")
	}
	if _, err := parseRoundcubeRelease([]byte(`{"tag_name":"1.7.8","assets":[{"name":"roundcubemail-1.7.8-complete.tar.gz","browser_download_url":"x"}]}`)); err == nil {
		t.Errorf("missing digest must be rejected")
	}
	if _, err := parseRoundcubeRelease([]byte(`not json`)); err == nil {
		t.Errorf("invalid json must be rejected")
	}
}

func TestRoundcubeStatusAndUpdateWithRollback(t *testing.T) {
	env := rcPrepareTest(t, "1.7.7", "1.7.8")

	st := roundcubeStatus()
	if st["installed"] != "1.7.7" || st["latest"] != "1.7.8" || st["can_update"] != true || st["update_available"] != true {
		t.Fatalf("status unexpected: %#v", st)
	}

	// sikeres frissítés
	res, err := runRoundcubeUpdate(false, "")
	if err != nil {
		t.Fatalf("update failed: %v", err)
	}
	if res["previous"] != "1.7.7" || res["installed"] != "1.7.8" || res["verified"] != true {
		t.Fatalf("result unexpected: %#v", res)
	}
	if got := roundcubeInstalledVersion(); got != "1.7.8" {
		t.Fatalf("installed version = %q, want 1.7.8", got)
	}
	if link, err := os.Readlink(filepath.Join(rcDir, "config", "config.inc.php")); err != nil || link != rcConfigTarget {
		t.Fatalf("config symlink wrong: %q %v", link, err)
	}
	if link, err := os.Readlink(filepath.Join(rcDir, "plugins", "password", "config.inc.php")); err != nil || link != rcPasswordConfigTarget {
		t.Fatalf("password symlink wrong: %q %v", link, err)
	}
	if env.updateCalls != 1 || env.restoreCalls != 0 {
		t.Fatalf("db calls update=%d restore=%d", env.updateCalls, env.restoreCalls)
	}
	for _, pattern := range []string{"roundcube-1.7.7-*.tar.gz", "roundcube-db-1.7.7-*.sql.gz"} {
		m, _ := filepath.Glob(filepath.Join(rcBackupDir, pattern))
		if len(m) != 1 {
			t.Fatalf("missing backup %s: %v", pattern, m)
		}
	}

	// már naprakész -> hiba force nélkül
	if _, err := runRoundcubeUpdate(false, ""); err == nil || !strings.Contains(err.Error(), "naprakész") {
		t.Fatalf("expected up-to-date error, got %v", err)
	}

	// rollback: utóellenőrzés hibát jelez -> fájl és adatbázis visszaáll
	env2 := rcPrepareTest(t, "1.7.7", "1.7.8")
	rcAfterSwapHook = func() error { return fmt.Errorf("szimulált ellenőrzési hiba") }
	_, err = runRoundcubeUpdate(false, "")
	if err == nil || !strings.Contains(err.Error(), "visszaállítva") {
		t.Fatalf("expected rollback error, got %v", err)
	}
	if got := roundcubeInstalledVersion(); got != "1.7.7" {
		t.Fatalf("after rollback version = %q, want 1.7.7", got)
	}
	if env2.restoreCalls != 1 {
		t.Fatalf("database restore calls = %d, want 1", env2.restoreCalls)
	}
}
