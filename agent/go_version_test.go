package main

import (
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"sync/atomic"
	"testing"
)

func TestParseGoReleasesKeepsSupportedBranches(t *testing.T) {
	payload := `[
		{"version":"go1.27.4","stable":true},
		{"version":"go1.27.5","stable":true},
		{"version":"go1.26.12","stable":true},
		{"version":"go1.25.9","stable":true},
		{"version":"go1.28.0","stable":false},
		{"version":"go1.26.13-rc1","stable":false}
	]`
	info, err := parseGoReleases([]byte(payload))
	if err != nil {
		t.Fatalf("parseGoReleases: %v", err)
	}
	if info.Latest != "1.27.5" {
		t.Fatalf("latest = %q, want 1.27.5", info.Latest)
	}
	if len(info.Supported) != 2 || info.Supported[0] != "1.27.5" || info.Supported[1] != "1.26.12" {
		t.Fatalf("supported = %#v, want [1.27.5 1.26.12]", info.Supported)
	}

	if _, err := parseGoReleases([]byte(`[{"version":"go1.27.5","stable":false}]`)); err == nil {
		t.Fatal("expected an error without stable releases")
	}
}

func TestNormalizeGoVersionAndOutdatedCheck(t *testing.T) {
	if got := normalizeGoVersion("go1.24.4"); got != "1.24.4" {
		t.Fatalf("normalizeGoVersion(go1.24.4) = %q", got)
	}
	if got := normalizeGoVersion("1.27.5"); got != "1.27.5" {
		t.Fatalf("normalizeGoVersion(1.27.5) = %q", got)
	}

	supported := []string{"1.27.5", "1.26.12"}
	cases := []struct {
		installed string
		want      bool
	}{
		{"1.27.5", false},
		{"1.26.12", false},
		{"1.27.4", true},
		{"1.25.9", true},
		{"1.24.4", true},
		{"1.28.0", false},
		{"", false},
		{"devel", false},
	}
	for _, c := range cases {
		if got := goVersionOutdated(c.installed, supported); got != c.want {
			t.Errorf("goVersionOutdated(%q) = %v, want %v", c.installed, got, c.want)
		}
	}
}

func TestGoInfoHandlerAndCache(t *testing.T) {
	oldURL, oldCache, oldRuntime := goVersionsURL, goCache, goRuntimeVersion
	t.Cleanup(func() {
		goVersionsURL = oldURL
		goCache = oldCache
		goRuntimeVersion = oldRuntime
	})

	var hits atomic.Int32
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		hits.Add(1)
		_, _ = w.Write([]byte(`[
			{"version":"go1.27.5","stable":true},
			{"version":"go1.26.12","stable":true}
		]`))
	}))
	defer srv.Close()
	goVersionsURL = srv.URL
	goCache = &goLatestCache{}
	goRuntimeVersion = func() string { return "go1.24.4" }

	a := &Agent{}
	call := func(query string) map[string]any {
		t.Helper()
		rec := httptest.NewRecorder()
		a.handleGoInfo(rec, httptest.NewRequest(http.MethodGet, "/v1/system/go"+query, nil))
		if rec.Code != http.StatusOK {
			t.Fatalf("status = %d, body = %s", rec.Code, rec.Body.String())
		}
		var out map[string]any
		if err := json.Unmarshal(rec.Body.Bytes(), &out); err != nil {
			t.Fatalf("invalid json: %v", err)
		}
		return out
	}

	out := call("")
	if out["installed"] != "1.24.4" || out["latest"] != "1.27.5" || out["outdated"] != true || out["reachable"] != true {
		t.Fatalf("go info = %#v", out)
	}
	supported, _ := out["supported"].([]any)
	if len(supported) != 2 || supported[0] != "1.27.5" || supported[1] != "1.26.12" {
		t.Fatalf("supported = %#v", out["supported"])
	}

	// Az ismételt kérés a cache-ből jön, nem kérdezi újra a go.dev-et.
	if out = call(""); out["latest"] != "1.27.5" || hits.Load() != 1 {
		t.Fatalf("cached go info = %#v, hits = %d", out, hits.Load())
	}
	// A refresh=1 kényszeríti az új lekérdezést.
	if out = call("?refresh=1"); out["latest"] != "1.27.5" || hits.Load() != 2 {
		t.Fatalf("forced go info = %#v, hits = %d", out, hits.Load())
	}

	rec := httptest.NewRecorder()
	a.handleGoInfo(rec, httptest.NewRequest(http.MethodPost, "/v1/system/go", nil))
	if rec.Code != http.StatusMethodNotAllowed {
		t.Fatalf("POST status = %d, want 405", rec.Code)
	}
}
