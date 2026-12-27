package main

import (
	"os"
	"path/filepath"
	"testing"
)

func TestDisplayHostnamePrefersConfiguredServerHostname(t *testing.T) {
	old := panelEnvFile
	t.Cleanup(func() { panelEnvFile = old })
	panelEnvFile = filepath.Join(t.TempDir(), "panel.env")
	if err := os.WriteFile(panelEnvFile, []byte("DOKYPANEL_SERVER_HOSTNAME=example.com\n"), 0644); err != nil {
		t.Fatal(err)
	}
	if got := displayHostname(); got != "example.com" {
		t.Fatalf("displayHostname() = %q, want example.com", got)
	}
}

func TestDisplayHostnameFallsBackToSystemName(t *testing.T) {
	old := panelEnvFile
	t.Cleanup(func() { panelEnvFile = old })
	panelEnvFile = filepath.Join(t.TempDir(), "missing.env")
	if got := displayHostname(); got == "" {
		t.Fatal("displayHostname() returned an empty fallback")
	}
}
