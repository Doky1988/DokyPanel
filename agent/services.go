package main

import (
	"fmt"
	"net/http"
	"strings"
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

func (a *Agent) handleServices(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodGet {
		writeJSON(w, http.StatusMethodNotAllowed, map[string]any{"error": "method not allowed"})
		return
	}
	out := make([]ServiceState, 0, len(a.svcs))
	for _, s := range a.svcs {
		st := serviceState(s)
		st.Version = a.cache.packageVersion(s.Pkg)
		out = append(out, st)
	}
	writeJSON(w, http.StatusOK, map[string]any{"services": out})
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
	st := serviceState(svc)
	st.Version = a.cache.packageVersion(svc.Pkg)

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
