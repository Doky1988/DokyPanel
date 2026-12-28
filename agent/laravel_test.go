package main

import (
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"strings"
	"sync/atomic"
	"testing"
)

func TestParseLaravelReleasesFiltersStableVersionsPerMajor(t *testing.T) {
	payload := `{"packages":{"laravel/framework":[
		{"version":"v13.49.0","time":"2026-12-22T15:23:42+00:00"},
		{"version":"v12.78.0","time":"2026-12-22T15:27:42+00:00"},
		{"version":"v12.77.5","time":"2026-12-10T10:00:00+00:00"},
		{"version":"v12.79.0-beta.1","time":"2026-12-20T10:00:00+00:00"},
		{"version":"v12.x-dev","time":"2026-12-21T10:00:00+00:00"},
		{"version":"v12","time":"2026-12-21T10:00:00+00:00"},
		{"version":"v11.46.0","time":"2026-11-01T10:00:00+00:00"}
	]}}`
	releases, err := parseLaravelReleases([]byte(payload))
	if err != nil {
		t.Fatalf("parseLaravelReleases: %v", err)
	}
	if got := releases["12"]; got.Version != "12.78.0" || got.Date != "2026-12-22" {
		t.Fatalf("12.x latest = %#v, want 12.78.0 / 2026-12-22", got)
	}
	if got := releases["13"]; got.Version != "13.49.0" {
		t.Fatalf("13.x latest = %#v, want 13.49.0", got)
	}
	if got := releases["11"]; got.Version != "11.46.0" {
		t.Fatalf("11.x latest = %#v, want 11.46.0", got)
	}
	if _, ok := releases["12.79"]; ok {
		t.Fatal("prerelease must not be selected")
	}
}

func TestLaravelInfoHandlerAndCache(t *testing.T) {
	oldURL, oldCache := laravelMetadataURL, laravelCache
	t.Cleanup(func() {
		laravelMetadataURL = oldURL
		laravelCache = oldCache
	})
	var hits atomic.Int32
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		hits.Add(1)
		_, _ = w.Write([]byte(`{"packages":{"laravel/framework":[
			{"version":"v12.79.0","time":"2026-12-27T10:00:00+00:00"},
			{"version":"v13.1.0","time":"2026-12-20T10:00:00+00:00"}
		]}}`))
	}))
	defer srv.Close()
	laravelMetadataURL = srv.URL
	laravelCache = &laravelLatestCache{}

	a := &Agent{}
	call := func(query string) map[string]any {
		t.Helper()
		rec := httptest.NewRecorder()
		a.handleLaravelInfo(rec, httptest.NewRequest(http.MethodGet, "/v1/system/laravel"+query, nil))
		if rec.Code != http.StatusOK {
			t.Fatalf("status = %d, body = %s", rec.Code, rec.Body.String())
		}
		var out map[string]any
		if err := json.Unmarshal(rec.Body.Bytes(), &out); err != nil {
			t.Fatalf("invalid json: %v", err)
		}
		return out
	}

	out := call("?major=12")
	if out["reachable"] != true || out["latest"] != "12.79.0" || out["date"] != "2026-12-27" {
		t.Fatalf("laravel info = %#v", out)
	}
	// Ugyanaz a cache: nem kérdezi újra a Packagistet.
	out = call("?major=12")
	if out["latest"] != "12.79.0" || hits.Load() != 1 {
		t.Fatalf("cached laravel info = %#v, hits = %d", out, hits.Load())
	}
	// Másik főverzió ugyanabból a letöltött metadata-ból.
	out = call("?major=13")
	if out["latest"] != "13.1.0" || hits.Load() != 1 {
		t.Fatalf("13.x laravel info = %#v, hits = %d", out, hits.Load())
	}
	// Kényszerített frissítés újra lekérdez.
	out = call("?major=12&refresh=1")
	if out["latest"] != "12.79.0" || hits.Load() != 2 {
		t.Fatalf("forced laravel info = %#v, hits = %d", out, hits.Load())
	}
	// Hiányzó ág nem hibásítja el az oldalt, csak nem ellenőrizhető.
	out = call("?major=9")
	if out["reachable"] != false || out["error"] == "" {
		t.Fatalf("missing major = %#v", out)
	}

	rec := httptest.NewRecorder()
	a.handleLaravelInfo(rec, httptest.NewRequest(http.MethodGet, "/v1/system/laravel?major=abc", nil))
	if rec.Code != http.StatusBadRequest {
		t.Fatalf("invalid major status = %d", rec.Code)
	}
	rec = httptest.NewRecorder()
	a.handleLaravelInfo(rec, httptest.NewRequest(http.MethodPost, "/v1/system/laravel", strings.NewReader("")))
	if rec.Code != http.StatusMethodNotAllowed {
		t.Fatalf("POST status = %d, want 405", rec.Code)
	}
}
