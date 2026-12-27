package main

import (
	"io"
	"log"
	"os"
	"path/filepath"
	"testing"
	"time"
)

func TestDeferredReloadWaitsForPauseAndResume(t *testing.T) {
	oldDelay, oldExec := reloadDelay, reloadExec
	t.Cleanup(func() {
		reloadDelay = oldDelay
		reloadExec = oldExec
	})
	reloadDelay = 100 * time.Millisecond
	done := make(chan string, 4)
	reloadExec = func(service string) (string, error) {
		done <- service
		return "ok", nil
	}

	a := &Agent{logger: log.New(io.Discard, "", 0)}
	a.scheduleReloads("php8.4-fpm", "php8.5-fpm")
	a.pauseReloads()

	select {
	case svc := <-done:
		t.Fatalf("reload ran while paused: %s", svc)
	case <-time.After(250 * time.Millisecond):
	}

	a.resumeReloads()
	got := map[string]bool{}
	for i := 0; i < 2; i++ {
		select {
		case svc := <-done:
			got[svc] = true
		case <-time.After(2 * time.Second):
			t.Fatal("deferred reload did not run after resume")
		}
	}
	if !got["php8.4-fpm"] || !got["php8.5-fpm"] {
		t.Fatalf("unexpected reloaded services: %v", got)
	}
}

func TestSitePoolChanged(t *testing.T) {
	path := filepath.Join(t.TempDir(), "pool.conf")
	if !sitePoolChanged(path, "content") {
		t.Fatal("missing pool file must count as changed")
	}
	if err := os.WriteFile(path, []byte("content"), 0644); err != nil {
		t.Fatal(err)
	}
	if sitePoolChanged(path, "content") {
		t.Fatal("identical pool content must not count as changed")
	}
	if !sitePoolChanged(path, "content2") {
		t.Fatal("different pool content must count as changed")
	}
}
