package main

import (
	"crypto/rand"
	"crypto/rsa"
	"crypto/x509"
	"encoding/base64"
	"encoding/json"
	"encoding/pem"
	"errors"
	"fmt"
	"io"
	"net/http"
	"os"
	"os/user"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"syscall"
	"time"
)

const (
	mailStateDir     = "/var/lib/dokypanel/mail"
	dkimDir          = "/var/rspamd/dkim"
	rspamdDkimConfig = "/etc/rspamd/local.d/dkim_signing.conf"
)

var mailBaseDir = "/var/vmail"

// The Rspamd package stores DKIM keys under /var/lib/rspamd/dkim and runs as _rspamd.
// A telepítő és az agent root tulajdonban tartja a könyvtárat; az _rspamd csak
// a csoportjogosultságon keresztül olvashatja a kulcsokat.
var dkimKeyDir = "/var/lib/rspamd/dkim"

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

// openDirPathNoFollow opens an absolute directory path one component at a time.
// Existing components must be real directories; a symlink is never followed.
func openDirPathNoFollow(path string, create bool, mode os.FileMode) (int, error) {
	clean := filepath.Clean(path)
	if !filepath.IsAbs(clean) {
		return -1, errors.New("a könyvtár útvonala nem abszolút")
	}
	fd, err := syscall.Open("/", syscall.O_RDONLY|syscall.O_DIRECTORY|syscall.O_CLOEXEC, 0)
	if err != nil {
		return -1, err
	}
	for _, part := range strings.Split(strings.TrimPrefix(clean, "/"), "/") {
		if part == "" || part == "." {
			continue
		}
		var next int
		if create {
			next, err = openDirAt(fd, part, mode)
		} else {
			next, err = openExistingDirAt(fd, part)
		}
		_ = syscall.Close(fd)
		if err != nil {
			return -1, err
		}
		fd = next
	}
	return fd, nil
}

func openDKIMKeyDir() (int, int, int, error) {
	fd, err := openDirPathNoFollow(dkimKeyDir, true, 0750)
	if err != nil {
		return -1, 0, 0, err
	}
	_, gid := rspamdUserIDs()
	if os.Geteuid() == 0 {
		if err := setDirPermsFD(fd, 0, gid, 0750); err != nil {
			_ = syscall.Close(fd)
			return -1, 0, 0, err
		}
	} else if err := syscall.Fchmod(fd, 0750); err != nil {
		_ = syscall.Close(fd)
		return -1, 0, 0, err
	}
	return fd, os.Geteuid(), gid, nil
}

func readFileAtNoFollow(dirFD int, name string, maxBytes int64) ([]byte, error) {
	fd, err := syscall.Openat(dirFD, name, syscall.O_RDONLY|syscall.O_NOFOLLOW|syscall.O_CLOEXEC, 0)
	if err != nil {
		return nil, err
	}
	f := os.NewFile(uintptr(fd), name)
	defer f.Close()
	var st syscall.Stat_t
	if err := syscall.Fstat(fd, &st); err != nil {
		return nil, err
	}
	if st.Mode&syscall.S_IFMT != syscall.S_IFREG {
		return nil, errors.New("nem szabályos fájl")
	}
	data, err := io.ReadAll(io.LimitReader(f, maxBytes+1))
	if err != nil {
		return nil, err
	}
	if int64(len(data)) > maxBytes {
		return nil, errors.New("a fájl túl nagy")
	}
	return data, nil
}

// ensureMailDomainDir creates the per-domain vmail directory using directory
// file descriptors so a symlink planted by vmail can never redirect root chown.
func ensureMailDomainDir(domain string, uid, gid int) error {
	baseFD, err := openDirPathNoFollow(mailBaseDir, false, 0700)
	if err != nil {
		return err
	}
	defer syscall.Close(baseFD)
	domainFD, err := openDirAt(baseFD, domain, 0700)
	if err != nil {
		return err
	}
	defer syscall.Close(domainFD)
	return setDirPermsFD(domainFD, uid, gid, 0700)
}

