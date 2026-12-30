package main

import (
	"archive/tar"
	"bytes"
	"compress/gzip"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"io"
	"log"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"testing"
	"time"
)

func TestAptUpgradeAllowsNewDependencyPackages(t *testing.T) {
	args := aptUpgradeArgs()
	joined := strings.Join(args, " ")
	if !strings.Contains(joined, "--with-new-pkgs") {
		t.Fatalf("apt upgrade must allow new dependency packages: %v", args)
	}
	if args[len(args)-1] != "upgrade" {
		t.Fatalf("apt command must end with upgrade: %v", args)
	}
	if strings.Contains(joined, "dist-upgrade") || strings.Contains(joined, "autoremove") {
		t.Fatalf("apt upgrade must not remove packages automatically: %v", args)
	}
}

func TestCompareVersionsAndMajor(t *testing.T) {
	cases := []struct {
		a, b string
		want int
	}{
		{"5.2.3", "5.2.3", 0},
		{"5.2.4", "5.2.3", 1},
		{"5.2.3", "5.2.4", -1},
		{"5.10.0", "5.2.9", 1},
		{"6.0.0", "5.2.3", 1},
		{"5.2", "5.2.0", 0},
		{"v5.2.4", "5.2.3", 1},
	}
	for _, c := range cases {
		if got := compareVersions(c.a, c.b); got != c.want {
			t.Errorf("compareVersions(%q, %q) = %d, want %d", c.a, c.b, got, c.want)
		}
	}
	if majorOf("5.2.3") != "5" || majorOf("6.0.0") != "6" {
		t.Errorf("majorOf failed")
	}
	if !validPmaVersion("5.2.3") || validPmaVersion("5.2") || validPmaVersion("../../x") || validPmaVersion("5.2.3-rc1") {
		t.Errorf("validPmaVersion validation is wrong")
	}
}

func TestPmaVersionDetection(t *testing.T) {
	dir := t.TempDir()
	if v := phpMyAdminVersionIn(dir); v != "" {
		t.Fatalf("empty dir should give empty version, got %q", v)
	}
	if err := os.WriteFile(filepath.Join(dir, "README"), []byte("phpMyAdmin\n\nVersion 5.1.9\n"), 0644); err != nil {
		t.Fatal(err)
	}
	if v := phpMyAdminVersionIn(dir); v != "5.1.9" {
		t.Fatalf("README fallback: got %q", v)
	}
	_ = os.WriteFile(filepath.Join(dir, "package.json"), []byte(`{"name":"phpmyadmin","version":"5.2.1"}`), 0644)
	if v := phpMyAdminVersionIn(dir); v != "5.2.1" {
		t.Fatalf("package.json: got %q", v)
	}
	_ = os.WriteFile(filepath.Join(dir, "RELEASE-DATE-5.2.3"), nil, 0644)
	if v := phpMyAdminVersionIn(dir); v != "5.2.3" {
		t.Fatalf("RELEASE-DATE: got %q", v)
	}
}

// makePmaTarball builds a phpMyAdmin-like tar.gz with the given version.
func makePmaTarball(t *testing.T, ver string) []byte {
	t.Helper()
	var buf bytes.Buffer
	gz := gzip.NewWriter(&buf)
	tw := tar.NewWriter(gz)
	prefix := "phpMyAdmin-" + ver + "-all-languages/"
	files := map[string]string{
		"index.php":             "<?php echo 'pma " + ver + "';",
		"RELEASE-DATE-" + ver:   ver,
		"package.json":          `{"name":"phpmyadmin","version":"` + ver + `"}`,
		"libraries/Version.php": "<?php",
	}
	for name, content := range files {
		hdr := &tar.Header{Name: prefix + name, Mode: 0644, Size: int64(len(content)), Typeflag: tar.TypeReg}
		if err := tw.WriteHeader(hdr); err != nil {
			t.Fatal(err)
		}
		if _, err := tw.Write([]byte(content)); err != nil {
			t.Fatal(err)
		}
	}
	if err := tw.Close(); err != nil {
		t.Fatal(err)
	}
	if err := gz.Close(); err != nil {
		t.Fatal(err)
	}
	return buf.Bytes()
}

