package main

import (
	"encoding/json"
	"net/http"
	"regexp"
	"syscall"
)

var (
	pmaSessionDir    = "/var/lib/php/dokypanel-pma-sessions"
	pmaSessionIDRe   = regexp.MustCompile(`^[a-f0-9]{32}$`)
	pmaSessionLookup = func() (int, int, error) {
		return lookupUIDGID("dokypanel-pma")
	}
)

// handlePmaSessionOwner hands a freshly written phpMyAdmin signon session file
// over to the dokypanel-pma user. PHP's files session handler refuses to read a
// session file created by a different UID, even with group permissions.
func (a *Agent) handlePmaSessionOwner(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		writeJSONError(w, http.StatusMethodNotAllowed, "method not allowed")
		return
	}
	var req struct {
		ID string `json:"id"`
	}
	if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
		writeJSONError(w, http.StatusBadRequest, "hibás kérés")
		return
	}
	if !pmaSessionIDRe.MatchString(req.ID) {
		writeJSONError(w, http.StatusBadRequest, "érvénytelen session azonosító")
		return
	}
	uid, gid, err := pmaSessionLookup()
	if err != nil {
		writeJSONError(w, http.StatusInternalServerError, "a dokypanel-pma felhasználó nem található")
		return
	}
	path := pmaSessionDir + "/sess_" + req.ID
	fd, err := syscall.Open(path, syscall.O_RDONLY|syscall.O_NOFOLLOW, 0)
	if err != nil {
		writeJSONError(w, http.StatusNotFound, "a session fájl nem található")
		return
	}
	defer syscall.Close(fd)
	var st syscall.Stat_t
	if err := syscall.Fstat(fd, &st); err != nil {
		writeJSONError(w, http.StatusInternalServerError, "a session fájl nem ellenőrizhető")
		return
	}
	if st.Mode&syscall.S_IFMT != syscall.S_IFREG {
		writeJSONError(w, http.StatusBadRequest, "a session fájl nem szabályos fájl")
		return
	}
	if err := syscall.Fchown(fd, uid, gid); err != nil {
		writeJSONError(w, http.StatusInternalServerError, "a session fájl tulajdonjogának beállítása sikertelen")
		return
	}
	if err := syscall.Fchmod(fd, 0660); err != nil {
		writeJSONError(w, http.StatusInternalServerError, "a session fájl jogosultságának beállítása sikertelen")
		return
	}
	writeJSON(w, http.StatusOK, map[string]any{"ok": true})
}
