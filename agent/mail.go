package main

import (
	"crypto/rand"
	"crypto/rsa"
	"crypto/x509"
	"encoding/base64"
	"encoding/json"
	"encoding/pem"
	"fmt"
	"net/http"
	"os"
	"os/user"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"time"
)

const (
	mailStateDir     = "/var/lib/dokypanel/mail"
	mailBaseDir      = "/var/vmail"
	dkimDir          = "/var/rspamd/dkim"
	rspamdDkimConfig = "/etc/rspamd/local.d/dkim_signing.conf"
)

// The Rspamd package stores DKIM keys under /var/lib/rspamd/dkim and runs as _rspamd.
const dkimKeyDir = "/var/lib/rspamd/dkim"

var emailRe = regexp.MustCompile(`^[a-z0-9][a-z0-9._-]{0,63}@[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$`)

func mailDomainsListPath() string { return filepath.Join(mailStateDir, "domains.list") }

func readMailDomains() []string {
	data, err := os.ReadFile(mailDomainsListPath())
	if err != nil {
		return nil
	}
	var out []string
	for _, line := range strings.Split(string(data), "\n") {
		line = strings.TrimSpace(line)
		if line != "" && validDomain(line) {
			out = append(out, line)
		}
	}
	return out
}

func writeMailDomains(list []string) error {
	if err := os.MkdirAll(mailStateDir, 0750); err != nil {
		return err
	}
	content := ""
	if len(list) > 0 {
		content = strings.Join(list, "\n") + "\n"
	}
	return writeFile(mailDomainsListPath(), []byte(content), 0644)
}

func dkimSigningConfig(domains []string) string {
	var b strings.Builder
	b.WriteString("// DokyPanel által generált Rspamd DKIM aláírás konfiguráció – ne szerkeszd kézzel.\n")
	b.WriteString("enabled = true;\n")
	b.WriteString("sign_authenticated = true;\n")
	b.WriteString("sign_local = true;\n")
	b.WriteString("try_fallback = false;\n")
	b.WriteString("allow_username_mismatch = true;\n")
	b.WriteString("use_domain = \"header\";\n")
	b.WriteString("selector = \"dkim\";\n")
	b.WriteString("path = \"/var/lib/rspamd/dkim/$domain.key\";\n\n")
	b.WriteString("domain {\n")
	for _, d := range domains {
		fmt.Fprintf(&b, "  \"%s\" {\n    selector = \"dkim\";\n    path = \"%s/%s.key\";\n  }\n", d, dkimKeyDir, d)
	}
	b.WriteString("}\n")
	return b.String()
}

func rspamdUserIDs() (int, int) {
	if u, err := user.Lookup("_rspamd"); err == nil {
		uid, _ := strconv.Atoi(u.Uid)
		gid, _ := strconv.Atoi(u.Gid)
		return uid, gid
	}
	if u, err := user.Lookup("rspamd"); err == nil {
		uid, _ := strconv.Atoi(u.Uid)
		gid, _ := strconv.Atoi(u.Gid)
		return uid, gid
	}
	return 0, 0
}

func vmailIDs() (int, int) {
	if u, err := user.Lookup("vmail"); err == nil {
		uid, _ := strconv.Atoi(u.Uid)
		gid, _ := strconv.Atoi(u.Gid)
		return uid, gid
	}
	return 0, 0
}