// ensureDKIMKey returns the DKIM TXT record value for a domain, generating a
// 2048 bit RSA key when no key exists yet.
func ensureDKIMKey(domain string) (string, error) {
	dirFD, ownerUID, gid, err := openDKIMKeyDir()
	if err != nil {
		return "", err
	}
	defer syscall.Close(dirFD)
	keyName := domain + ".key"
	keyUID, keyGID := ownerUID, gid
	if os.Geteuid() == 0 {
		keyUID = 0
	}

	if data, err := readFileAtNoFollow(dirFD, keyName, 64<<10); err == nil {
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
	if err := writeFileAtOwner(dirFD, keyName, pemData, 0640, keyUID, keyGID); err != nil {
		return "", err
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

	// Ensure the per-domain mail directory exists without following symlinks.
	if uid, gid := vmailIDs(); uid > 0 {
		if err := ensureMailDomainDir(req.Domain, uid, gid); err != nil {
			writeJSONError(w, http.StatusInternalServerError, "a domain levelezési könyvtárának létrehozása sikertelen: %v", err)
			return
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
	if dirFD, err := openDirPathNoFollow(dkimKeyDir, false, 0750); err == nil {
		_ = removeDirEntryAt(dirFD, req.Domain+".key")
		_ = syscall.Close(dirFD)
	}
	if baseFD, err := openDirPathNoFollow(mailBaseDir, false, 0700); err == nil {
		_ = removeTreeAt(baseFD, req.Domain)
		_ = syscall.Close(baseFD)
	}
	writeJSON(w, http.StatusOK, map[string]any{"ok": true})
}

var mailboxLocalRe = regexp.MustCompile(`^[a-z0-9][a-z0-9._-]{0,63}$`)

type mailboxDirChain struct {
	baseFD   int
	domainFD int
	homeFD   int
}

func (c *mailboxDirChain) close() {
	if c.homeFD >= 0 {
		_ = syscall.Close(c.homeFD)
		c.homeFD = -1
	}
	if c.domainFD >= 0 {
		_ = syscall.Close(c.domainFD)
		c.domainFD = -1
	}
	if c.baseFD >= 0 {
		_ = syscall.Close(c.baseFD)
		c.baseFD = -1
	}
}

func openExistingDirAt(parentFD int, name string) (int, error) {
	return syscall.Openat(parentFD, name, syscall.O_RDONLY|syscall.O_DIRECTORY|syscall.O_NOFOLLOW|syscall.O_CLOEXEC, 0)
}

func openMailboxDirs(baseDir, email string, create bool, uid, gid int) (mailboxDirChain, error) {
	c := mailboxDirChain{baseFD: -1, domainFD: -1, homeFD: -1}
	parts := strings.SplitN(email, "@", 2)
	if len(parts) != 2 || !mailboxLocalRe.MatchString(parts[0]) || !validDomain(parts[1]) {
		return c, errors.New("érvénytelen e-mail cím")
	}
	baseFD, err := syscall.Open(baseDir, syscall.O_RDONLY|syscall.O_DIRECTORY|syscall.O_NOFOLLOW|syscall.O_CLOEXEC, 0)
	if err != nil {
		return c, err
	}
	c.baseFD = baseFD
	if create {
		c.domainFD, err = openDirAt(c.baseFD, parts[1], 0700)
	} else {
		c.domainFD, err = openExistingDirAt(c.baseFD, parts[1])
	}
	if err != nil {
		c.close()
		return c, err
	}
	if create {
		c.homeFD, err = openDirAt(c.domainFD, parts[0], 0700)
	} else {
		c.homeFD, err = openExistingDirAt(c.domainFD, parts[0])
	}
	if err != nil {
		c.close()
		return c, err
	}
	if create {
		if err := setDirPermsFD(c.domainFD, uid, gid, 0700); err != nil {
			c.close()
			return c, err
		}
		if err := setDirPermsFD(c.homeFD, uid, gid, 0700); err != nil {
			c.close()
			return c, err
		}
	}
	return c, nil
}

func procFdPath(fd int, name string) string {
	return "/proc/self/fd/" + strconv.Itoa(fd) + "/" + name
}

func removeDirEntryAt(parentFD int, name string) error {
	err := os.Remove(procFdPath(parentFD, name))
	if err != nil && errors.Is(err, os.ErrNotExist) {
		return nil
	}
	return err
}

func removeTreeAt(parentFD int, name string) error {
	childFD, err := syscall.Openat(parentFD, name, syscall.O_RDONLY|syscall.O_DIRECTORY|syscall.O_NOFOLLOW|syscall.O_CLOEXEC, 0)
	if err != nil {
		if errors.Is(err, syscall.ENOENT) {
			return nil
		}
		if errors.Is(err, syscall.ELOOP) || errors.Is(err, syscall.ENOTDIR) {
			return removeDirEntryAt(parentFD, name)
		}
		return err
	}
	entries, err := os.ReadDir("/proc/self/fd/" + strconv.Itoa(childFD))
	if err != nil {
		_ = syscall.Close(childFD)
		return err
	}
	for _, e := range entries {
		if err := removeTreeAt(childFD, e.Name()); err != nil {
			_ = syscall.Close(childFD)
			return err
		}
	}
	if err := syscall.Close(childFD); err != nil {
		return err
	}
	return removeDirEntryAt(parentFD, name)
}

func writeFileAt(dirFD int, name string, data []byte, mode os.FileMode, uid, gid int) error {
	return writeFileAtOwner(dirFD, name, data, mode, uid, gid)
}

// writeFileAtOwner writes and atomically replaces a file inside an already
// opened directory without ever following a symlink. Negative uid/gid values
// leave the corresponding ownership unchanged.
func writeFileAtOwner(dirFD int, name string, data []byte, mode os.FileMode, uid, gid int) error {
	tmp := fmt.Sprintf(".dokypanel-tmp-%d-%d", os.Getpid(), time.Now().UnixNano())
	fd, err := syscall.Openat(dirFD, tmp, syscall.O_WRONLY|syscall.O_CREAT|syscall.O_EXCL|syscall.O_NOFOLLOW|syscall.O_CLOEXEC, uint32(mode.Perm()))
	if err != nil {
		return err
	}
	f := os.NewFile(uintptr(fd), tmp)
	cleanup := true
	defer func() {
		if cleanup {
			_ = os.Remove(procFdPath(dirFD, tmp))
		}
	}()
	if _, err := f.Write(data); err != nil {
		_ = f.Close()
		return err
	}
	if uid >= 0 || gid >= 0 {
		if err := f.Chown(uid, gid); err != nil {
			_ = f.Close()
			return err
		}
	}
	if err := f.Chmod(mode); err != nil {
		_ = f.Close()
		return err
	}
	if err := f.Close(); err != nil {
		return err
	}
	if err := syscall.Renameat(dirFD, tmp, dirFD, name); err != nil {
		return err
	}
	cleanup = false
	return nil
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

	uid, gid := vmailIDs()
	if uid <= 0 {
		writeJSONError(w, http.StatusInternalServerError, "a vmail felhasználó nem található")
		return
	}
	if req.Script == "" {
		dirs, err := openMailboxDirs(mailBaseDir, req.Email, false, 0, 0)
		if err != nil {
			if errors.Is(err, syscall.ENOENT) {
				writeJSON(w, http.StatusOK, map[string]any{"ok": true})
				return
			}
			writeJSONError(w, http.StatusInternalServerError, "hiba: %v", err)
			return
		}
		defer dirs.close()
		for _, name := range []string{".dovecot.sieve", ".dovecot.sieve.svbin"} {
			if err := removeDirEntryAt(dirs.homeFD, name); err != nil {
				writeJSONError(w, http.StatusInternalServerError, "a szűrőszkript eltávolítása sikertelen: %v", err)
				return
			}
		}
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
	dirs, err := openMailboxDirs(mailBaseDir, req.Email, true, uid, gid)
	if err != nil {
		writeJSONError(w, http.StatusInternalServerError, "hiba: %v", err)
		return
	}
	defer dirs.close()
	if err := writeFileAt(dirs.homeFD, ".dovecot.sieve", []byte(req.Script), 0644, uid, gid); err != nil {
		writeJSONError(w, http.StatusInternalServerError, "a szűrőszkript írása sikertelen: %v", err)
		return
	}
	// Remove a stale compiled version so Dovecot recompiles the new script.
	_ = removeDirEntryAt(dirs.homeFD, ".dovecot.sieve.svbin")
	writeJSON(w, http.StatusOK, map[string]any{"ok": true})
}

func mailboxWebmailDeleteSQL(email string) string {
	escaped := strings.ReplaceAll(email, "'", "''")
	return "DELETE FROM dokypanel_webmail.users WHERE username = '" + escaped + "';"
}

// deleteMailboxData removes the Maildir of a mailbox and its Roundcube profile
// row. A failure of the webmail cleanup does not undo the deletion; it is
// reported as a warning for the panel instead.
func deleteMailboxData(baseDir, email string, _ func(string) error, execSQL func(string, time.Duration) (string, error)) string {
	parts := strings.SplitN(email, "@", 2)
	if len(parts) == 2 {
		dirs, err := openMailboxDirs(baseDir, email, false, 0, 0)
		if err == nil {
			_ = removeTreeAt(dirs.domainFD, parts[0])
			dirs.close()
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
