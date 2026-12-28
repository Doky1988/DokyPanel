package main

import (
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"path/filepath"
	"sync/atomic"
	"testing"
	"time"
)

func stubSystemCheckProbes(t *testing.T) {
	t.Helper()
	oldSSH, oldUpdates := systemSSHConfigFn, systemUpdatesFn
	oldFirewall, oldFail2ban, oldBackups := systemFirewallFn, systemFail2banFn, systemBackupsFn
	t.Cleanup(func() {
		systemSSHConfigFn, systemUpdatesFn = oldSSH, oldUpdates
		systemFirewallFn, systemFail2banFn, systemBackupsFn = oldFirewall, oldFail2ban, oldBackups
	})
}

func TestSystemCheckCacheAndInvalidation(t *testing.T) {
	stubSystemCheckProbes(t)
	calls := 0
	systemSSHConfigFn = func() map[string]string { return map[string]string{"permitrootlogin": "no"} }
	systemUpdatesFn = func() (UpdateInfo, error) {
		calls++
		return UpdateInfo{Total: calls, List: []string{"pkg"}, HeldBack: []string{}}, nil
	}
	systemFirewallFn = func() (bool, []FirewallRule) { return true, []FirewallRule{{}} }
	systemFail2banFn = func() ([]Fail2banJail, int) { return nil, 0 }
	systemBackupsFn = func() []BackupManifest { return []BackupManifest{} }

	a := &Agent{}
	call := func(query string) map[string]any {
		t.Helper()
		rec := httptest.NewRecorder()
		a.handleSystemCheck(rec, httptest.NewRequest(http.MethodGet, "/v1/system/check"+query, nil))
		if rec.Code != http.StatusOK {
			t.Fatalf("status = %d, body = %s", rec.Code, rec.Body.String())
		}
		var out map[string]any
		if err := json.Unmarshal(rec.Body.Bytes(), &out); err != nil {
			t.Fatalf("invalid json: %v", err)
		}
		return out
	}

	if got := int(call("")["updates"].(map[string]any)["total"].(float64)); got != 1 {
		t.Fatalf("initial updates total = %d, want 1", got)
	}
	if got := int(call("")["updates"].(map[string]any)["total"].(float64)); got != 1 {
		t.Fatalf("cached updates total = %d, want 1", got)
	}
	a.invalidateCaches()
	if got := int(call("")["updates"].(map[string]any)["total"].(float64)); got != 2 {
		t.Fatalf("invalidated updates total = %d, want 2", got)
	}
	if got := int(call("?refresh=1")["updates"].(map[string]any)["total"].(float64)); got != 3 {
		t.Fatalf("forced refresh updates total = %d, want 3", got)
	}
}

func TestSystemCheckProbesRunInParallel(t *testing.T) {
	stubSystemCheckProbes(t)
	started := make(chan string, 5)
	release := make(chan struct{})
	probe := func(name string) {
		started <- name
		<-release
	}
	systemSSHConfigFn = func() map[string]string { probe("ssh"); return map[string]string{} }
	systemUpdatesFn = func() (UpdateInfo, error) {
		probe("updates")
		return UpdateInfo{List: []string{}, HeldBack: []string{}}, nil
	}
	systemFirewallFn = func() (bool, []FirewallRule) { probe("firewall"); return false, nil }
	systemFail2banFn = func() ([]Fail2banJail, int) { probe("fail2ban"); return nil, 0 }
	systemBackupsFn = func() []BackupManifest { probe("backups"); return nil }

	done := make(chan struct{})
	go func() {
		collectSystemCheck()
		close(done)
	}()

	seen := map[string]bool{}
	timeout := time.After(2 * time.Second)
	for len(seen) < 5 {
		select {
		case name := <-started:
			seen[name] = true
		case <-timeout:
			close(release)
			t.Fatalf("system check probes are not running in parallel; started: %v", seen)
		}
	}
	close(release)
	select {
	case <-done:
	case <-time.After(2 * time.Second):
		t.Fatal("collectSystemCheck did not finish")
	}
}

func TestMaintenanceInfoCacheAndInvalidation(t *testing.T) {
	oldDir, oldConf := maintenanceDir, updatesConfFile
	oldTimer := maintenanceTimerStatusFn
	t.Cleanup(func() {
		maintenanceDir, updatesConfFile = oldDir, oldConf
		maintenanceTimerStatusFn = oldTimer
	})
	base := t.TempDir()
	maintenanceDir = filepath.Join(base, "state")
	updatesConfFile = filepath.Join(base, "updates.conf")
	calls := 0
	maintenanceTimerStatusFn = func() string {
		calls++
		return "active"
	}

	a := &Agent{}
	if got := a.maintenanceInfo(false)["timer"]; got != "active" {
		t.Fatalf("timer = %v, want active", got)
	}
	a.maintenanceInfo(false)
	if calls != 1 {
		t.Fatalf("timer lookup calls = %d, want 1 (cached)", calls)
	}
	a.invalidateCaches()
	a.maintenanceInfo(false)
	if calls != 2 {
		t.Fatalf("timer lookup calls after invalidation = %d, want 2", calls)
	}
	a.maintenanceInfo(true)
	if calls != 3 {
		t.Fatalf("timer lookup calls after forced refresh = %d, want 3", calls)
	}
}

func TestVersionFetchFailureUsesShortNegativeCache(t *testing.T) {
	oldURL, oldCache := pmaVersionURL, pmaCache
	t.Cleanup(func() {
		pmaVersionURL = oldURL
		pmaCache = oldCache
	})
	var hits atomic.Int32
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		hits.Add(1)
		http.Error(w, "down", http.StatusInternalServerError)
	}))
	defer srv.Close()
	pmaVersionURL = srv.URL + "/version.json"
	pmaCache = &pmaLatestCache{}

	if _, err := fetchPmaLatest(false); err == nil {
		t.Fatal("expected first fetch to fail")
	}
	if _, err := fetchPmaLatest(false); err == nil {
		t.Fatal("expected cached failure")
	}
	if hits.Load() != 1 {
		t.Fatalf("server hits = %d, want 1 (negative cache)", hits.Load())
	}
	if _, err := fetchPmaLatest(true); err == nil {
		t.Fatal("expected forced fetch to fail again")
	}
	if hits.Load() != 2 {
		t.Fatalf("server hits after forced fetch = %d, want 2", hits.Load())
	}
}
