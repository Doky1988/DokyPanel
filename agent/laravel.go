package main

import (
	"encoding/json"
	"errors"
	"net/http"
	"regexp"
	"strings"
	"sync"
	"time"
)

var laravelMetadataURL = "https://repo.packagist.org/p2/laravel/framework.json"

var laravelStableVersionRe = regexp.MustCompile(`^v?(\d+)\.(\d+)\.(\d+)$`)
var laravelMajorRe = regexp.MustCompile(`^\d{1,3}$`)

type laravelRelease struct {
	Version string `json:"version"`
	Date    string `json:"date,omitempty"`
}

type laravelLatestCache struct {
	mu        sync.Mutex
	expires   time.Time
	failUntil time.Time
	lastErr   string
	releases  map[string]laravelRelease
}

var laravelCache = &laravelLatestCache{}

func parseLaravelReleases(data []byte) (map[string]laravelRelease, error) {
	var payload struct {
		Packages map[string][]struct {
			Version string `json:"version"`
			Time    string `json:"time"`
		} `json:"packages"`
	}
	if err := json.Unmarshal(data, &payload); err != nil {
		return nil, err
	}
	entries := payload.Packages["laravel/framework"]
	if len(entries) == 0 {
		return nil, errors.New("nincs laravel/framework csomag a válaszban")
	}
	out := map[string]laravelRelease{}
	for _, entry := range entries {
		m := laravelStableVersionRe.FindStringSubmatch(strings.TrimSpace(entry.Version))
		if m == nil {
			continue
		}
		version := m[1] + "." + m[2] + "." + m[3]
		major := m[1]
		date := strings.TrimSpace(entry.Time)
		if t, err := time.Parse(time.RFC3339, date); err == nil {
			date = t.Format("2006-01-02")
		}
		cur, ok := out[major]
		if !ok || compareVersions(version, cur.Version) > 0 {
			out[major] = laravelRelease{Version: version, Date: date}
		}
	}
	if len(out) == 0 {
		return nil, errors.New("nincs stabil Laravel kiadás a válaszban")
	}
	return out, nil
}

func fetchLaravelReleases(force bool) (map[string]laravelRelease, error) {
	laravelCache.mu.Lock()
	defer laravelCache.mu.Unlock()
	now := time.Now()
	if !force && now.Before(laravelCache.failUntil) && laravelCache.lastErr != "" {
		return nil, errors.New(laravelCache.lastErr)
	}
	if !force && now.Before(laravelCache.expires) && laravelCache.releases != nil {
		return laravelCache.releases, nil
	}
	out, err := runCmd(20*time.Second, "curl", "-fsSL", "--max-time", "15", laravelMetadataURL)
	if err != nil {
		msg := "a Laravel legújabb verziójának lekérdezése sikertelen (Packagist nem érhető el)"
		laravelCache.failUntil = time.Now().Add(versionFetchFailTTL)
		laravelCache.lastErr = msg
		return nil, errors.New(msg)
	}
	releases, err := parseLaravelReleases([]byte(out))
	if err != nil {
		msg := "a Laravel verzióinformáció értelmezhetetlen"
		laravelCache.failUntil = time.Now().Add(versionFetchFailTTL)
		laravelCache.lastErr = msg
		return nil, errors.New(msg)
	}
	laravelCache.releases = releases
	laravelCache.expires = time.Now().Add(6 * time.Hour)
	laravelCache.failUntil = time.Time{}
	laravelCache.lastErr = ""
	return releases, nil
}

func laravelStatus(major string, force bool) map[string]any {
	out := map[string]any{
		"major": major, "latest": "", "date": "", "reachable": false,
	}
	releases, err := fetchLaravelReleases(force)
	if err != nil {
		out["error"] = err.Error()
		return out
	}
	rel, ok := releases[major]
	if !ok {
		out["error"] = "nincs elérhető stabil kiadás a(z) " + major + ".x ághoz"
		return out
	}
	out["reachable"] = true
	out["latest"] = rel.Version
	out["date"] = rel.Date
	return out
}

func (a *Agent) handleLaravelInfo(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodGet {
		writeJSONError(w, http.StatusMethodNotAllowed, "method not allowed")
		return
	}
	major := strings.TrimSpace(r.URL.Query().Get("major"))
	if major == "" {
		major = "12"
	}
	if !laravelMajorRe.MatchString(major) {
		writeJSONError(w, http.StatusBadRequest, "érvénytelen Laravel főverzió")
		return
	}
	refresh := r.URL.Query().Get("refresh")
	force := refresh == "1" || refresh == "true"
	writeJSON(w, http.StatusOK, laravelStatus(major, force))
}
