package main

import (
	"encoding/json"
	"errors"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"syscall"
	"testing"
)

func TestReadLogFileTailReturnsLastLines(t *testing.T) {
	path := filepath.Join(t.TempDir(), "app.log")
	content := "line-1\nline-2\nline-3\nline-4\nline-5\n"
	if err := os.WriteFile(path, []byte(content), 0600); err != nil {
		t.Fatal(err)
	}

	got, err := readLogFileTail(path, 3, logTailMaxBytes)
	if err != nil {
		t.Fatalf("readLogFileTail() error = %v", err)
	}
	if want := "line-3\nline-4\nline-5"; got != want {
		t.Fatalf("readLogFileTail() = %q, want %q", got, want)
	}
}

func TestReadLogFileTailMissingFileReturnsENOENT(t *testing.T) {
	path := filepath.Join(t.TempDir(), "missing.log")
	_, err := readLogFileTail(path, 10, logTailMaxBytes)
	if !errors.Is(err, syscall.ENOENT) {
		t.Fatalf("readLogFileTail() error = %v, want ENOENT", err)
	}
}

func TestReadLogFileTailRejectsSymlink(t *testing.T) {
	dir := t.TempDir()
	target := filepath.Join(dir, "secret.txt")
	if err := os.WriteFile(target, []byte("top-secret\n"), 0600); err != nil {
		t.Fatal(err)
	}
	link := filepath.Join(dir, "laravel.log")
	if err := os.Symlink(target, link); err != nil {
		t.Fatal(err)
	}

	got, err := readLogFileTail(link, 10, logTailMaxBytes)
	if !errors.Is(err, errLogSymlink) {
		t.Fatalf("readLogFileTail() error = %v, want errLogSymlink", err)
	}
	if got != "" {
		t.Fatalf("readLogFileTail() returned data from symlink target: %q", got)
	}
}

func TestReadLogFileTailRejectsDirectory(t *testing.T) {
	dir := t.TempDir()
	_, err := readLogFileTail(dir, 10, logTailMaxBytes)
	if !errors.Is(err, errLogNotRegular) {
		t.Fatalf("readLogFileTail() error = %v, want errLogNotRegular", err)
	}
}

func TestHandleLogsRejectsSymlinkedLogSource(t *testing.T) {
	dir := t.TempDir()
	target := filepath.Join(dir, "secret.txt")
	if err := os.WriteFile(target, []byte("top-secret\n"), 0600); err != nil {
		t.Fatal(err)
	}
	link := filepath.Join(dir, "laravel.log")
	if err := os.Symlink(target, link); err != nil {
		t.Fatal(err)
	}

	old, had := logSources["test-symlink"]
	logSources["test-symlink"] = logSource{kind: "file", target: link}
	t.Cleanup(func() {
		if had {
			logSources["test-symlink"] = old
		} else {
			delete(logSources, "test-symlink")
		}
	})

	req := httptest.NewRequest(http.MethodGet, "/v1/logs?name=test-symlink&lines=10", nil)
	rec := httptest.NewRecorder()
	(&Agent{}).handleLogs(rec, req)

	if rec.Code != http.StatusInternalServerError {
		t.Fatalf("status = %d, want %d", rec.Code, http.StatusInternalServerError)
	}
	if strings.Contains(rec.Body.String(), "top-secret") {
		t.Fatalf("response leaked symlink target content: %s", rec.Body.String())
	}
	var body map[string]any
	if err := json.Unmarshal(rec.Body.Bytes(), &body); err != nil {
		t.Fatalf("response is not valid JSON: %v", err)
	}
	if msg, _ := body["error"].(string); msg == "" {
		t.Fatalf("response did not include an error message: %s", rec.Body.String())
	}
}
