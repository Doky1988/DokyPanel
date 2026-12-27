package main

import (
	"context"
	"errors"
	"fmt"
	"net/http"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"strings"
	"time"
)

var (
	domainRe   = regexp.MustCompile(`^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$`)
	userRe     = regexp.MustCompile(`^web[0-9]{1,6}$`)
	certNameRe = regexp.MustCompile(`^[a-zA-Z0-9][a-zA-Z0-9._-]*$`)
)

func validDomain(d string) bool { return len(d) <= 253 && domainRe.MatchString(d) }

func validCertName(n string) bool { return len(n) <= 100 && certNameRe.MatchString(n) }

// runSQL executes SQL on the local MariaDB through the root unix socket account.
func runSQL(sql string, timeout time.Duration) (string, error) {
	ctx, cancel := context.WithTimeout(context.Background(), timeout)
	defer cancel()
	cmd := exec.CommandContext(ctx, "mariadb", "-N", "-B")
	cmd.Stdin = strings.NewReader(sql)
	out, err := cmd.CombinedOutput()
	return strings.TrimSpace(string(out)), err
}

// ---------- atomic file helpers with rollback ----------

type fileBackup struct {
	path    string
	existed bool
	data    []byte
	mode    os.FileMode
}

func backupFile(path string) fileBackup {
	b := fileBackup{path: path}
	if fi, err := os.Stat(path); err == nil {
		if data, err := os.ReadFile(path); err == nil {
			b.existed = true
			b.data = data
			b.mode = fi.Mode().Perm()
		}
	}
	return b
}

func (b fileBackup) restore() {
	if b.existed {
		_ = os.WriteFile(b.path, b.data, b.mode)
	} else {
		_ = os.Remove(b.path)
	}
}

func writeFile(path string, data []byte, mode os.FileMode) error {
	if err := os.MkdirAll(filepath.Dir(path), 0755); err != nil {
		return err
	}
	tmp := path + ".dokypanel-tmp"
	if err := os.WriteFile(tmp, data, mode); err != nil {
		return err
	}
	if err := os.Chmod(tmp, mode); err != nil {
		_ = os.Remove(tmp)
		return err
	}
	return os.Rename(tmp, path)
}

func removeIfExists(path string) error {
	err := os.Remove(path)
	if err != nil && !errors.Is(err, os.ErrNotExist) {
		return err
	}
	return nil
}

func writeJSONError(w http.ResponseWriter, status int, format string, args ...any) {
	writeJSON(w, status, map[string]any{"error": fmt.Sprintf(format, args...)})
}
