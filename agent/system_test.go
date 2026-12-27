package main

import (
	"os"
	"path/filepath"
	"testing"
)

func TestReadInstalledAt(t *testing.T) {
	old := installedAtFile
	t.Cleanup(func() { installedAtFile = old })

	installedAtFile = filepath.Join(t.TempDir(), "installed-at")
	if got := readInstalledAt(); got != "" {
		t.Fatalf("missing file: got %q, want empty", got)
	}
	if err := os.WriteFile(installedAtFile, []byte("2026-12-27T20:00:00+01:00\n"), 0644); err != nil {
		t.Fatal(err)
	}
	if got := readInstalledAt(); got != "2026-12-27T20:00:00+01:00" {
		t.Fatalf("readInstalledAt() = %q", got)
	}
}
