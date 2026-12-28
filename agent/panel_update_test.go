package main

import (
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"testing"
	"time"
)

func panelTestPreserve(t *testing.T) {
	t.Helper()
	oldVersion, oldState, oldScriptDir := panelVersionFile, panelUpdateStateFile, panelUpdateScriptDir
	oldRepo, oldHook, oldCache := panelRepoURL, panelUpdateRunHook, panelCache
	t.Cleanup(func() {
		panelVersionFile, panelUpdateStateFile, panelUpdateScriptDir = oldVersion, oldState, oldScriptDir
		panelRepoURL, panelUpdateRunHook, panelCache = oldRepo, oldHook, oldCache
	})
	panelCache = &panelLatestCache{}
}

func TestPanelVersionAndTagParsing(t *testing.T) {
	panelTestPreserve(t)
	dir := t.TempDir()
	panelVersionFile = filepath.Join(dir, "dokypanel.php")
	_ = os.WriteFile(panelVersionFile, []byte("<?php\nreturn [\n    'version' => '0.14.0',\n];\n"), 0644)
	if got := panelInstalledVersion(); got != "0.14.0" {
		t.Fatalf("installed version = %q", got)
	}
	out := "abc\trefs/tags/v0.14.0\ndef\trefs/tags/v0.15.0\nggg\trefs/tags/v0.16.0-rc1\nhhh\trefs/tags/other\n"
	if got := panelLatestFromTags(parsePanelTags(out)); got != "0.15.0" {
		t.Fatalf("latest tag = %q, want 0.15.0", got)
	}
}

func TestFetchPanelLatestFromLocalGitRepo(t *testing.T) {
	panelTestPreserve(t)
	repo := t.TempDir()
	runGit := func(args ...string) {
		cmd := exec.Command("git", append([]string{"-C", repo}, args...)...)
		cmd.Env = append(os.Environ(), "GIT_AUTHOR_NAME=T", "GIT_AUTHOR_EMAIL=t@example.com", "GIT_COMMITTER_NAME=T", "GIT_COMMITTER_EMAIL=t@example.com")
		if out, err := cmd.CombinedOutput(); err != nil {
			t.Fatalf("git %v: %v %s", args, err, out)
		}
	}
	runGit("init", "-q")
	runGit("commit", "--allow-empty", "-q", "-m", "v0.14")
	runGit("tag", "v0.14.0")
	runGit("tag", "v0.15.0")
	panelRepoURL = repo

	got, err := fetchPanelLatest(true)
	if err != nil {
		t.Fatalf("fetchPanelLatest: %v", err)
	}
	if got != "0.15.0" {
		t.Fatalf("latest = %q, want 0.15.0", got)
	}
}

func TestPanelUpdateHandlerStartsAndGuards(t *testing.T) {
	panelTestPreserve(t)
	base := t.TempDir()
	panelVersionFile = filepath.Join(base, "dokypanel.php")
	_ = os.WriteFile(panelVersionFile, []byte("<?php return ['version' => '0.14.0'];\n"), 0644)
	panelUpdateStateFile = filepath.Join(base, "state", "panel-update.json")
	panelUpdateScriptDir = filepath.Join(base, "run")

	repo := filepath.Join(base, "repo")
	runGit := func(args ...string) {
		cmd := exec.Command("git", append([]string{"-C", repo}, args...)...)
		cmd.Env = append(os.Environ(), "GIT_AUTHOR_NAME=T", "GIT_AUTHOR_EMAIL=t@example.com", "GIT_COMMITTER_NAME=T", "GIT_COMMITTER_EMAIL=t@example.com")
		if out, err := cmd.CombinedOutput(); err != nil {
			t.Fatalf("git %v: %v %s", args, err, out)
		}
	}
	_ = os.MkdirAll(repo, 0755)
	runGit("init", "-q")
	runGit("commit", "--allow-empty", "-q", "-m", "v0.15")
	runGit("tag", "v0.15.0")
	panelRepoURL = repo

	started := ""
	panelUpdateRunHook = func(scriptPath, id, target string) error {
		started = target
		if _, err := os.Stat(scriptPath); err != nil {
			t.Errorf("script missing: %v", err)
		}
		return nil
	}
	agent := newTestAgent()
	rec := httptest.NewRecorder()
	req := httptest.NewRequest(http.MethodPost, "/v1/system/panel/update", strings.NewReader(`{"version":"0.15.0"}`))
	agent.handlePanelUpdate(rec, req)
	if rec.Code != http.StatusAccepted {
		t.Fatalf("status = %d, body = %s", rec.Code, rec.Body.String())
	}
	if started != "0.15.0" {
		t.Fatalf("hook target = %q", started)
	}
	st := readPanelUpdateState()
	if st == nil || !st.Running || st.Target != "0.15.0" || st.Previous != "0.14.0" {
		t.Fatalf("state = %#v", st)
	}
	// párhuzamos indítás -> 409
	rec = httptest.NewRecorder()
	agent.handlePanelUpdate(rec, httptest.NewRequest(http.MethodPost, "/v1/system/panel/update", nil))
	if rec.Code != http.StatusConflict {
		t.Fatalf("parallel status = %d, want 409", rec.Code)
	}
	// status és job lekérdezés
	rec = httptest.NewRecorder()
	agent.handlePanelInfo(rec, httptest.NewRequest(http.MethodGet, "/v1/system/panel", nil))
	var info map[string]any
	_ = json.Unmarshal(rec.Body.Bytes(), &info)
	if info["installed"] != "0.14.0" || info["latest"] != "0.15.0" || info["update_available"] != true || info["running"] != true {
		t.Fatalf("panel info = %s", rec.Body.String())
	}
	rec = httptest.NewRecorder()
	agent.handleJobStatus(rec, httptest.NewRequest(http.MethodGet, "/v1/system/job", nil))
	if !strings.Contains(rec.Body.String(), `"kind":"panel"`) || !strings.Contains(rec.Body.String(), `"running":true`) {
		t.Fatalf("job status = %s", rec.Body.String())
	}
}