type pmaTestSite struct {
	mu     sync.Mutex
	server *httptest.Server
	latest string
	badSha bool
}

func (s *pmaTestSite) snapshot() (string, bool) {
	s.mu.Lock()
	defer s.mu.Unlock()
	return s.latest, s.badSha
}

func (s *pmaTestSite) setLatest(v string) {
	s.mu.Lock()
	s.latest = v
	s.mu.Unlock()
}

func (s *pmaTestSite) setBadSha(v bool) {
	s.mu.Lock()
	s.badSha = v
	s.mu.Unlock()
}

func newPmaTestSite(t *testing.T, installed, latest string) *pmaTestSite {
	t.Helper()
	site := &pmaTestSite{latest: latest}
	tarball := makePmaTarball(t, latest)
	sum := sha256.Sum256(tarball)
	hexSum := hex.EncodeToString(sum[:])

	mux := http.NewServeMux()
	mux.HandleFunc("/version.json", func(w http.ResponseWriter, r *http.Request) {
		cur, _ := site.snapshot()
		_ = json.NewEncoder(w).Encode(map[string]string{"version": cur, "date": "2026-01-01"})
	})
	tarPath := "/" + latest + "/phpMyAdmin-" + latest + "-all-languages.tar.gz"
	mux.HandleFunc(tarPath, func(w http.ResponseWriter, r *http.Request) {
		_, _ = w.Write(tarball)
	})
	mux.HandleFunc(tarPath+".sha256", func(w http.ResponseWriter, r *http.Request) {
		_, bad := site.snapshot()
		if bad {
			_, _ = w.Write([]byte(strings.Repeat("0", 64) + "  phpMyAdmin.tar.gz\n"))
			return
		}
		_, _ = w.Write([]byte(hexSum + "  phpMyAdmin.tar.gz\n"))
	})
	site.server = httptest.NewServer(mux)
	t.Cleanup(site.server.Close)
	return site
}

type pmaFixture struct {
	base      string
	site      *pmaTestSite
	installed string
}

func setupPmaFixture(t *testing.T, installed, latest string) *pmaFixture {
	t.Helper()
	f := &pmaFixture{base: t.TempDir(), installed: installed}
	f.site = newPmaTestSite(t, installed, latest)

	pmaDir = filepath.Join(f.base, "share", "phpmyadmin")
	pmaBackupDir = filepath.Join(f.base, "backups")
	pmaConfigTarget = filepath.Join(f.base, "etc", "phpmyadmin", "config.inc.php")
	panelEnvFile = filepath.Join(f.base, "empty.env")
	_ = os.WriteFile(panelEnvFile, nil, 0644)
	pmaVersionURL = f.site.server.URL + "/version.json"
	pmaDownloadBase = f.site.server.URL
	pmaReloadFPMHook = func() error { return nil }
	pmaAfterSwapHook = nil
	pmaCache = &pmaLatestCache{}

	if err := os.MkdirAll(pmaDir, 0755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(pmaDir, "index.php"), []byte("old"), 0644); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(pmaDir, "RELEASE-DATE-"+installed), nil, 0644); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(pmaDir, "sentinel.txt"), []byte("old-install"), 0644); err != nil {
		t.Fatal(err)
	}

	t.Cleanup(func() {
		pmaCache = &pmaLatestCache{}
		pmaAfterSwapHook = nil
		pmaReloadFPMHook = nil
	})
	return f
}

