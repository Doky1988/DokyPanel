package main

import (
	_ "embed"
	"encoding/json"
	"errors"
	"fmt"
	"net/http"
	"os"
	"path/filepath"
	"regexp"
	"strings"
	"sync"
	"time"
)

//go:embed selfupdate.sh
var panelSelfUpdateScript string

var (
	panelRepoURL         = "https://github.com/Doky1988/DokyPanel.git"
	panelReleaseAPIURL   = "https://api.github.com/repos/Doky1988/DokyPanel/releases/latest"
	panelVersionFile     = "/opt/dokypanel/panel/config/dokypanel.php"
	panelUpdateStateFile = "/var/lib/dokypanel/panel-update.json"
	panelUpdateScriptDir = "/run/dokypanel"
	panelUpdateRunHook   func(scriptPath, id, target string) error
)

var panelVersionRe = regexp.MustCompile(`'version'\s*=>\s*'([^']+)'`)
var panelTagRe = regexp.MustCompile(`^v(\d+\.\d+\.\d+)$`)

type PanelUpdateState struct {
	ID         string `json:"id"`
	Target     string `json:"target,omitempty"`
	Previous   string `json:"previous,omitempty"`
	Running    bool   `json:"running"`
	OK         bool   `json:"ok"`
	Started    string `json:"started,omitempty"`
	Finished   string `json:"finished,omitempty"`
	Error      string `json:"error,omitempty"`
	RolledBack bool   `json:"rolled_back,omitempty"`
	Log        string `json:"log,omitempty"`
	Backup     string `json:"backup,omitempty"`
	DBBackup   string `json:"db_backup,omitempty"`
}

func panelInstalledVersion() string {
	data, err := os.ReadFile(panelVersionFile)
	if err != nil {
		return ""
	}
	m := panelVersionRe.FindSubmatch(data)
	if m == nil {
		return ""
	}
	return string(m[1])
}

func panelLatestFromTags(tags []string) string {
	latest := ""
	for _, t := range tags {
		if !validPmaVersion(t) {
			continue
		}
		if latest == "" || compareVersions(t, latest) > 0 {
			latest = t
		}
	}
	return latest
}

func parsePanelTags(out string) []string {
	var tags []string
	for _, line := range strings.Split(out, "\n") {
		fields := strings.Fields(line)
		if len(fields) < 2 {
			continue
		}
		ref := strings.TrimPrefix(fields[1], "refs/tags/")
		if m := panelTagRe.FindStringSubmatch(ref); m != nil {
			tags = append(tags, m[1])
		}
	}
	return tags
}

type panelLatestCache struct {
	mu        sync.Mutex
	expires   time.Time
	failUntil time.Time
	lastErr   string
	version   string
}

var panelCache = &panelLatestCache{}

func parsePanelReleaseTag(out string) string {
	var payload struct {
		TagName string `json:"tag_name"`
		Draft   bool   `json:"draft"`
	}
	if json.Unmarshal([]byte(out), &payload) != nil || payload.Draft {
		return ""
	}
	tag := strings.TrimSpace(payload.TagName)
	tag = strings.TrimPrefix(tag, "v")
	if !validPmaVersion(tag) {
		return ""
	}
	return tag
}

// fetchPanelLatest asks the GitHub API for the newest published release.
// Draft releases (still uploading assets) are never offered to panels.
func fetchPanelLatest(force bool) (string, error) {
	panelCache.mu.Lock()
	defer panelCache.mu.Unlock()
	now := time.Now()
	if !force && now.Before(panelCache.failUntil) && panelCache.lastErr != "" {
		return "", errors.New(panelCache.lastErr)
	}
	if !force && now.Before(panelCache.expires) && panelCache.version != "" {
		return panelCache.version, nil
	}
	out, err := runCmd(25*time.Second, "curl", "-fsSL", "--max-time", "20",
		"-H", "Accept: application/vnd.github+json", panelReleaseAPIURL)
	if err != nil {
		msg := "a GitHub kiadások lekérdezése sikertelen"
		panelCache.failUntil = time.Now().Add(versionFetchFailTTL)
		panelCache.lastErr = msg
		return "", errors.New(msg)
	}
	latest := parsePanelReleaseTag(out)
	if latest == "" {
		msg := "még nincs közzétett DokyPanel kiadás"
		panelCache.failUntil = time.Now().Add(versionFetchFailTTL)
		panelCache.lastErr = msg
		return "", errors.New(msg)
	}
	panelCache.version = latest
	panelCache.expires = time.Now().Add(6 * time.Hour)
	panelCache.failUntil = time.Time{}
	panelCache.lastErr = ""
	return latest, nil
}