func TestPanelUpdateHandlerRejectsCurrentVersionAndStaleFeed(t *testing.T) {
	panelTestPreserve(t)
	base := t.TempDir()
	panelVersionFile = filepath.Join(base, "dokypanel.php")
	_ = os.WriteFile(panelVersionFile, []byte("<?php return ['version' => '0.15.0'];\n"), 0644)
	panelUpdateStateFile = filepath.Join(base, "state.json")
	panelUpdateScriptDir = filepath.Join(base, "run")
	repo := filepath.Join(base, "repo")
	runGit := func(args ...string) {
		cmd := exec.Command("git", append([]string{"-C", repo}, args...)...)
		cmd.Env = append(os.Environ(), "GIT_AUTHOR_NAME=T", "GIT_AUTHOR_EMAIL=t@example.com", "GIT_COMMITTER_NAME=T", "GIT_COMMITTER_EMAIL=t@example.com")
		if out, err := cmd.CombinedOutput(); err != nil {
			t.Fatalf("git %v: %v %s", args, err, out)
		}
	}
	_ = os.MkdirAll(repo, 0755)
	runGit("init", "-q")
	runGit("commit", "--allow-empty", "-q", "-m", "v0.15")
	runGit("tag", "v0.15.0")
	panelRepoURL = repo
	panelUpdateRunHook = func(string, string, string) error { return nil }

	agent := newTestAgent()
	rec := httptest.NewRecorder()
	agent.handlePanelUpdate(rec, httptest.NewRequest(http.MethodPost, "/v1/system/panel/update", nil))
	if rec.Code != http.StatusBadRequest || !strings.Contains(rec.Body.String(), "naprakész") {
		t.Fatalf("up-to-date status=%d body=%s", rec.Code, rec.Body.String())
	}
}

func TestPanelInfoRefreshForcesNewTagCheck(t *testing.T) {
	panelTestPreserve(t)
	base := t.TempDir()
	panelVersionFile = filepath.Join(base, "dokypanel.php")
	_ = os.WriteFile(panelVersionFile, []byte("<?php return ['version' => '0.14.0'];\n"), 0644)
	panelUpdateStateFile = filepath.Join(base, "state", "panel-update.json")

	repo := filepath.Join(base, "repo")
	runGit := func(args ...string) {
		cmd := exec.Command("git", append([]string{"-C", repo}, args...)...)
		cmd.Env = append(os.Environ(), "GIT_AUTHOR_NAME=T", "GIT_AUTHOR_EMAIL=t@example.com", "GIT_COMMITTER_NAME=T", "GIT_COMMITTER_EMAIL=t@example.com")
		if out, err := cmd.CombinedOutput(); err != nil {
			t.Fatalf("git %v: %v %s", args, err, out)
		}
	}
	_ = os.MkdirAll(repo, 0755)
	runGit("init", "-q")
	runGit("commit", "--allow-empty", "-q", "-m", "v0.15")
	runGit("tag", "v0.15.0")
	panelRepoURL = repo

	a := newTestAgent()
	callInfo := func(query string) map[string]any {
		rec := httptest.NewRecorder()
		req := httptest.NewRequest(http.MethodGet, "/v1/system/panel"+query, nil)
		a.handlePanelInfo(rec, req)
		if rec.Code != http.StatusOK {
			t.Fatalf("status = %d, body = %s", rec.Code, rec.Body.String())
		}
		var info map[string]any
		if err := json.Unmarshal(rec.Body.Bytes(), &info); err != nil {
			t.Fatalf("invalid json: %v", err)
		}
		return info
	}

	if got := callInfo("")["latest"]; got != "0.15.0" {
		t.Fatalf("initial latest = %v, want 0.15.0", got)
	}

	runGit("commit", "--allow-empty", "-q", "-m", "v0.16")
	runGit("tag", "v0.16.0")

	// A normál lekérdezés még a 6 órás cache-ből dolgozik.
	if got := callInfo("")["latest"]; got != "0.15.0" {
		t.Fatalf("cached latest = %v, want 0.15.0", got)
	}
	// A kézi frissítés viszont azonnal kényszeríti a GitHub lekérdezést.
	if got := callInfo("?refresh=1")["latest"]; got != "0.16.0" {
		t.Fatalf("forced latest = %v, want 0.16.0", got)
	}
}