func TestPmaInfo(t *testing.T) {
	f := setupPmaFixture(t, "5.2.3", "5.2.4")
	a := &Agent{svcs: managedServices(), cache: newVersionCache(), logger: log.New(io.Discard, "", 0)}

	info := a.pmaInfo()
	if info["installed"] != "5.2.3" || info["latest"] != "5.2.4" || info["update_available"] != true || info["can_update"] != true || info["major_update"] != false {
		t.Fatalf("unexpected info for minor update: %#v", info)
	}

	f.site.setLatest("6.0.0")
	pmaCache = &pmaLatestCache{}
	info = a.pmaInfo()
	if info["update_available"] != true || info["can_update"] != false || info["major_update"] != true {
		t.Fatalf("major update must not be auto-installable: %#v", info)
	}

	f.site.setLatest("5.2.3")
	pmaCache = &pmaLatestCache{}
	info = a.pmaInfo()
	if info["update_available"] != false || info["can_update"] != false {
		t.Fatalf("up to date install must not offer an update: %#v", info)
	}

	// handler
	rec := httptest.NewRecorder()
	a.handlePmaInfo(rec, httptest.NewRequest(http.MethodGet, "/v1/system/phpmyadmin", nil))
	if rec.Code != http.StatusOK {
		t.Fatalf("handlePmaInfo status = %d", rec.Code)
	}
	rec = httptest.NewRecorder()
	a.handlePmaInfo(rec, httptest.NewRequest(http.MethodPost, "/v1/system/phpmyadmin", nil))
	if rec.Code != http.StatusMethodNotAllowed {
		t.Fatalf("POST must be rejected, got %d", rec.Code)
	}
}

func TestRunPmaUpdateSuccess(t *testing.T) {
	setupPmaFixture(t, "5.2.3", "5.2.4")

	details, err := runPmaUpdate(false, "")
	if err != nil {
		t.Fatalf("update failed: %v", err)
	}
	if details["installed"] != "5.2.4" || details["previous"] != "5.2.3" {
		t.Fatalf("unexpected details: %#v", details)
	}
	if got := phpMyAdminInstalledVersion(); got != "5.2.4" {
		t.Fatalf("installed version after update = %q", got)
	}
	if _, err := os.Stat(filepath.Join(pmaDir, "sentinel.txt")); !os.IsNotExist(err) {
		t.Fatalf("old file should be gone after swap")
	}
	if _, err := os.Stat(filepath.Join(pmaDir, "libraries", "Version.php")); err != nil {
		t.Fatalf("new files missing: %v", err)
	}
	link, err := os.Readlink(filepath.Join(pmaDir, "config.inc.php"))
	if err != nil || link != pmaConfigTarget {
		t.Fatalf("config symlink = %q, %v; want %q", link, err, pmaConfigTarget)
	}
	info, err := os.Stat(filepath.Join(pmaDir, "index.php"))
	if err != nil || info.Mode().Perm() != 0644 {
		t.Fatalf("index.php permissions wrong: %v %v", info, err)
	}
	backups, _ := filepath.Glob(filepath.Join(pmaBackupDir, "phpmyadmin-5.2.3-*.tar.gz"))
	if len(backups) != 1 {
		t.Fatalf("expected one backup archive, got %d", len(backups))
	}

	// "naprakész" without force is rejected
	if _, err := runPmaUpdate(false, ""); err == nil || !strings.Contains(err.Error(), "naprakész") {
		t.Fatalf("same version without force should fail, got %v", err)
	}
	// older version is rejected
	if _, err := runPmaUpdate(true, "5.2.2"); err == nil {
		t.Fatalf("downgrade must be rejected")
	}
	// major jump is rejected
	if _, err := runPmaUpdate(false, "6.0.0"); err == nil || !strings.Contains(err.Error(), "főverzió") {
		t.Fatalf("major jump must be rejected, got %v", err)
	}
	// forced reinstall of the same version works (használt tesztmód)
	if _, err := runPmaUpdate(true, "5.2.4"); err != nil {
		t.Fatalf("forced reinstall failed: %v", err)
	}
}

