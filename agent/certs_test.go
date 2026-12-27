package main

import (
	"io"
	"log"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

func TestCertNameValidation(t *testing.T) {
	for _, name := range []string{"dokypanel-ftp", "server.example.com", "panel_2026"} {
		if !validCertName(name) {
			t.Fatalf("validCertName(%q) = false, want true", name)
		}
	}
	for _, name := range []string{"", "../dokypanel", "bad/name", "-leading", strings.Repeat("a", 101)} {
		if validCertName(name) {
			t.Fatalf("validCertName(%q) = true, want false", name)
		}
	}
}

func TestCertIssueRejectsInvalidCertName(t *testing.T) {
	a := &Agent{logger: log.New(io.Discard, "", 0)}
	rec := httptest.NewRecorder()
	req := httptest.NewRequest(http.MethodPost, "/v1/certs/issue", strings.NewReader(`{"domain":"server.example.com","cert_name":"../bad"}`))
	a.handleCertIssue(rec, req)
	if rec.Code != http.StatusBadRequest {
		t.Fatalf("status = %d, want 400", rec.Code)
	}
}
