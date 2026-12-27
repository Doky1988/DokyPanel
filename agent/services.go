package main

import (
	"fmt"
	"net/http"
	"strings"
	"sync"
	"time"
)

// ServiceDef describes a systemd unit managed by DokyPanel.
type ServiceDef struct {
	Name  string // unit name, e.g. apache2
	Label string // human readable label
	Role  string // short description shown in the panel
	Pkg   string // Debian package used to read the version
}

// managedServices is the whitelist of units the agent is allowed to control.
func managedServices() []ServiceDef {
	return []ServiceDef{
		{Name: "apache2", Label: "Apache", Role: "Webkiszolgáló", Pkg: "apache2"},
		{Name: "named", Label: "BIND", Role: "DNS", Pkg: "bind9"},
		{Name: "mariadb", Label: "MariaDB", Role: "Adatbázis", Pkg: "mariadb-server"},
		{Name: "proftpd", Label: "ProFTPD", Role: "FTP", Pkg: "proftpd-core"},
		{Name: "postfix", Label: "Postfix", Role: "SMTP", Pkg: "postfix"},
		{Name: "dovecot", Label: "Dovecot", Role: "IMAP / POP3", Pkg: "dovecot-core"},
		{Name: "rspamd", Label: "Rspamd", Role: "Spamszűrő", Pkg: "rspamd"},
		{Name: "clamav-daemon", Label: "ClamAV", Role: "Vírusirtó", Pkg: "clamav-daemon"},
		{Name: "redis-server", Label: "Redis", Role: "Cache", Pkg: "redis-server"},
	}
}

func findService(list []ServiceDef, name string) (ServiceDef, bool) {
	for _, s := range list {
		if s.Name == name {
			return s, true
		}
	}
	return ServiceDef{}, false
}

type ServiceState struct {
	Name    string `json:"name"`
	Label   string `json:"label"`
	Role    string `json:"role"`
	Version string `json:"version"`
	State   string `json:"state"`   // ActiveState, e.g. active, inactive, failed
	Sub     string `json:"sub"`     // SubState, e.g. running, dead
	Enabled string `json:"enabled"` // UnitFileState, e.g. enabled, disabled
	Active  bool   `json:"active"`
	Extra   string `json:"extra,omitempty"`
}

func serviceState(s ServiceDef) ServiceState {
	st := ServiceState{Name: s.Name, Label: s.Label, Role: s.Role, State: "unknown"}
	out, err := runCmd(5*time.Second, "systemctl", "show", s.Name,
		"--property=LoadState,ActiveState,SubState,UnitFileState,ActiveEnterTimestamp")
	if err != nil && out == "" {
		st.State = "unknown"
		return st
	}
	props := map[string]string{}
	for _, line := range strings.Split(out, "\n") {
		if k, v, ok := strings.Cut(line, "="); ok {
			props[k] = v
		}
	}
	st.State = props["ActiveState"]
	st.Sub = props["SubState"]
	st.Enabled = props["UnitFileState"]
	st.Active = st.State == "active"
	if props["LoadState"] == "not-found" {
		st.State = "not-found"
	}
	if st.State == "" {
		st.State = "unknown"
	}
	if props["ActiveEnterTimestamp"] != "" && st.Active {
		st.Extra = props["ActiveEnterTimestamp"]
	}
	return st
}

// collectServices lekérdezi az összes kezelt szolgáltatás állapotát párhuzamosan,
// és rövid ideig cache-eli, hogy a status és a szolgáltatáslista ne hívja többször.
func (a *Agent) collectServices() []ServiceState {
	a.servicesMu.Lock()
	defer a.servicesMu.Unlock()
	if time.Now().Before(a.servicesExpires) && a.servicesCache != nil {
		return a.servicesCache
	}
	out := make([]ServiceState, len(a.svcs))
	var wg sync.WaitGroup
	for i, s := range a.svcs {
		wg.Add(1)
		go func(idx int, def ServiceDef) {
			defer wg.Done()
			out[idx] = serviceState(def)
		}(i, s)
	}
	wg.Wait()
	if a.cache != nil {
		for i, s := range a.svcs {
			out[i].Version = a.cache.packageVersion(s.Pkg)
		}
	}
	a.servicesCache = out
	a.servicesExpires = time.Now().Add(2 * time.Second)
	return out
}

func (a *Agent) invalidateCaches() {
	a.servicesMu.Lock()
	a.servicesExpires = time.Time{}
	a.servicesMu.Unlock()
	a.statusMu.Lock()
	a.statusExpires = time.Time{}
	a.statusMu.Unlock()
	a.appInfoMu.Lock()
	a.appInfoExpires = time.Time{}
	a.appInfoMu.Unlock()
	a.checkMu.Lock()
	a.checkExpires = time.Time{}
	a.checkMu.Unlock()
	a.maintMu.Lock()
	a.maintExpires = time.Time{}
	a.maintMu.Unlock()
	if a.cache != nil {
		a.cache.invalidate()
	}
}

func (a *Agent) handleServices(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodGet {
		writeJSON(w, http.StatusMethodNotAllowed, map[string]any{"error": "method not allowed"})
		return
	}
	if r.URL.Query().Get("refresh") == "1" {
		a.servicesMu.Lock()
		a.servicesExpires = time.Time{}
		a.servicesMu.Unlock()
	}
	writeJSON(w, http.StatusOK, map[string]any{"services": a.collectServices()})
}

// handleServiceAction handles POST /v1/services/{name}/{action}
func (a *Agent) handleServiceAction(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		writeJSON(w, http.StatusMethodNotAllowed, map[string]any{"error": "method not allowed"})
		return
	}
	rest := strings.TrimPrefix(r.URL.Path, "/v1/services/")
	parts := strings.Split(rest, "/")
	if len(parts) != 2 {
		writeJSON(w, http.StatusNotFound, map[string]any{"error": "not found"})
		return
	}
	name, action := parts[0], parts[1]
	svc, ok := findService(a.svcs, name)
	if !ok {
		writeJSON(w, http.StatusNotFound, map[string]any{"error": "ismeretlen szolgáltatás"})
		return
	}
	switch action {
	case "start", "stop", "restart", "reload":
	default:
		writeJSON(w, http.StatusBadRequest, map[string]any{"error": "nem támogatott művelet"})
		return
	}

	timeout := 60 * time.Second
	if name == "clamav-daemon" {
		timeout = 150 * time.Second
	}
	a.logger.Printf("service action: %s %s", action, name)
	start := time.Now()
	out, err := runCmdLimited(timeout, 4096, "systemctl", action, name)
	a.invalidateCaches()
	st := serviceState(svc)
	if a.cache != nil {
		st.Version = a.cache.packageVersion(svc.Pkg)
	}

	resp := map[string]any{
		"service":     name,
		"action":      action,
		"ok":          err == nil,
		"duration_ms": time.Since(start).Milliseconds(),
		"state":       st,
		"output":      out,
	}
	if err != nil {
		resp["error"] = fmt.Sprintf("systemctl %s %s sikertelen: %v", action, name, err)
		writeJSON(w, http.StatusOK, resp)
		return
	}
	writeJSON(w, http.StatusOK, resp)
}