func TestRunPmaUpdateBadChecksumKeepsOldInstall(t *testing.T) {
	f := setupPmaFixture(t, "5.2.3", "5.2.4")
	f.site.setBadSha(true)

	if _, err := runPmaUpdate(false, ""); err == nil || !strings.Contains(err.Error(), "SHA256") {
		t.Fatalf("expected SHA256 failure, got %v", err)
	}
	if got := phpMyAdminInstalledVersion(); got != "5.2.3" {
		t.Fatalf("old install must be untouched, got %q", got)
	}
	if _, err := os.Stat(filepath.Join(pmaDir, "sentinel.txt")); err != nil {
		t.Fatalf("old files must remain: %v", err)
	}
	if matches, _ := filepath.Glob(filepath.Join(filepath.Dir(pmaDir), ".phpmyadmin-new-*")); len(matches) != 0 {
		t.Fatalf("temp dirs must be cleaned up: %v", matches)
	}
}

func TestRunPmaUpdateRollsBackWhenPostCheckFails(t *testing.T) {
	setupPmaFixture(t, "5.2.3", "5.2.4")
	pmaAfterSwapHook = func() error { return os.ErrInvalid }

	details, err := runPmaUpdate(false, "")
	if err == nil || !strings.Contains(err.Error(), "visszaállítva") {
		t.Fatalf("expected rollback error, got %v", err)
	}
	if details == nil || details["rolled_back"] != true {
		t.Fatalf("details should mark the rollback: %#v", details)
	}
	if got := phpMyAdminInstalledVersion(); got != "5.2.3" {
		t.Fatalf("rollback must restore 5.2.3, got %q", got)
	}
	if _, err := os.Stat(filepath.Join(pmaDir, "sentinel.txt")); err != nil {
		t.Fatalf("old files must be restored: %v", err)
	}
	if _, err := os.Stat(filepath.Join(pmaDir, "libraries", "Version.php")); !os.IsNotExist(err) {
		t.Fatalf("new files must be gone after rollback")
	}
	if matches, _ := filepath.Glob(filepath.Join(filepath.Dir(pmaDir), ".phpmyadmin-old-*")); len(matches) != 0 {
		t.Fatalf("old temp dirs must be cleaned up: %v", matches)
	}
}

func TestPrunePmaBackupsKeepsNewestTwo(t *testing.T) {
	dir := t.TempDir()
	for _, n := range []string{"phpmyadmin-5.2.1-20260101-010000.tar.gz", "phpmyadmin-5.2.1-20260102-010000.tar.gz", "phpmyadmin-5.2.2-20260103-010000.tar.gz", "phpmyadmin-5.2.3-20260104-010000.tar.gz"} {
		if err := os.WriteFile(filepath.Join(dir, n), []byte("x"), 0600); err != nil {
			t.Fatal(err)
		}
	}
	_ = os.WriteFile(filepath.Join(dir, "unrelated.txt"), []byte("x"), 0600)
	prunePmaBackups(dir)
	left, _ := filepath.Glob(filepath.Join(dir, "phpmyadmin-*.tar.gz"))
	if len(left) != 2 || !strings.HasSuffix(left[0], "20260103-010000.tar.gz") || !strings.HasSuffix(left[1], "20260104-010000.tar.gz") {
		t.Fatalf("prune kept wrong files: %v", left)
	}
	if _, err := os.Stat(filepath.Join(dir, "unrelated.txt")); err != nil {
		t.Fatalf("unrelated files must not be touched")
	}
}

func TestDiffPackages(t *testing.T) {
	before := map[string]string{"php8.4-fpm": "8.4.29-1", "openssl": "3.5.10-1", "oldpkg": "1.0"}
	after := map[string]string{"php8.4-fpm": "8.4.30-1", "openssl": "3.5.10-1", "newpkg": "2.0"}
	up, added, removed := diffPackages(before, after)
	if len(up) != 1 || up[0] != "php8.4-fpm 8.4.29-1 → 8.4.30-1" {
		t.Fatalf("upgraded = %v", up)
	}
	if len(added) != 1 || added[0] != "newpkg 2.0" {
		t.Fatalf("added = %v", added)
	}
	if len(removed) != 1 || removed[0] != "oldpkg 1.0" {
		t.Fatalf("removed = %v", removed)
	}
}