// ensureDKIMKey returns the DKIM TXT record value for a domain, generating a
// 2048 bit RSA key when no key exists yet.
func ensureDKIMKey(domain string) (string, error) {
	if err := os.MkdirAll(dkimKeyDir, 0750); err != nil {
		return "", err
	}
	keyPath := filepath.Join(dkimKeyDir, domain+".key")
	uid, gid := rspamdUserIDs()
	// The directory must be accessible for the unprivileged Rspamd worker.
	if uid > 0 {
		_ = os.Chown(dkimKeyDir, uid, gid)
		_ = os.Chmod(dkimKeyDir, 0750)
	}

	if data, err := os.ReadFile(keyPath); err == nil {
		var priv *rsa.PrivateKey
		if block, _ := pem.Decode(data); block != nil {
			if k, err := x509.ParsePKCS1PrivateKey(block.Bytes); err == nil {
				priv = k
			} else if k2, err := x509.ParsePKCS8PrivateKey(block.Bytes); err == nil {
				if rk, ok := k2.(*rsa.PrivateKey); ok {
					priv = rk
				}
			}
		}
		if priv != nil {
			pub, err := publicKeyBase64(priv)
			if err != nil {
				return "", err
			}
			return "v=DKIM1; k=rsa; p=" + pub, nil
		}
	}

	priv, err := rsa.GenerateKey(rand.Reader, 2048)
	if err != nil {
		return "", err
	}
	pemData := pem.EncodeToMemory(&pem.Block{Type: "RSA PRIVATE KEY", Bytes: x509.MarshalPKCS1PrivateKey(priv)})
	if err := writeFile(keyPath, pemData, 0600); err != nil {
		return "", err
	}
	if uid > 0 {
		_ = os.Chown(keyPath, uid, gid)
	}
	pub, err := publicKeyBase64(priv)
	if err != nil {
		return "", err
	}
	return "v=DKIM1; k=rsa; p=" + pub, nil
}

func publicKeyBase64(priv *rsa.PrivateKey) (string, error) {
	der, err := x509.MarshalPKIXPublicKey(&priv.PublicKey)
	if err != nil {
		return "", err
	}
	return base64.StdEncoding.EncodeToString(der), nil
}

func (a *Agent) handleMailDomainApply(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		writeJSONError(w, http.StatusMethodNotAllowed, "method not allowed")
		return
	}
	var req struct {
		Domain string `json:"domain"`
	}
	if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
		writeJSONError(w, http.StatusBadRequest, "hibás kérés")
		return
	}
	req.Domain = strings.ToLower(strings.TrimSpace(req.Domain))
	if !validDomain(req.Domain) {
		writeJSONError(w, http.StatusBadRequest, "érvénytelen domain")
		return
	}
	a.logger.Printf("mail domain apply: %s", req.Domain)

	dkimRecord, err := ensureDKIMKey(req.Domain)
	if err != nil {
		writeJSONError(w, http.StatusInternalServerError, "a DKIM kulcs generálása sikertelen: %v", err)
		return
	}

	domains := readMailDomains()
	found := false
	for _, d := range domains {
		if d == req.Domain {
			found = true
		}
	}
	if !found {
		domains = append(domains, req.Domain)
	}

	bConf := backupFile(rspamdDkimConfig)
	bList := backupFile(mailDomainsListPath())
	restore := func() {
		bConf.restore()
		bList.restore()
	}
	if err := writeMailDomains(domains); err != nil {
		restore()
		writeJSONError(w, http.StatusInternalServerError, "a domain lista írása sikertelen: %v", err)
		return
	}
	if err := writeFile(rspamdDkimConfig, []byte(dkimSigningConfig(domains)), 0644); err != nil {
		restore()
		writeJSONError(w, http.StatusInternalServerError, "a Rspamd konfiguráció írása sikertelen: %v", err)
		return
	}
	if out, err := runCmd(20*time.Second, "rspamadm", "configtest"); err != nil {
		restore()
		writeJSONError(w, http.StatusUnprocessableEntity, "Rspamd konfiguráció hiba: %s", lastLines(out, 6))
		return
	}
	if out, err := runCmd(20*time.Second, "systemctl", "reload", "rspamd"); err != nil {
		restore()
		writeJSONError(w, http.StatusInternalServerError, "a Rspamd újratöltése sikertelen: %s", lastLines(out, 6))
		return
	}

	// Ensure the per-domain mail directory exists.
	if uid, gid := vmailIDs(); uid > 0 {
		dir := filepath.Join(mailBaseDir, req.Domain)
		if err := os.MkdirAll(dir, 0700); err == nil {
			_ = os.Chown(dir, uid, gid)
		}
	}

	writeJSON(w, http.StatusOK, map[string]any{"ok": true, "domain": req.Domain, "dkim_record": dkimRecord, "selector": "dkim"})
}