func readPanelUpdateState() *PanelUpdateState {
	data, err := os.ReadFile(panelUpdateStateFile)
	if err != nil {
		return nil
	}
	var st PanelUpdateState
	if json.Unmarshal(data, &st) != nil {
		return nil
	}
	return &st
}

func writePanelUpdateState(st PanelUpdateState) error {
	data, err := json.Marshal(st)
	if err != nil {
		return err
	}
	return atomicWrite(panelUpdateStateFile, data, 0640)
}

func panelStateFresh(st *PanelUpdateState, minutes int) bool {
	if st == nil || st.Started == "" {
		return false
	}
	t, err := time.Parse(time.RFC3339, st.Started)
	if err != nil {
		t, err = time.Parse(time.RFC3339Nano, st.Started)
		if err != nil {
			return false
		}
	}
	return time.Since(t) < time.Duration(minutes)*time.Minute
}

func panelStateRunning(st *PanelUpdateState) bool {
	return st != nil && st.Running && panelStateFresh(st, 120)
}

func panelJobFromState(st *PanelUpdateState) map[string]any {
	running := panelStateRunning(st)
	job := map[string]any{
		"id":      st.ID,
		"kind":    "panel",
		"running": running,
		"started": st.Started,
		"ok":      st.OK,
		"error":   st.Error,
		"details": map[string]any{
			"previous":    st.Previous,
			"installed":   st.Target,
			"backup":      st.Backup,
			"db_backup":   st.DBBackup,
			"rolled_back": st.RolledBack,
			"log":         st.Log,
		},
	}
	if st.Finished != "" {
		job["finished"] = st.Finished
	}
	return job
}

func panelUpdateStatusWithForce(force bool) map[string]any {
	installed := panelInstalledVersion()
	out := map[string]any{
		"installed": installed, "latest": "",
		"update_available": false, "reachable": false, "running": false,
	}
	if st := readPanelUpdateState(); st != nil {
		out["state"] = st
		out["running"] = panelStateRunning(st)
	}
	latest, err := fetchPanelLatest(force)
	if err != nil {
		out["error"] = err.Error()
		return out
	}
	out["reachable"] = true
	out["latest"] = latest
	if installed != "" && compareVersions(latest, installed) > 0 {
		out["update_available"] = true
	}
	return out
}

func panelUpdateStatus() map[string]any {
	return panelUpdateStatusWithForce(false)
}

// panelUpdatePoller rendszeresen frissíti a legújabb GitHub kiadás verzióját,
// így egy új kiadás agent-újraindítás nélkül, legfeljebb néhány percen belül
// megjelenik a panelen.
const panelUpdatePollInterval = 5 * time.Minute

func (a *Agent) pollPanelLatest() {
	_, _ = fetchPanelLatest(true)
}

func (a *Agent) updatePoller() {
	ticker := time.NewTicker(panelUpdatePollInterval)
	defer ticker.Stop()
	for range ticker.C {
		a.pollPanelLatest()
	}
}

// A külső verzióforrások (phpMyAdmin, Roundcube, GitHub, Go) előmelegítése
// agent-induláskor, hogy az első Rendszerállapot megnyitás ne várjon hálózatra.
func (a *Agent) warmVersionCaches() {
	var wg sync.WaitGroup
	wg.Add(5)
	go func() { defer wg.Done(); _, _ = fetchPmaLatest(false) }()
	go func() { defer wg.Done(); _, _ = fetchRoundcubeLatest(false) }()
	go func() { defer wg.Done(); _, _ = fetchPanelLatest(false) }()
	go func() { defer wg.Done(); _, _ = fetchLaravelReleases(false) }()
	go func() { defer wg.Done(); _, _ = fetchGoReleases(false) }()
	wg.Wait()
}

