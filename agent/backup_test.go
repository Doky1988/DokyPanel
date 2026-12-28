package main

import (
	"os"
	"path/filepath"
	"testing"
	"time"
)

func TestRunShellToFileCreatesPrivateBackupFile(t *testing.T) {
	path := filepath.Join(t.TempDir(), "backup.sql.gz")
	if err := runShellToFile(path, 5*time.Second, `printf 'backup-data\n'`); err != nil {
		t.Fatalf("runShellToFile() error = %v", err)
	}
	fi, err := os.Stat(path)
	if err != nil {
		t.Fatal(err)
	}
	if got := fi.Mode().Perm(); got != 0600 {
		t.Fatalf("backup file mode = %04o, want 0600", got)
	}
	data, err := os.ReadFile(path)
	if err != nil || string(data) != "backup-data\n" {
		t.Fatalf("backup content = %q, err=%v", data, err)
	}
}
