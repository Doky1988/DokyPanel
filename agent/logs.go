package main

import (
	"net/http"
	"os"
	"strconv"
	"strings"
	"time"
)

type logSource struct {
	kind   string // "file" or "journal"
	target string
}

var logSources = map[string]logSource{
	"apache":       {"file", "/var/log/apache2/error.log"},
	"apache_panel": {"file", "/var/log/apache2/dokypanel.error.log"},
	"apache_mail":  {"file", "/var/log/apache2/dokypanel-mail.error.log"},
	"postfix":      {"journal", "postfix"},
	"dovecot":      {"journal", "dovecot"},
	"rspamd":       {"file", "/var/log/rspamd/rspamd.log"},
	"clamav":       {"journal", "clamav-daemon"},
	"bind":         {"journal", "named"},
	"mariadb":      {"journal", "mariadb"},
	"proftpd":      {"file", "/var/log/proftpd/proftpd.log"},
	"fail2ban":     {"journal", "fail2ban"},
	"agent":        {"journal", "dokypanel-agent"},
	"panel":        {"file", "/opt/dokypanel/panel/storage/logs/laravel.log"},
	"installer":    {"file", "/var/log/dokypanel/install.log"},
}

func (a *Agent) handleLogs(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodGet {
		writeJSONError(w, http.StatusMethodNotAllowed, "method not allowed")
		return
	}
	name := strings.TrimSpace(r.URL.Query().Get("name"))
	src, ok := logSources[name]
	if !ok {
		writeJSONError(w, http.StatusBadRequest, "ismeretlen napló")
		return
	}
	lines, _ := strconv.Atoi(r.URL.Query().Get("lines"))
	if lines <= 0 {
		lines = 200
	}
	if lines > 500 {
		lines = 500
	}
	n := strconv.Itoa(lines)

	var content string
	var err error
	if src.kind == "file" {
		if _, statErr := os.Stat(src.target); statErr != nil {
			writeJSON(w, http.StatusOK, map[string]any{"ok": true, "name": name, "content": "(a naplófájl még nem létezik: " + src.target + ")", "time": time.Now().Format(time.RFC3339)})
			return
		}
		content, err = runCmdLimited(15*time.Second, 512*1024, "tail", "-n", n, src.target)
	} else {
		content, err = runCmdLimited(20*time.Second, 512*1024, "journalctl", "-u", src.target, "-n", n, "--no-pager", "-o", "short-iso")
	}
	if err != nil {
		writeJSONError(w, http.StatusInternalServerError, "a napló olvasása sikertelen: %s", lastLines(content, 3))
		return
	}
	writeJSON(w, http.StatusOK, map[string]any{"ok": true, "name": name, "content": content, "time": time.Now().Format(time.RFC3339)})
}