func (a *Agent) handleMailDomainDelete(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		writeJSONError(w, http.StatusMethodNotAllowed, "method not allowed")
		return
	}
	var req struct {
		Domain string `json:"domain"`
	}
	if err := json.NewDecoder(r.Body).Decode(&req); err != nil || !validDomain(strings.ToLower(strings.TrimSpace(req.Domain))) {
		writeJSONError(w, http.StatusBadRequest, "érvénytelen domain")
		return
	}
	req.Domain = strings.ToLower(strings.TrimSpace(req.Domain))
	a.logger.Printf("mail domain delete: %s", req.Domain)

	var domains []string
	for _, d := range readMailDomains() {
		if d != req.Domain {
			domains = append(domains, d)
		}
	}
	bConf := backupFile(rspamdDkimConfig)
	bList := backupFile(mailDomainsListPath())
	if err := writeMailDomains(domains); err != nil {
		writeJSONError(w, http.StatusInternalServerError, "a domain lista írása sikertelen: %v", err)
		return
	}
	if err := writeFile(rspamdDkimConfig, []byte(dkimSigningConfig(domains)), 0644); err != nil {
		bConf.restore()
		bList.restore()
		writeJSONError(w, http.StatusInternalServerError, "a Rspamd konfiguráció írása sikertelen: %v", err)
		return
	}
	if out, err := runCmd(20*time.Second, "rspamadm", "configtest"); err != nil {
		bConf.restore()
		bList.restore()
		writeJSONError(w, http.StatusUnprocessableEntity, "Rspamd konfiguráció hiba: %s", lastLines(out, 6))
		return
	}
	_, _ = runCmd(20*time.Second, "systemctl", "reload", "rspamd")
	_ = os.Remove(filepath.Join(dkimKeyDir, req.Domain+".key"))
	_ = os.RemoveAll(filepath.Join(mailBaseDir, req.Domain))
	writeJSON(w, http.StatusOK, map[string]any{"ok": true})
}

func (a *Agent) handleMailSieveApply(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		writeJSONError(w, http.StatusMethodNotAllowed, "method not allowed")
		return
	}
	var req struct {
		Email  string `json:"email"`
		Script string `json:"script"`
	}
	if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
		writeJSONError(w, http.StatusBadRequest, "hibás kérés")
		return
	}
	req.Email = strings.ToLower(strings.TrimSpace(req.Email))
	if !emailRe.MatchString(req.Email) || len(req.Email) > 254 {
		writeJSONError(w, http.StatusBadRequest, "érvénytelen e-mail cím")
		return
	}
	parts := strings.SplitN(req.Email, "@", 2)
	local, domain := parts[0], parts[1]
	home := filepath.Join(mailBaseDir, domain, local)
	scriptPath := filepath.Join(home, ".dovecot.sieve")

	uid, gid := vmailIDs()
	if uid <= 0 {
		writeJSONError(w, http.StatusInternalServerError, "a vmail felhasználó nem található")
		return
	}
	if req.Script == "" {
		_ = os.Remove(scriptPath)
		writeJSON(w, http.StatusOK, map[string]any{"ok": true})
		return
	}
	if len(req.Script) > 16384 || strings.ContainsRune(req.Script, 0) {
		writeJSONError(w, http.StatusBadRequest, "a szűrőszkript túl hosszú vagy érvénytelen karaktert tartalmaz")
		return
	}
	// Compile check in a temporary file (pigeonhole sievec).
	tmpDir, err := os.MkdirTemp("", "dokypanel-sieve-")
	if err != nil {
		writeJSONError(w, http.StatusInternalServerError, "hiba: %v", err)
		return
	}
	defer os.RemoveAll(tmpDir)
	tmpScript := filepath.Join(tmpDir, "test.sieve")
	if err := os.WriteFile(tmpScript, []byte(req.Script), 0644); err != nil {
		writeJSONError(w, http.StatusInternalServerError, "hiba: %v", err)
		return
	}
	if out, err := runCmd(15*time.Second, "sievec", tmpScript); err != nil {
		writeJSONError(w, http.StatusUnprocessableEntity, "Sieve szintaxis hiba: %s", lastLines(out, 5))
		return
	}
	if err := os.MkdirAll(home, 0700); err != nil {
		writeJSONError(w, http.StatusInternalServerError, "hiba: %v", err)
		return
	}
	_ = os.Chown(home, uid, gid)
	if err := writeFile(scriptPath, []byte(req.Script), 0644); err != nil {
		writeJSONError(w, http.StatusInternalServerError, "a szűrőszkript írása sikertelen: %v", err)
		return
	}
	_ = os.Chown(scriptPath, uid, gid)
	// Remove a stale compiled version so Dovecot recompiles the new script.
	_ = os.Remove(scriptPath + ".svbin")
	writeJSON(w, http.StatusOK, map[string]any{"ok": true})
}