func TestPanelSelfUpdateScriptSafety(t *testing.T) {
	for _, want := range []string{
		"https://github.com/Doky1988/DokyPanel/releases/download/",
		"RELEASE_PUBKEY=",
		"ssh-keygen -Y verify",
		"-n dokypanel-release",
		"release.sha256",
		"release.sig",
		"EXPECTED_SHA",
		"ACTUAL_SHA",
		"sha256sum",
		"aláírása érvénytelen",
		"ROLLBACK_READY=1",
		"panel-old-",
		"export HOME=",
		"tar --acls --xattrs",
		"setfacl -R -m u:www-data:rX",
		"panel-db-old-",
		"mariadb-dump --single-transaction",
		"--stage panel",
		"--stage web",
		"DOKYPANEL_SKIP_MIGRATIONS=1",
		"--stage migrate",
		"a migrációk futtatása sikertelen",
		"--stage agent",
		"panel_maintenance down",
		"panel_maintenance up",
		"gunzip -c \"$DB_BACKUP\" | mariadb",
		"panel-update.json",
		"a panel nem válaszol megfelelően",
		"--resolve \"${PANEL_HOST}:443:127.0.0.1\"",
	} {
		if !strings.Contains(panelSelfUpdateScript, want) {
			t.Errorf("selfupdate.sh missing %q", want)
		}
	}
	if strings.Contains(panelSelfUpdateScript, "reboot") {
		t.Errorf("selfupdate script must never reboot")
	}
}

func TestPanelStateFresh(t *testing.T) {
	st := &PanelUpdateState{Running: true, Started: time.Now().Format(time.RFC3339)}
	if !panelStateRunning(st) {
		t.Fatalf("fresh running state must be running")
	}
	st.Started = time.Now().Add(-3 * time.Hour).Format(time.RFC3339)
	if panelStateRunning(st) {
		t.Fatalf("stale running state must not block updates")
	}
}

func TestPanelFinishedJobIsShownForFiveMinutes(t *testing.T) {
	panelTestPreserve(t)
	panelUpdateStateFile = filepath.Join(t.TempDir(), "state", "panel-update.json")
	if err := os.MkdirAll(filepath.Dir(panelUpdateStateFile), 0755); err != nil {
		t.Fatal(err)
	}
	a := newTestAgent()
	writeState := func(started time.Time) {
		t.Helper()
		st := PanelUpdateState{
			ID: "20261227-101500-panel", Target: "0.17.31", Previous: "0.17.30",
			Running: false, OK: true,
			Started: started.Format(time.RFC3339), Finished: time.Now().Format(time.RFC3339),
		}
		if err := writePanelUpdateState(st); err != nil {
			t.Fatal(err)
		}
	}

	writeState(time.Now().Add(-6 * time.Minute))
	rec := httptest.NewRecorder()
	a.handleJobStatus(rec, httptest.NewRequest(http.MethodGet, "/v1/system/job", nil))
	if strings.Contains(rec.Body.String(), `"kind":"panel"`) {
		t.Fatalf("finished panel job should be hidden after 5 minutes: %s", rec.Body.String())
	}

	writeState(time.Now().Add(-4 * time.Minute))
	rec = httptest.NewRecorder()
	a.handleJobStatus(rec, httptest.NewRequest(http.MethodGet, "/v1/system/job", nil))
	if !strings.Contains(rec.Body.String(), `"kind":"panel"`) {
		t.Fatalf("finished panel job should still be shown within 5 minutes: %s", rec.Body.String())
	}
}