func waitJob(t *testing.T, r *JobRunner) *JobState {
	t.Helper()
	deadline := time.Now().Add(3 * time.Second)
	for {
		st := r.status()
		if st != nil && !st.Running {
			return st
		}
		if time.Now().After(deadline) {
			t.Fatalf("job did not finish in time")
		}
		time.Sleep(5 * time.Millisecond)
	}
}

func TestJobRunnerSingleJobAndResult(t *testing.T) {
	r := newJobRunner()
	if r.status() != nil {
		t.Fatalf("new runner must have no state")
	}
	started := make(chan struct{})
	release := make(chan struct{})
	st, ok := r.start("updates", func() (map[string]any, error) {
		close(started)
		<-release
		return map[string]any{"upgraded_count": 2}, nil
	})
	if !ok || st == nil || !st.Running || st.Kind != "updates" {
		t.Fatalf("start failed: %v %#v", ok, st)
	}
	if _, ok := r.start("phpmyadmin", func() (map[string]any, error) { return nil, nil }); ok {
		t.Fatalf("a second job must be rejected while one is running")
	}
	<-started
	close(release)
	done := waitJob(t, r)
	if !done.OK || done.Error != "" || done.Finished == "" {
		t.Fatalf("unexpected finished state: %#v", done)
	}
	if done.Details["upgraded_count"] != 2 {
		t.Fatalf("details lost: %#v", done.Details)
	}

	// failing job
	if _, ok := r.start("phpmyadmin", func() (map[string]any, error) { return map[string]any{"a": 1}, os.ErrPermission }); !ok {
		t.Fatalf("start after finished job should work")
	}
	failed := waitJob(t, r)
	if failed.OK || failed.Error == "" || failed.Details["a"] != 1 {
		t.Fatalf("unexpected failed state: %#v", failed)
	}

	// a panicking job must not stay "running" forever
	if _, ok := r.start("updates", func() (map[string]any, error) { panic("boom") }); !ok {
		t.Fatalf("start after failed job should work")
	}
	panicked := waitJob(t, r)
	if panicked.OK || !strings.Contains(panicked.Error, "váratlan hiba") {
		t.Fatalf("panic was not converted into an error: %#v", panicked)
	}
}

func TestRebootHandlerRejectsGet(t *testing.T) {
	oldState := panelUpdateStateFile
	panelUpdateStateFile = filepath.Join(t.TempDir(), "panel-update.json")
	t.Cleanup(func() { panelUpdateStateFile = oldState })
	a := &Agent{logger: log.New(io.Discard, "", 0)}
	rec := httptest.NewRecorder()
	a.handleReboot(rec, httptest.NewRequest(http.MethodGet, "/v1/system/reboot", nil))
	if rec.Code != http.StatusMethodNotAllowed {
		t.Fatalf("GET /v1/system/reboot must be rejected, got %d", rec.Code)
	}
	rec = httptest.NewRecorder()
	a.handleUpdatesApply(rec, httptest.NewRequest(http.MethodGet, "/v1/system/updates/apply", nil))
	if rec.Code != http.StatusMethodNotAllowed {
		t.Fatalf("GET /v1/system/updates/apply must be rejected, got %d", rec.Code)
	}
	rec = httptest.NewRecorder()
	a.handleJobStatus(rec, httptest.NewRequest(http.MethodGet, "/v1/system/job", nil))
	if rec.Code != http.StatusOK || !strings.Contains(rec.Body.String(), "\"job\":null") {
		t.Fatalf("empty job status = %d %s", rec.Code, rec.Body.String())
	}
}