func (a *Agent) handlePanelInfo(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodGet {
		writeJSONError(w, http.StatusMethodNotAllowed, "method not allowed")
		return
	}
	refresh := r.URL.Query().Get("refresh")
	force := refresh == "1" || refresh == "true"
	writeJSON(w, http.StatusOK, panelUpdateStatusWithForce(force))
}

func runPanelUpdateScript(scriptPath, id, target string) error {
	out, err := runCmd(30*time.Second, "systemd-run",
		"--unit=dokypanel-panel-update", "--collect", "--quiet",
		"/bin/bash", scriptPath, id, target)
	if err != nil {
		msg := lastLines(out, 3)
		if msg == "" {
			msg = err.Error()
		}
		return fmt.Errorf("a frissítő folyamat indítása sikertelen: %s", msg)
	}
	return nil
}

func (a *Agent) handlePanelUpdate(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		writeJSONError(w, http.StatusMethodNotAllowed, "method not allowed")
		return
	}
	var body struct {
		Version string `json:"version"`
	}
	if r.Body != nil {
		_ = json.NewDecoder(r.Body).Decode(&body)
	}
	installed := panelInstalledVersion()
	if installed == "" {
		writeJSONError(w, http.StatusInternalServerError, "a telepített panelverzió nem olvasható")
		return
	}
	if st := readPanelUpdateState(); panelStateRunning(st) {
		writeJSONError(w, http.StatusConflict, "már fut egy panelfrissítés")
		return
	}
	lock, lockErr := acquireMaintenanceLock()
	if lockErr != nil {
		writeJSONError(w, http.StatusConflict, "%s", lockErr.Error())
		return
	}
	releaseMaintenanceLock(lock)
	latest, err := fetchPanelLatest(true)
	if err != nil {
		writeJSONError(w, http.StatusBadGateway, "%s", err.Error())
		return
	}
	target := strings.TrimPrefix(strings.TrimSpace(body.Version), "v")
	if target == "" {
		target = latest
	}
	if !validPmaVersion(target) {
		writeJSONError(w, http.StatusBadRequest, "érvénytelen verzió")
		return
	}
	if target != latest {
		writeJSONError(w, http.StatusBadRequest, "csak a legújabb elérhető verzió (%s) telepíthető", latest)
		return
	}
	if compareVersions(target, installed) <= 0 {
		writeJSONError(w, http.StatusBadRequest, "a panel már naprakész (%s)", installed)
		return
	}

	id := time.Now().Format("20060102-150405") + "-panel"
	if err := os.MkdirAll(panelUpdateScriptDir, 0750); err != nil {
		writeJSONError(w, http.StatusInternalServerError, "a frissítő könyvtár nem hozható létre: %v", err)
		return
	}
	scriptPath := filepath.Join(panelUpdateScriptDir, "panel-update-"+id+".sh")
	if err := os.WriteFile(scriptPath, []byte(panelSelfUpdateScript), 0700); err != nil {
		writeJSONError(w, http.StatusInternalServerError, "a frissítő szkript nem írható: %v", err)
		return
	}
	st := PanelUpdateState{
		ID:       id,
		Target:   target,
		Previous: installed,
		Running:  true,
		Started:  time.Now().Format(time.RFC3339),
		Log:      "/var/log/dokypanel/panel-update.log",
	}
	if err := writePanelUpdateState(st); err != nil {
		writeJSONError(w, http.StatusInternalServerError, "a frissítési állapot nem menthető: %v", err)
		return
	}
	run := panelUpdateRunHook
	if run == nil {
		run = runPanelUpdateScript
	}
	a.logger.Printf("panel update: %s -> %s (%s)", installed, target, id)
	if err := run(scriptPath, id, target); err != nil {
		_ = os.Remove(scriptPath)
		st.Running = false
		st.Error = err.Error()
		st.Finished = time.Now().Format(time.RFC3339)
		_ = writePanelUpdateState(st)
		writeJSONError(w, http.StatusInternalServerError, "%s", err.Error())
		return
	}
	writeJSON(w, http.StatusAccepted, map[string]any{"ok": true, "job": panelJobFromState(&st)})
}
