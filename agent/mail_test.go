package main

import (
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"
)

func TestMailboxWebmailDeleteSQL(t *testing.T) {
	got := mailboxWebmailDeleteSQL("teszt@example.com")
	want := "DELETE FROM dokypanel_webmail.users WHERE username = 'teszt@example.com';"
	if got != want {
		t.Fatalf("sql = %q, want %q", got, want)
	}
	got = mailboxWebmailDeleteSQL("o'brien@example.com")
	if !strings.Contains(got, "o''brien@example.com") {
		t.Fatalf("quote not escaped: %q", got)
	}
}

func TestDeleteMailboxDataRemovesMaildirAndWebmailProfile(t *testing.T) {
	base := t.TempDir()
	dir := filepath.Join(base, "example.com", "teszt")
	if err := os.MkdirAll(dir, 0700); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(dir, "msg"), []byte("x"), 0600); err != nil {
		t.Fatal(err)
	}

	var gotSQL string
	warning := deleteMailboxData(base, "teszt@example.com", os.RemoveAll, func(sql string, timeout time.Duration) (string, error) {
		gotSQL = sql
		return "", nil
	})
	if warning != "" {
		t.Fatalf("unexpected warning: %s", warning)
	}
	if _, err := os.Stat(dir); !os.IsNotExist(err) {
		t.Errorf("maildir still exists: %v", err)
	}
	if gotSQL != "DELETE FROM dokypanel_webmail.users WHERE username = 'teszt@example.com';" {
		t.Errorf("unexpected SQL: %q", gotSQL)
	}
}

func TestDeleteMailboxDataReportsWebmailCleanupFailure(t *testing.T) {
	base := t.TempDir()
	dir := filepath.Join(base, "example.com", "teszt")
	if err := os.MkdirAll(dir, 0700); err != nil {
		t.Fatal(err)
	}

	warning := deleteMailboxData(base, "teszt@example.com", os.RemoveAll, func(sql string, timeout time.Duration) (string, error) {
		return "", fmt.Errorf("db down")
	})
	if warning == "" || !strings.Contains(warning, "webmail") {
		t.Fatalf("expected webmail warning, got %q", warning)
	}
	if _, err := os.Stat(dir); !os.IsNotExist(err) {
		t.Errorf("maildir must be removed even if webmail cleanup failed: %v", err)
	}
}

func TestDeleteMailboxDataNeverRemovesOutsideBaseDir(t *testing.T) {
	base := t.TempDir()
	outside := filepath.Join(filepath.Dir(base), "victim", "x")
	if err := os.MkdirAll(outside, 0700); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = os.RemoveAll(filepath.Join(filepath.Dir(base), "victim")) })

	_ = deleteMailboxData(base, "x@../victim", os.RemoveAll, func(sql string, timeout time.Duration) (string, error) {
		return "", nil
	})
	if _, err := os.Stat(outside); err != nil {
		t.Errorf("outside directory must not be touched: %v", err)
	}
}
