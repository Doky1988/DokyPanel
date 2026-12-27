package main

import (
	"io"
	"log"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func TestPmaSessionOwnerHandover(t *testing.T) {
	oldDir, oldLookup := pmaSessionDir, pmaSessionLookup
	t.Cleanup(func() {
		pmaSessionDir = oldDir
		pmaSessionLookup = oldLookup
	})
	pmaSessionDir = t.TempDir()
	pmaSessionLookup = func() (int, int, error) {
		return os.Getuid(), os.Getgid(), nil
	}

	id := strings.Repeat("a", 32)
	path := filepath.Join(pmaSessionDir, "sess_"+id)
	if err := os.WriteFile(path, []byte("PMA_single_signon_user|s:13:\"dokypanel_pma\";"), 0600); err != nil {
		t.Fatal(err)
	}
	a := &Agent{logger: log.New(io.Discard, "", 0)}

	call := func(method, body string) *httptest.ResponseRecorder {
		rec := httptest.NewRecorder()
		req := httptest.NewRequest(method, "/v1/pma/session-owner", strings.NewReader(body))
		a.handlePmaSessionOwner(rec, req)
		return rec
	}

	if rec := call(http.MethodPost, `{"id":"`+id+`"}`); rec.Code != http.StatusOK {
		t.Fatalf("status = %d, body = %s", rec.Code, rec.Body.String())
	}
	fi, err := os.Stat(path)
	if err != nil {
		t.Fatal(err)
	}
	if fi.Mode().Perm() != 0660 {
		t.Fatalf("mode = %o, want 660", fi.Mode().Perm())
	}

	if rec := call(http.MethodPost, `{"id":"../../etc/passwd"}`); rec.Code != http.StatusBadRequest {
		t.Fatalf("invalid id status = %d, want 400", rec.Code)
	}
	if rec := call(http.MethodGet, ""); rec.Code != http.StatusMethodNotAllowed {
		t.Fatalf("GET status = %d, want 405", rec.Code)
	}
	if rec := call(http.MethodPost, `{"id":"`+strings.Repeat("b", 32)+`"}`); rec.Code != http.StatusNotFound {
		t.Fatalf("missing file status = %d, want 404", rec.Code)
	}

	// Szimlinket az O_NOFOLLOW miatt nem követhetünk el.
	target := filepath.Join(t.TempDir(), "target")
	if err := os.WriteFile(target, []byte("x"), 0600); err != nil {
		t.Fatal(err)
	}
	if err := os.Remove(path); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink(target, path); err != nil {
		t.Fatal(err)
	}
	if rec := call(http.MethodPost, `{"id":"`+id+`"}`); rec.Code == http.StatusOK {
		t.Fatalf("symlink should have been rejected")
	}
	if fi, err := os.Stat(target); err != nil || fi.Mode().Perm() != 0600 {
		t.Fatalf("symlink target must stay untouched: %v %v", fi, err)
	}
}
