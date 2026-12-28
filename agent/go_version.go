package main

import (
	"encoding/json"
	"errors"
	"net/http"
	"regexp"
	"runtime"
	"sort"
	"strings"
	"sync"
	"time"
)

var (
	goVersionsURL    = "https://go.dev/dl/?mode=json"
	goRuntimeVersion = runtime.Version
	goVersionFragRe  = regexp.MustCompile(`go(\d+\.\d+(?:\.\d+)?)`)
	goVersionRe      = regexp.MustCompile(`^\d+\.\d+(?:\.\d+)?$`)
)

type GoReleaseInfo struct {
	Latest    string
	Supported []string
}

type goLatestCache struct {
	mu        sync.Mutex
	expires   time.Time
	failUntil time.Time
	lastErr   string
	info      GoReleaseInfo
}

var goCache = &goLatestCache{}

// normalizeGoVersion a runtime.Version() alakját (pl. "go1.27.5") rövid
// verziószámmá alakítja ("1.27.5").
func normalizeGoVersion(raw string) string {
	raw = strings.TrimSpace(raw)
	if m := goVersionFragRe.FindStringSubmatch(raw); m != nil {
		return m[1]
	}
	return strings.TrimPrefix(raw, "go")
}

func validGoVersion(v string) bool {
	return goVersionRe.MatchString(v)
}

func goMinorVersion(v string) string {
	parts := strings.Split(v, ".")
	if len(parts) < 2 {
		return ""
	}
	return parts[0] + "." + parts[1]
}

// parseGoReleases a go.dev letöltési listájából kiválasztja a két támogatott
// Go-ág legfrissebb stabil javítóverzióját.
func parseGoReleases(data []byte) (GoReleaseInfo, error) {
	var raw []struct {
		Version string `json:"version"`
		Stable  bool   `json:"stable"`
	}
	if err := json.Unmarshal(data, &raw); err != nil {
		return GoReleaseInfo{}, err
	}

	byMinor := map[string]string{}
	for _, r := range raw {
		if !r.Stable {
			continue
		}
		v := normalizeGoVersion(r.Version)
		if !validGoVersion(v) {
			continue
		}
		minor := goMinorVersion(v)
		if minor == "" {
			continue
		}
		if cur, ok := byMinor[minor]; !ok || compareVersions(v, cur) > 0 {
			byMinor[minor] = v
		}
	}
	if len(byMinor) == 0 {
		return GoReleaseInfo{}, errors.New("nincs stabil Go kiadás a válaszban")
	}

	minors := make([]string, 0, len(byMinor))
	for m := range byMinor {
		minors = append(minors, m)
	}
	sort.Slice(minors, func(i, j int) bool {
		return compareVersions(minors[i]+".0", minors[j]+".0") > 0
	})
	if len(minors) > 2 {
		minors = minors[:2]
	}

	supported := make([]string, 0, len(minors))
	for _, m := range minors {
		supported = append(supported, byMinor[m])
	}
	return GoReleaseInfo{Latest: supported[0], Supported: supported}, nil
}

func fetchGoReleases(force bool) (GoReleaseInfo, error) {
	goCache.mu.Lock()
	defer goCache.mu.Unlock()

	now := time.Now()
	if !force && now.Before(goCache.failUntil) && goCache.lastErr != "" {
		return GoReleaseInfo{}, errors.New(goCache.lastErr)
	}
	if !force && now.Before(goCache.expires) && goCache.info.Latest != "" {
		return goCache.info, nil
	}
	out, err := runCmd(20*time.Second, "curl", "-fsSL", "--max-time", "15", goVersionsURL)
	if err != nil {
		msg := "a go.dev kiadáslista nem érhető el"
		goCache.failUntil = time.Now().Add(versionFetchFailTTL)
		goCache.lastErr = msg
		return GoReleaseInfo{}, errors.New(msg)
	}
	info, err := parseGoReleases([]byte(out))
	if err != nil {
		msg := "a Go verzióinformáció értelmezhetetlen"
		goCache.failUntil = time.Now().Add(versionFetchFailTTL)
		goCache.lastErr = msg
		return GoReleaseInfo{}, errors.New(msg)
	}
	goCache.info = info
	goCache.expires = time.Now().Add(6 * time.Hour)
	goCache.failUntil = time.Time{}
	goCache.lastErr = ""
	return info, nil
}

func goVersionOutdated(installed string, supported []string) bool {
	if !validGoVersion(installed) || len(supported) == 0 {
		return false
	}
	for _, s := range supported {
		if installed == s {
			return false
		}
	}
	for _, s := range supported {
		if goMinorVersion(s) == goMinorVersion(installed) {
			return true
		}
	}
	return compareVersions(installed, supported[0]) < 0
}

func goStatus(force bool) map[string]any {
	installed := normalizeGoVersion(goRuntimeVersion())
	out := map[string]any{
		"installed": installed,
		"latest":    "",
		"supported": []string{},
		"outdated":  false,
		"reachable": false,
	}

	info, err := fetchGoReleases(force)
	if err != nil {
		out["error"] = err.Error()
		return out
	}
	out["reachable"] = true
	out["latest"] = info.Latest
	out["supported"] = info.Supported
	if installed == "" || !validGoVersion(installed) {
		out["error"] = "az agent Go verziója nem állapítható meg"
		return out
	}
	out["outdated"] = goVersionOutdated(installed, info.Supported)
	return out
}

func (a *Agent) handleGoInfo(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodGet {
		writeJSONError(w, http.StatusMethodNotAllowed, "method not allowed")
		return
	}
	refresh := r.URL.Query().Get("refresh")
	force := refresh == "1" || refresh == "true"
	writeJSON(w, http.StatusOK, goStatus(force))
}