func mailboxWebmailDeleteSQL(email string) string {
	escaped := strings.ReplaceAll(email, "'", "''")
	return "DELETE FROM dokypanel_webmail.users WHERE username = '" + escaped + "';"
}

// deleteMailboxData removes the Maildir of a mailbox and its Roundcube profile
// row. A failure of the webmail cleanup does not undo the deletion; it is
// reported as a warning for the panel instead.
func deleteMailboxData(baseDir, email string, removeAll func(string) error, execSQL func(string, time.Duration) (string, error)) string {
	parts := strings.SplitN(email, "@", 2)
	if len(parts) == 2 {
		home := filepath.Clean(filepath.Join(baseDir, parts[1], parts[0]))
		if strings.HasPrefix(home, filepath.Clean(baseDir)+string(os.PathSeparator)) {
			_ = removeAll(home)
		}
	}
	if _, err := execSQL(mailboxWebmailDeleteSQL(email), 10*time.Second); err != nil {
		return "A webmail-beállítások törlése nem sikerült (a postafiók és a levelei törölve)."
	}
	return ""
}

// handleMailboxDelete removes the Maildir and webmail profile of a single
// mailbox (called after the panel removed the mailbox from the database).
func (a *Agent) handleMailboxDelete(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		writeJSONError(w, http.StatusMethodNotAllowed, "method not allowed")
		return
	}
	var req struct {
		Email string `json:"email"`
	}
	if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
		writeJSONError(w, http.StatusBadRequest, "hibás kérés")
		return
	}
	req.Email = strings.ToLower(strings.TrimSpace(req.Email))
	if !emailRe.MatchString(req.Email) {
		writeJSONError(w, http.StatusBadRequest, "érvénytelen e-mail cím")
		return
	}
	warning := deleteMailboxData(mailBaseDir, req.Email, os.RemoveAll, runSQL)
	if warning != "" {
		a.logger.Printf("mailbox delete: %s (webmail profile cleanup failed)", req.Email)
	} else {
		a.logger.Printf("mailbox delete: %s", req.Email)
	}
	resp := map[string]any{"ok": true}
	if warning != "" {
		resp["warning"] = warning
	}
	writeJSON(w, http.StatusOK, resp)
}

func (a *Agent) handleMailStatus(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodGet {
		writeJSONError(w, http.StatusMethodNotAllowed, "method not allowed")
		return
	}
	queue := 0
	if out, _ := runCmd(10*time.Second, "postqueue", "-j"); out != "" {
		for _, line := range strings.Split(out, "\n") {
			if strings.TrimSpace(line) != "" {
				queue++
			}
		}
	}
	writeJSON(w, http.StatusOK, map[string]any{"ok": true, "queue": queue})
}
