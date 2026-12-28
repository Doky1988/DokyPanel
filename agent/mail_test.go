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
	got := mailboxWebmailDeleteSQL("teszt@pelda.hu")
	want := "DELETE FROM dokypanel_webmail.users WHERE username = 'teszt@pelda.hu';"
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
	dir := filepath.Join(base, "pelda.hu", "teszt")
	if err := os.MkdirAll(dir, 0700); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(dir, "msg"), []byte("x"), 0600); err != nil {
		t.Fatal(err)
	}

	var gotSQL string
	warning := deleteMailboxData(base, "teszt@pelda.hu", os.RemoveAll, func(sql string, timeout time.Duration) (string, error) {
		gotSQL = sql
		return "", nil
	})
	if warning != "" {
		t.Fatalf("unexpected warning: %s", warning)
	}
	if _, err := os.Stat(dir); !os.IsNotExist(err) {
		t.Errorf("maildir still exists: %v", err)
	}
	if gotSQL != "DELETE FROM dokypanel_webmail.users WHERE username = 'teszt@pelda.hu';" {
		t.Errorf("unexpected SQL: %q", gotSQL)
	}
}

func TestDeleteMailboxDataReportsWebmailCleanupFailure(t *testing.T) {
	base := t.TempDir()
	dir := filepath.Join(base, "pelda.hu", "teszt")
	if err := os.MkdirAll(dir, 0700); err != nil {
		t.Fatal(err)
	}

	warning := deleteMailboxData(base, "teszt@pelda.hu", os.RemoveAll, func(sql string, timeout time.Duration) (string, error) {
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

func TestDeleteMailboxDataDoesNotFollowSymlinkedMailbox(t *testing.T) {
	base := t.TempDir()
	outside := filepath.Join(t.TempDir(), "outside")
	if err := os.MkdirAll(outside, 0700); err != nil {
		t.Fatal(err)
	}
	keep := filepath.Join(outside, "important.txt")
	if err := os.WriteFile(keep, []byte("keep"), 0600); err != nil {
		t.Fatal(err)
	}
	domainDir := filepath.Join(base, "pelda.hu")
	if err := os.MkdirAll(domainDir, 0700); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink(outside, filepath.Join(domainDir, "teszt")); err != nil {
		t.Fatal(err)
	}

	warning := deleteMailboxData(base, "teszt@pelda.hu", os.RemoveAll, func(sql string, timeout time.Duration) (string, error) {
		return "", nil
	})
	if warning != "" {
		t.Fatalf("unexpected warning: %s", warning)
	}
	if _, err := os.Stat(keep); err != nil {
		t.Fatalf("symlink target was removed: %v", err)
	}
}

func TestEnsureMailDomainDirRejectsSymlinkedDomain(t *testing.T) {
	oldBase := mailBaseDir
	t.Cleanup(func() { mailBaseDir = oldBase })
	mailBaseDir = t.TempDir()
	outside := t.TempDir()
	before, err := os.Stat(outside)
	if err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink(outside, filepath.Join(mailBaseDir, "pelda.hu")); err != nil {
		t.Fatal(err)
	}
	if err := ensureMailDomainDir("pelda.hu", os.Getuid(), os.Getgid()); err == nil {
		t.Fatal("ensureMailDomainDir followed a symlinked domain directory")
	}
	after, err := os.Stat(outside)
	if err != nil {
		t.Fatal(err)
	}
	if after.Mode().Perm() != before.Mode().Perm() {
		t.Fatalf("outside directory permissions changed from %o to %o", before.Mode().Perm(), after.Mode().Perm())
	}
}

func TestEnsureDKIMKeyRejectsSymlinkedDirectoryAndReplacesSymlinkedKey(t *testing.T) {
	oldDir := dkimKeyDir
	t.Cleanup(func() { dkimKeyDir = oldDir })

	dkimKeyDir = filepath.Join(t.TempDir(), "dkim-link")
	outsideDir := t.TempDir()
	if err := os.Symlink(outsideDir, dkimKeyDir); err != nil {
		t.Fatal(err)
	}
	if _, err := ensureDKIMKey("pelda.hu"); err == nil {
		t.Fatal("ensureDKIMKey followed a symlinked DKIM directory")
	}

	dkimKeyDir = t.TempDir()
	target := filepath.Join(t.TempDir(), "target.txt")
	if err := os.WriteFile(target, []byte("original"), 0600); err != nil {
		t.Fatal(err)
	}
	keyPath := filepath.Join(dkimKeyDir, "pelda.hu.key")
	if err := os.Symlink(target, keyPath); err != nil {
		t.Fatal(err)
	}
	if _, err := ensureDKIMKey("pelda.hu"); err != nil {
		t.Fatalf("ensureDKIMKey: %v", err)
	}
	if got, err := os.ReadFile(target); err != nil || string(got) != "original" {
		t.Fatalf("symlink target modified: %q, %v", got, err)
	}
	fi, err := os.Lstat(keyPath)
	if err != nil {
		t.Fatal(err)
	}
	if !fi.Mode().IsRegular() || fi.Mode().Perm() != 0640 {
		t.Fatalf("DKIM key must be a regular 0640 file, got %v", fi.Mode())
	}
}

func TestOpenMailboxDirsRejectsSymlinkAndWriteFileAtDoesNotFollowIt(t *testing.T) {
	base := t.TempDir()
	domainDir := filepath.Join(base, "pelda.hu")
	if err := os.MkdirAll(domainDir, 0700); err != nil {
		t.Fatal(err)
	}
	outside := t.TempDir()
	if err := os.Symlink(outside, filepath.Join(domainDir, "teszt")); err != nil {
		t.Fatal(err)
	}
	if dirs, err := openMailboxDirs(base, "teszt@pelda.hu", false, 0, 0); err == nil {
		dirs.close()
		t.Fatal("openMailboxDirs followed a symlinked mailbox directory")
	}
	if dirs, err := openMailboxDirs(base, "teszt@pelda.hu", true, 0, 0); err == nil {
		dirs.close()
		t.Fatal("openMailboxDirs create followed a symlinked mailbox directory")
	}

	// A symlink directly inside a real mailbox must be replaced, not followed.
	if err := os.Remove(filepath.Join(domainDir, "teszt")); err != nil {
		t.Fatal(err)
	}
	dirs, err := openMailboxDirs(base, "teszt@pelda.hu", true, os.Getuid(), os.Getgid())
	if err != nil {
		t.Fatal(err)
	}
	defer dirs.close()
	target := filepath.Join(outside, "target.txt")
	if err := os.WriteFile(target, []byte("original"), 0600); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink(target, filepath.Join(domainDir, "teszt", ".dovecot.sieve")); err != nil {
		t.Fatal(err)
	}
	if err := writeFileAt(dirs.homeFD, ".dovecot.sieve", []byte("new-script"), 0644, os.Getuid(), os.Getgid()); err != nil {
		t.Fatal(err)
	}
	if got, err := os.ReadFile(target); err != nil || string(got) != "original" {
		t.Fatalf("symlink target modified: %q, %v", got, err)
	}
	if got, err := os.ReadFile(filepath.Join(domainDir, "teszt", ".dovecot.sieve")); err != nil || string(got) != "new-script" {
		t.Fatalf("sieve script not replaced safely: %q, %v", got, err)
	}
}
