package main

import (
	"os"
	"path/filepath"
	"testing"
)

func TestParseFail2banJailStatusHandlesTreeOutput(t *testing.T) {
	out := "Status for the jail: sshd\n" +
		"|- Filter\n" +
		"|  |- Currently failed:\t2\n" +
		"|  |- Total failed:\t120\n" +
		"|  `- Journal matches: _SYSTEMD_UNIT=ssh.service\n" +
		"`- Actions\n" +
		"   |- Currently banned:\t14\n" +
		"   |- Total banned:\t873\n" +
		"   `- Banned IP list:\t129.121.142.45 160.19.165.210\n"
	banned, total := parseFail2banJailStatus(out)
	if banned != 14 || total != 873 {
		t.Fatalf("parseFail2banJailStatus() = %d/%d, want 14/873", banned, total)
	}
	if banned, total := parseFail2banJailStatus("No output"); banned != 0 || total != 0 {
		t.Fatalf("unexpected counters for empty output: %d/%d", banned, total)
	}
}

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
