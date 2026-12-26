package main

import (
	"encoding/json"
	"fmt"
	"net/http"
	"regexp"
	"strings"
	"time"
)

var dbIdentRe = regexp.MustCompile(`^[a-z][a-z0-9_]{1,31}$`)

func validDBIdent(s string) bool { return dbIdentRe.MatchString(s) }

func validDBPassword(pw string) bool {
	if len(pw) < 10 || len(pw) > 128 {
		return false
	}
	for _, r := range pw {
		if r < 33 || r > 126 || r == '\'' || r == '\\' || r == '"' || r == '`' || r == ';' {
			return false
		}
	}
	return true
}

func sqlQuote(s string) string {
	s = strings.ReplaceAll(s, `\`, `\\`)
	s = strings.ReplaceAll(s, `'`, `\'`)
	return "'" + s + "'"
}

type dbApplyReq struct {
	Name     string `json:"name"`
	User     string `json:"user"`
	Password string `json:"password"`
}

func (a *Agent) handleDBApply(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		writeJSONError(w, http.StatusMethodNotAllowed, "method not allowed")
		return
	}
	var req dbApplyReq
	if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
		writeJSONError(w, http.StatusBadRequest, "hibás kérés")
		return
	}
	if !validDBIdent(req.Name) || !validDBIdent(req.User) {
		writeJSONError(w, http.StatusBadRequest, "érvénytelen adatbázis vagy felhasználó név (csak kisbetű, szám és _ engedélyezett, 2-32 karakter)")
		return
	}
	if !validDBPassword(req.Password) {
		writeJSONError(w, http.StatusBadRequest, "a jelszó legalább 10 karakter legyen, és ne tartalmazzon szóközt, idézőjelet, pontosvesszőt vagy backslasht")
		return
	}
	sql := fmt.Sprintf(`CREATE DATABASE IF NOT EXISTS `+"`%s`"+` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '%s'@'localhost' IDENTIFIED BY %s;
ALTER USER '%s'@'localhost' IDENTIFIED BY %s;
GRANT ALL PRIVILEGES ON `+"`%s`"+`.* TO '%s'@'localhost';
FLUSH PRIVILEGES;
`, req.Name, req.User, sqlQuote(req.Password), req.User, sqlQuote(req.Password), req.Name, req.User)

	a.logger.Printf("db apply: %s (user %s)", req.Name, req.User)
	if out, err := runSQL(sql, 30*time.Second); err != nil {
		writeJSONError(w, http.StatusInternalServerError, "MariaDB hiba: %s", out)
		return
	}
	writeJSON(w, http.StatusOK, map[string]any{"ok": true})
}

type dbPasswordReq struct {
	User     string `json:"user"`
	Password string `json:"password"`
}

func (a *Agent) handleDBPassword(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		writeJSONError(w, http.StatusMethodNotAllowed, "method not allowed")
		return
	}
	var req dbPasswordReq
	if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
		writeJSONError(w, http.StatusBadRequest, "hibás kérés")
		return
	}
	if !validDBIdent(req.User) || !validDBPassword(req.Password) {
		writeJSONError(w, http.StatusBadRequest, "érvénytelen felhasználó vagy jelszó")
		return
	}
	sql := fmt.Sprintf("ALTER USER '%s'@'localhost' IDENTIFIED BY %s; FLUSH PRIVILEGES;\n", req.User, sqlQuote(req.Password))
	a.logger.Printf("db password change: %s", req.User)
	if out, err := runSQL(sql, 20*time.Second); err != nil {
		writeJSONError(w, http.StatusInternalServerError, "MariaDB hiba: %s", out)
		return
	}
	writeJSON(w, http.StatusOK, map[string]any{"ok": true})
}

type dbDeleteReq struct {
	Name string `json:"name"`
	User string `json:"user"`
}

func (a *Agent) handleDBDelete(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		writeJSONError(w, http.StatusMethodNotAllowed, "method not allowed")
		return
	}
	var req dbDeleteReq
	if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
		writeJSONError(w, http.StatusBadRequest, "hibás kérés")
		return
	}
	if !validDBIdent(req.Name) || !validDBIdent(req.User) {
		writeJSONError(w, http.StatusBadRequest, "érvénytelen adatbázis vagy felhasználó név")
		return
	}
	sql := fmt.Sprintf("DROP DATABASE IF EXISTS `%s`;\nDROP USER IF EXISTS '%s'@'localhost';\nFLUSH PRIVILEGES;\n", req.Name, req.User)
	a.logger.Printf("db delete: %s (user %s)", req.Name, req.User)
	if out, err := runSQL(sql, 30*time.Second); err != nil {
		writeJSONError(w, http.StatusInternalServerError, "MariaDB hiba: %s", out)
		return
	}
	writeJSON(w, http.StatusOK, map[string]any{"ok": true})
}

func (a *Agent) handleDBDump(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		writeJSONError(w, http.StatusMethodNotAllowed, "method not allowed")
		return
	}
	var req struct {
		Name string `json:"name"`
	}
	if err := json.NewDecoder(r.Body).Decode(&req); err != nil || !validDBIdent(req.Name) {
		writeJSONError(w, http.StatusBadRequest, "érvénytelen adatbázis név")
		return
	}
	a.logger.Printf("db dump: %s", req.Name)
	out, err := runCmd(120*time.Second, "mariadb-dump", "--single-transaction", "--quick", "--routines", "--triggers", "--events", "--default-character-set=utf8mb4", req.Name)
	if err != nil {
		writeJSONError(w, http.StatusInternalServerError, "mysqldump hiba: %s", out)
		return
	}
	w.Header().Set("Content-Type", "application/sql; charset=utf-8")
	w.Header().Set("Cache-Control", "no-store")
	w.WriteHeader(http.StatusOK)
	_, _ = w.Write([]byte(out))
	_, _ = w.Write([]byte("\n"))
}
