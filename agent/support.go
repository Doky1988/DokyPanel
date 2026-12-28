package main

import (
	"bytes"
	"crypto/ed25519"
	"crypto/rand"
	"crypto/sha256"
	"encoding/base64"
	"encoding/binary"
	"encoding/json"
	"encoding/pem"
	"errors"
	"fmt"
	"io"
	"log"
	"net/http"
	"os"
	"os/exec"
	"os/user"
	"path/filepath"
	"sort"
	"strconv"
	"strings"
	"sync"
	"time"
)

// A támogatási hozzáférés egy külön, alapból letiltott rendszerfelhasználón
// keresztül biztosít ideiglenes SSH-belépést. A privát kulcs csak az indító
// HTTP-válaszban jelenik meg egyszer, fájlba vagy naplóba soha nem kerül.
const supportUserName = "dokypanel-support"

var (
	supportHome               = "/var/lib/dokypanel-support"
	supportAuthorizedKeysFile = supportHome + "/.ssh/authorized_keys"
	supportSudoersFile        = "/etc/sudoers.d/dokypanel-support"
	supportStateFile          = "/var/lib/dokypanel/support-session.json"
	supportLastFile           = "/var/lib/dokypanel/support-last.json"
	supportLogPaths           = []string{
		"/var/log/dokypanel",
		"/var/log/roundcube",
		"/var/log/proftpd",
		"/var/log/rspamd",
		"/opt/dokypanel/panel/storage/logs",
	}
	supportTraversePaths = []string{
		"/opt/dokypanel",
		"/opt/dokypanel/panel",
		"/opt/dokypanel/panel/storage",
	}
	supportHostKeyFiles = []string{
		"/etc/ssh/ssh_host_ed25519_key.pub",
		"/etc/ssh/ssh_host_ecdsa_key.pub",
		"/etc/ssh/ssh_host_rsa_key.pub",
	}

	supportRun        = runCmd
	supportUserLookup = func() (int, int, bool) {
		u, err := user.Lookup(supportUserName)
		if err != nil {
			return 0, 0, false
		}
		uid, _ := strconv.Atoi(u.Uid)
		gid, _ := strconv.Atoi(u.Gid)
		return uid, gid, true
	}
	supportGroupExists = func(name string) bool {
		_, err := user.LookupGroup(name)
		return err == nil
	}
	supportNow            = time.Now
	supportHostname       = os.Hostname
	supportSSHPort        = sshPort
	supportScheduleExpiry = func(d time.Duration, f func()) *time.Timer {
		return time.AfterFunc(d, f)
	}
	supportVerifyProcesses = supportUserProcessesRunning
)

var supportDurations = map[int]bool{1: true, 2: true, 4: true, 8: true, 12: true}

var (
	errSupportInvalidMode     = errors.New("érvénytelen támogatási mód")
	errSupportInvalidDuration = errors.New("az időtartam 1, 2, 4, 8 vagy 12 óra lehet")
	errSupportAlreadyActive   = errors.New("már aktív egy támogatási munkamenet")
)

type supportSession struct {
	ID        string    `json:"id"`
	Mode      string    `json:"mode"`
	StartedAt time.Time `json:"started_at"`
	ExpiresAt time.Time `json:"expires_at"`
}

type SupportConnection struct {
	Session    string `json:"session"`
	RemoteHost string `json:"remote_host"`
	LoginAt    string `json:"login_at"`
	State      string `json:"state"`
	TTY        string `json:"tty,omitempty"`
	Service    string `json:"service,omitempty"`
}

type SupportEnded struct {
	ID        string `json:"id"`
	Mode      string `json:"mode"`
	StartedAt string `json:"started_at"`
	ExpiresAt string `json:"expires_at"`
	EndedAt   string `json:"ended_at"`
	Reason    string `json:"reason"`
}

type SupportStatus struct {
	Active             bool                `json:"active"`
	ID                 string              `json:"id,omitempty"`
	Mode               string              `json:"mode,omitempty"`
	StartedAt          string              `json:"started_at,omitempty"`
	ExpiresAt          string              `json:"expires_at,omitempty"`
	RemainingSeconds   int64               `json:"remaining_seconds"`
	User               string              `json:"user"`
	Hostname           string              `json:"hostname"`
	SSHPort            int                 `json:"ssh_port"`
	HostKeyType        string              `json:"host_key_type,omitempty"`
	HostKeyFingerprint string              `json:"host_key_fingerprint,omitempty"`
	HostKeyPublic      string              `json:"host_key_public,omitempty"`
	Connected          bool                `json:"connected"`
	Connections        []SupportConnection `json:"connections"`
	LastEnded          *SupportEnded       `json:"last_ended,omitempty"`
	CleanupError       string              `json:"cleanup_error,omitempty"`
}

type supportConnectionInfo struct {
	Host               string `json:"host"`
	Port               int    `json:"port"`
	User               string `json:"user"`
	Command            string `json:"command"`
	HostKeyType        string `json:"host_key_type,omitempty"`
	HostKeyFingerprint string `json:"host_key_fingerprint,omitempty"`
	HostKeyPublic      string `json:"host_key_public,omitempty"`
}

type supportStartResult struct {
	OK         bool                  `json:"ok"`
	Support    SupportStatus         `json:"support"`
	PrivateKey string                `json:"private_key"`
	Connection supportConnectionInfo `json:"connection"`
}

type supportStopResult struct {
	OK      bool          `json:"ok"`
	Stopped bool          `json:"stopped"`
	Support SupportStatus `json:"support"`
	Ended   *SupportEnded `json:"ended,omitempty"`
}

type supportManager struct {
	mu     sync.Mutex
	state  *supportSession
	timer  *time.Timer
	logger *log.Logger

	serverInfoExpires time.Time
	serverHostname    string
	serverPort        int
	serverHostKeyType string
	serverHostKeyFpr  string
	serverHostKeyPub  string
	cleanupErr        string
	cleanupAttempts   int
}

func newSupportManager(logger *log.Logger) *supportManager {
	return &supportManager{logger: logger}
}

func (a *Agent) supportManager() *supportManager {
	a.supportOnce.Do(func() {
		a.supportMgr = newSupportManager(a.logger)
	})
	return a.supportMgr
}

func validSupportMode(mode string) bool {
	return mode == "diagnostics" || mode == "fix"
}

func validSupportDuration(hours int) bool {
	return supportDurations[hours]
}

// startupCleanup zárja az esetleg nyitva maradt támogatási munkamenetet,
// amikor az agent (újra)indul. Ilyenkor soha nem állítjuk vissza a munkamenetet.
func (m *supportManager) startupCleanup() {
	m.mu.Lock()
	defer m.mu.Unlock()

	m.loadStateLocked()
	st := m.state
	if st == nil {
		// Lezárt állapotban is távolítsunk el minden esetleges maradványt,
		// de csak akkor futtassunk rendszerparancsokat, ha van support fiók
		// vagy support-állomány.
		if _, _, ok := supportUserLookup(); !ok && !supportArtifactsExist() {
			return
		}
	}
	reason := "startup"
	if st != nil && !supportNow().Before(st.ExpiresAt) {
		reason = "expired"
	}
	if err := m.cleanupLocked(reason, st); err != nil {
		if m.logger != nil {
			m.logger.Printf("support access startup cleanup failed: %v", err)
		}
		return
	}
	if st != nil && m.logger != nil {
		m.logger.Printf("support access closed on startup: id=%s mode=%s reason=%s", st.ID, st.Mode, reason)
	}
}

func supportArtifactsExist() bool {
	for _, p := range []string{supportAuthorizedKeysFile, supportSudoersFile, supportStateFile} {
		if _, err := os.Lstat(p); err == nil {
			return true
		}
	}
	return false
}

func (m *supportManager) loadStateLocked() {
	if m.state != nil {
		return
	}
	b, err := os.ReadFile(supportStateFile)
	if err != nil {
		return
	}
	var st supportSession
	if err := json.Unmarshal(b, &st); err != nil || st.ID == "" || !validSupportMode(st.Mode) || st.ExpiresAt.IsZero() {
		_ = os.Remove(supportStateFile)
		return
	}
	m.state = &st
}

func (m *supportManager) scheduleExpiryLocked(st *supportSession) {
	if m.timer != nil {
		m.timer.Stop()
		m.timer = nil
	}
	if supportScheduleExpiry == nil {
		return
	}
	delay := st.ExpiresAt.Sub(supportNow())
	if delay < 0 {
		delay = 0
	}
	id := st.ID
	m.timer = supportScheduleExpiry(delay, func() {
		m.mu.Lock()
		defer m.mu.Unlock()
		if m.state == nil || m.state.ID != id {
			return
		}
		if supportNow().Before(m.state.ExpiresAt) {
			m.scheduleExpiryLocked(m.state)
			return
		}
		expired := m.state
		err := m.cleanupLocked("expired", expired)
		if m.logger != nil {
			if err != nil {
				m.logger.Printf("support access expiry cleanup failed: id=%s err=%v", expired.ID, err)
			} else {
				m.logger.Printf("support access expired: id=%s mode=%s", expired.ID, expired.Mode)
			}
		}
	})
}

func (m *supportManager) start(mode string, durationHours int) (*supportStartResult, error) {
	if !validSupportMode(mode) {
		return nil, errSupportInvalidMode
	}
	if !validSupportDuration(durationHours) {
		return nil, errSupportInvalidDuration
	}

	m.mu.Lock()
	defer m.mu.Unlock()

	m.loadStateLocked()
	if m.state != nil {
		if supportNow().Before(m.state.ExpiresAt) {
			return nil, errSupportAlreadyActive
		}
		if err := m.cleanupLocked("expired", m.state); err != nil {
			return nil, fmt.Errorf("a lejárt támogatási munkamenet lezárása sikertelen: %v", err)
		}
	}
	// Indítás előtt minden régi maradványt eltávolítunk (kulcs, sudoers, ACL).
	if err := m.removeSupportArtifactsLocked(); err != nil {
		return nil, fmt.Errorf("a korábbi támogatási maradványok eltávolítása sikertelen: %v", err)
	}

	privateKey, publicKey, err := generateSupportKeypair()
	if err != nil {
		return nil, fmt.Errorf("a támogatási kulcs generálása sikertelen: %v", err)
	}
	now := supportNow().UTC()
	st := &supportSession{
		ID:        randomSupportID(),
		Mode:      mode,
		StartedAt: now,
		ExpiresAt: now.Add(time.Duration(durationHours) * time.Hour),
	}

	if err := m.setupSupportSessionLocked(st, publicKey); err != nil {
		_ = m.removeSupportArtifactsLocked()
		return nil, err
	}
	if err := writeSupportStateFile(st); err != nil {
		_ = m.removeSupportArtifactsLocked()
		return nil, fmt.Errorf("a támogatási munkamenet mentése sikertelen: %v", err)
	}

	m.state = st
	m.scheduleExpiryLocked(st)
	status := m.statusLocked()
	if m.logger != nil {
		m.logger.Printf("support access started: id=%s mode=%s hours=%d expires=%s", st.ID, st.Mode, durationHours, st.ExpiresAt.Format(time.RFC3339))
	}

	return &supportStartResult{
		OK:         true,
		Support:    status,
		PrivateKey: privateKey,
		Connection: buildSupportConnectionInfo(status),
	}, nil
}

func (m *supportManager) stop() (*supportStopResult, error) {
	m.mu.Lock()
	defer m.mu.Unlock()

	m.loadStateLocked()
	res := &supportStopResult{OK: true}
	if m.state != nil {
		st := m.state
		if err := m.cleanupLocked("stopped", st); err != nil {
			return nil, err
		}
		res.Stopped = true
		res.Support = m.statusLocked()
		res.Ended = res.Support.LastEnded
		if m.logger != nil {
			m.logger.Printf("support access stopped: id=%s mode=%s", st.ID, st.Mode)
		}
		return res, nil
	}

	// Aktív állapot nélkül is távolítsunk el minden esetleges maradványt.
	if err := m.removeSupportArtifactsLocked(); err != nil {
		return nil, err
	}
	res.Support = m.statusLocked()
	return res, nil
}

func (m *supportManager) status() SupportStatus {
	m.mu.Lock()
	defer m.mu.Unlock()

	m.loadStateLocked()
	if m.state != nil && !supportNow().Before(m.state.ExpiresAt) {
		st := m.state
		if err := m.cleanupLocked("expired", st); err != nil && m.logger != nil {
			m.logger.Printf("support access expiry cleanup failed: id=%s err=%v", st.ID, err)
		}
	}
	return m.statusLocked()
}

func (m *supportManager) statusLocked() SupportStatus {
	now := supportNow()
	if m.serverInfoExpires.IsZero() || !now.Before(m.serverInfoExpires) {
		m.serverHostname = supportHostnameValue()
		m.serverPort = supportSSHPort()
		m.serverHostKeyType, m.serverHostKeyFpr, m.serverHostKeyPub = supportHostKeyInfo()
		m.serverInfoExpires = now.Add(60 * time.Second)
	}
	res := SupportStatus{
		User:               supportUserName,
		Hostname:           m.serverHostname,
		SSHPort:            m.serverPort,
		HostKeyType:        m.serverHostKeyType,
		HostKeyFingerprint: m.serverHostKeyFpr,
		HostKeyPublic:      m.serverHostKeyPub,
		Connections:        []SupportConnection{},
		CleanupError:       m.cleanupErr,
	}

	if m.state != nil {
		st := m.state
		res.Active = true
		res.ID = st.ID
		res.Mode = st.Mode
		res.StartedAt = st.StartedAt.UTC().Format(time.RFC3339)
		res.ExpiresAt = st.ExpiresAt.UTC().Format(time.RFC3339)
		remaining := int64(st.ExpiresAt.Sub(supportNow()).Seconds())
		if remaining < 0 {
			remaining = 0
		}
		res.RemainingSeconds = remaining
		conns := collectSupportConnections()
		if conns == nil {
			conns = []SupportConnection{}
		}
		res.Connections = conns
		res.Connected = len(conns) > 0
	} else {
		res.LastEnded = readSupportLastEnded()
	}
	return res
}

func supportHostnameValue() string {
	h, err := supportHostname()
	if err != nil {
		return ""
	}
	return strings.TrimSpace(h)
}

func buildSupportConnectionInfo(status SupportStatus) supportConnectionInfo {
	return supportConnectionInfo{
		Host:               status.Hostname,
		Port:               status.SSHPort,
		User:               status.User,
		Command:            fmt.Sprintf("ssh -i dokypanel-support.key -o IdentitiesOnly=yes -p %d %s@%s", status.SSHPort, status.User, status.Hostname),
		HostKeyType:        status.HostKeyType,
		HostKeyFingerprint: status.HostKeyFingerprint,
		HostKeyPublic:      status.HostKeyPublic,
	}
}

func (m *supportManager) cleanupLocked(reason string, st *supportSession) error {
	if m.timer != nil {
		m.timer.Stop()
		m.timer = nil
	}
	err := m.removeSupportArtifactsLocked()
	if err != nil {
		// Hiba esetén az állapot és a state fájl marad, hogy a lejárat továbbra is
		// aktívnak látszódjon, és a takarítás backoffal újrapróbálható legyen.
		m.cleanupErr = err.Error()
		m.cleanupAttempts++
		if st != nil {
			m.state = st
			_ = writeSupportStateFile(st)
			delay := time.Duration(m.cleanupAttempts) * 15 * time.Second
			if delay > 5*time.Minute {
				delay = 5 * time.Minute
			}
			id := st.ID
			retryReason := reason
			if m.timer != nil {
				m.timer.Stop()
			}
			m.timer = supportScheduleExpiry(delay, func() {
				m.mu.Lock()
				defer m.mu.Unlock()
				if m.state == nil || m.state.ID != id {
					return
				}
				if err := m.cleanupLocked(retryReason, m.state); err != nil && m.logger != nil {
					m.logger.Printf("support access cleanup retry failed: id=%s err=%v", id, err)
				}
			})
		}
		return err
	}
	m.cleanupErr = ""
	m.cleanupAttempts = 0
	m.state = nil
	_ = removeIfExists(supportStateFile)
	if st != nil {
		if werr := writeSupportLastEnded(st, reason); werr != nil && m.logger != nil {
			m.logger.Printf("support access last-event write failed: %v", werr)
		}
	}
	return nil
}

func (m *supportManager) setupSupportSessionLocked(st *supportSession, publicKey string) error {
	if _, _, ok := supportUserLookup(); !ok {
		out, err := supportRun(20*time.Second, "useradd", "--system", "--user-group", "--no-create-home",
			"--home-dir", supportHome, "--shell", "/usr/sbin/nologin", supportUserName)
		if err != nil {
			return fmt.Errorf("a támogatási felhasználó létrehozása sikertelen: %s", cmdError(out, err))
		}
	}
	if err := ensureSupportDirs(); err != nil {
		return err
	}

	// A support fiók jelszava végig zárolt marad; csak a shellt és a kulcsot
	// nyitjuk meg a munkamenet idejére.
	if out, err := supportRun(10*time.Second, "usermod", "--home", supportHome, "--shell", "/bin/bash", supportUserName); err != nil {
		return fmt.Errorf("a támogatási felhasználó beállítása sikertelen: %s", cmdError(out, err))
	}

	if st.Mode == "diagnostics" {
		for _, group := range []string{"adm", "systemd-journal"} {
			if !supportGroupExists(group) {
				return fmt.Errorf("a(z) %s csoport nem található a rendszeren", group)
			}
		}
		if out, err := supportRun(10*time.Second, "usermod", "--groups", "adm,systemd-journal", supportUserName); err != nil {
			return fmt.Errorf("a támogatási felhasználó csoportjainak beállítása sikertelen: %s", cmdError(out, err))
		}
		if err := grantSupportLogACLs(); err != nil {
			return err
		}
		if err := removeIfExists(supportSudoersFile); err != nil {
			return fmt.Errorf("a sudoers fájl eltávolítása sikertelen: %v", err)
		}
	} else {
		if out, err := supportRun(10*time.Second, "usermod", "--groups", "", supportUserName); err != nil {
			return fmt.Errorf("a támogatási felhasználó csoportjainak törlése sikertelen: %s", cmdError(out, err))
		}
		if err := writeSupportSudoers(); err != nil {
			return err
		}
	}

	line := supportAuthorizedKeyLine(publicKey, st.ExpiresAt)
	if err := writeFile(supportAuthorizedKeysFile, []byte(line+"\n"), 0644); err != nil {
		return fmt.Errorf("az engedélyezett kulcs mentése sikertelen: %v", err)
	}
	if os.Geteuid() == 0 {
		_ = os.Chown(supportAuthorizedKeysFile, 0, 0)
		_ = os.Chmod(supportAuthorizedKeysFile, 0644)
	}
	return nil
}

func ensureSupportDirs() error {
	for _, dir := range []string{supportHome, filepath.Dir(supportAuthorizedKeysFile)} {
		fi, err := os.Lstat(dir)
		if errors.Is(err, os.ErrNotExist) {
			if err := os.MkdirAll(dir, 0755); err != nil {
				return fmt.Errorf("a támogatási könyvtár létrehozása sikertelen: %v", err)
			}
		} else if err != nil {
			return fmt.Errorf("a támogatási könyvtár ellenőrzése sikertelen: %v", err)
		} else if fi.Mode()&os.ModeSymlink != 0 || !fi.IsDir() {
			return fmt.Errorf("a támogatási könyvtár nem szabályos könyvtár: %s", dir)
		}
		if err := os.Chmod(dir, 0755); err != nil {
			return fmt.Errorf("a támogatási könyvtár jogosultságának beállítása sikertelen: %v", err)
		}
		if os.Geteuid() == 0 {
			_ = os.Chown(dir, 0, 0)
		}
	}
	return nil
}

func writeSupportSudoers() error {
	if err := os.MkdirAll(filepath.Dir(supportSudoersFile), 0755); err != nil {
		return fmt.Errorf("a sudoers könyvtár létrehozása sikertelen: %v", err)
	}
	content := "# DokyPanel ideiglenes támogatási hozzáférés – automatikusan törlődik\n" +
		supportUserName + " ALL=(ALL:ALL) NOPASSWD: ALL\n"
	tmp := supportSudoersFile + ".dokypanel-tmp"
	if err := writeFile(tmp, []byte(content), 0440); err != nil {
		return fmt.Errorf("a sudoers fájl írása sikertelen: %v", err)
	}
	defer func() { _ = os.Remove(tmp) }()
	out, err := supportRun(10*time.Second, "visudo", "-cf", tmp)
	if err != nil {
		return fmt.Errorf("a sudoers fájl ellenőrzése sikertelen: %s", lastLines(out, 3))
	}
	if err := os.Rename(tmp, supportSudoersFile); err != nil {
		return fmt.Errorf("a sudoers fájl aktiválása sikertelen: %v", err)
	}
	if os.Geteuid() == 0 {
		_ = os.Chown(supportSudoersFile, 0, 0)
		_ = os.Chmod(supportSudoersFile, 0440)
	}
	return nil
}

func (m *supportManager) removeSupportArtifactsLocked() error {
	var errs []string
	addErr := func(format string, args ...any) {
		errs = append(errs, fmt.Sprintf(format, args...))
	}

	// 1. Azonnal visszavonjuk a belépést és a sudót.
	for _, p := range []string{supportAuthorizedKeysFile, supportSudoersFile, supportSudoersFile + ".dokypanel-tmp"} {
		if err := removeIfExists(p); err != nil {
			addErr("%s eltávolítása sikertelen: %v", p, err)
		}
	}

	_, _, userExists := supportUserLookup()
	if userExists {
		// 2. Minden aktív támogatási folyamat és session leállítása.
		if err := killSupportSessionsLocked(); err != nil {
			addErr("%v", err)
		}

		// 3. Csoportok és shell visszaállítása, majd a napló-ACL-ok eltávolítása.
		if out, err := supportRun(10*time.Second, "usermod", "--groups", "", supportUserName); err != nil {
			addErr("a támogatási csoportok törlése sikertelen: %s", cmdError(out, err))
		}
		if out, err := supportRun(10*time.Second, "usermod", "--shell", "/usr/sbin/nologin", supportUserName); err != nil {
			addErr("a támogatási felhasználó letiltása sikertelen: %s", cmdError(out, err))
		}
		for _, e := range removeSupportLogACLsLocked() {
			errs = append(errs, e)
		}
	}

	if len(errs) > 0 {
		return errors.New(strings.Join(errs, "; "))
	}
	return nil
}

func benignLoginctlError(out string, err error) bool {
	text := strings.ToLower(out + " " + err.Error())
	return strings.Contains(text, "not logged in or lingering") ||
		strings.Contains(text, "no such session") ||
		strings.Contains(text, "no session")
}

func killSupportSessionsLocked() error {
	var errs []string
	connections := collectSupportConnections()
	for _, c := range connections {
		if c.Session == "" {
			continue
		}
		if out, err := supportRun(10*time.Second, "loginctl", "--signal=SIGKILL", "--kill-whom=all", "kill-session", c.Session); err != nil && !benignLoginctlError(out, err) {
			errs = append(errs, fmt.Sprintf("%s session leállítása sikertelen: %s", c.Session, cmdError(out, err)))
		}
	}
	// Ha nincs munkamenet, a terminate-user normál esetben hibával tér vissza
	// ("not logged in or lingering"); ilyenkor nincs mit leállítani.
	if len(connections) > 0 {
		if out, err := supportRun(15*time.Second, "loginctl", "terminate-user", supportUserName); err != nil && !benignLoginctlError(out, err) {
			errs = append(errs, fmt.Sprintf("a támogatási felhasználó munkameneteinek leállítása sikertelen: %s", cmdError(out, err)))
		}
	}
	if out, err := supportRun(15*time.Second, "pkill", "-KILL", "-u", supportUserName); err != nil && !isExitStatus(err, 1) {
		errs = append(errs, fmt.Sprintf("a támogatási folyamatok leállítása sikertelen: %s", cmdError(out, err)))
	}
	if remaining := collectSupportConnections(); len(remaining) > 0 {
		errs = append(errs, fmt.Sprintf("%d támogatási munkamenet még él", len(remaining)))
	}
	if supportVerifyProcesses != nil && supportVerifyProcesses() {
		errs = append(errs, "támogatási felhasználóhoz tartozó folyamat még fut")
	}
	if len(errs) > 0 {
		return errors.New(strings.Join(errs, "; "))
	}
	return nil
}

func isExitStatus(err error, code int) bool {
	var exitErr *exec.ExitError
	return errors.As(err, &exitErr) && exitErr.ExitCode() == code
}

func supportUserProcessesRunning() bool {
	uid, _, ok := supportUserLookup()
	if !ok {
		return true
	}
	entries, err := os.ReadDir("/proc")
	if err != nil {
		return true
	}
	for _, e := range entries {
		if !isDigits(e.Name()) {
			continue
		}
		b, err := os.ReadFile("/proc/" + e.Name() + "/status")
		if err != nil {
			continue
		}
		for _, line := range strings.Split(string(b), "\n") {
			if !strings.HasPrefix(line, "Uid:") {
				continue
			}
			fields := strings.Fields(strings.TrimPrefix(line, "Uid:"))
			if len(fields) > 0 && fields[0] == strconv.Itoa(uid) {
				return true
			}
			break
		}
	}
	return false
}

func grantSupportLogACLs() error {
	for _, p := range supportLogPaths {
		fi, err := os.Lstat(p)
		if errors.Is(err, os.ErrNotExist) {
			continue
		}
		if err != nil {
			return fmt.Errorf("a naplókönyvtár ellenőrzése sikertelen (%s): %v", p, err)
		}
		if fi.Mode()&os.ModeSymlink != 0 || !fi.IsDir() {
			return fmt.Errorf("a naplókönyvtár nem szabályos könyvtár: %s", p)
		}
		if out, err := supportRun(60*time.Second, "setfacl", "-R", "-P", "-m", "u:"+supportUserName+":rX", "--", p); err != nil {
			return fmt.Errorf("a napló olvasási ACL beállítása sikertelen (%s): %s", p, cmdError(out, err))
		}
		if out, err := supportRun(60*time.Second, "find", p, "-type", "d", "-exec", "setfacl", "-m", "d:u:"+supportUserName+":rX", "{}", "+"); err != nil {
			return fmt.Errorf("a napló alapértelmezett ACL beállítása sikertelen (%s): %s", p, cmdError(out, err))
		}
	}
	for _, p := range supportTraversePaths {
		fi, err := os.Lstat(p)
		if errors.Is(err, os.ErrNotExist) {
			continue
		}
		if err != nil {
			return fmt.Errorf("az útvonal ellenőrzése sikertelen (%s): %v", p, err)
		}
		if fi.Mode()&os.ModeSymlink != 0 || !fi.IsDir() {
			return fmt.Errorf("az útvonal nem szabályos könyvtár: %s", p)
		}
		if out, err := supportRun(30*time.Second, "setfacl", "-m", "u:"+supportUserName+":--x", "--", p); err != nil {
			return fmt.Errorf("az útvonal-ACL beállítása sikertelen (%s): %s", p, cmdError(out, err))
		}
	}
	return nil
}

func removeSupportLogACLsLocked() []string {
	var errs []string
	for _, p := range supportLogPaths {
		fi, err := os.Lstat(p)
		if err != nil || fi.Mode()&os.ModeSymlink != 0 || !fi.IsDir() {
			continue
		}
		if out, err := supportRun(60*time.Second, "find", p, "-type", "d", "-exec", "setfacl", "-x", "d:u:"+supportUserName, "{}", "+"); err != nil {
			errs = append(errs, fmt.Sprintf("a napló alapértelmezett ACL törlése sikertelen (%s): %s", p, cmdError(out, err)))
		}
		if out, err := supportRun(60*time.Second, "setfacl", "-R", "-P", "-x", "u:"+supportUserName, "--", p); err != nil {
			errs = append(errs, fmt.Sprintf("a napló ACL törlése sikertelen (%s): %s", p, cmdError(out, err)))
		}
	}
	for _, p := range supportTraversePaths {
		fi, err := os.Lstat(p)
		if err != nil || fi.Mode()&os.ModeSymlink != 0 || !fi.IsDir() {
			continue
		}
		if out, err := supportRun(30*time.Second, "setfacl", "-x", "u:"+supportUserName, "--", p); err != nil {
			errs = append(errs, fmt.Sprintf("az útvonal-ACL törlése sikertelen (%s): %s", p, cmdError(out, err)))
		}
	}
	return errs
}

func cmdError(out string, err error) string {
	if msg := lastLines(strings.TrimSpace(out), 3); msg != "" {
		return msg
	}
	return err.Error()
}

func writeSupportStateFile(st *supportSession) error {
	b, err := json.MarshalIndent(st, "", "  ")
	if err != nil {
		return err
	}
	if err := writeFile(supportStateFile, append(b, '\n'), 0600); err != nil {
		return err
	}
	if os.Geteuid() == 0 {
		_ = os.Chown(supportStateFile, 0, 0)
		_ = os.Chmod(supportStateFile, 0600)
	}
	return nil
}

func writeSupportLastEnded(st *supportSession, reason string) error {
	ev := SupportEnded{
		ID:        st.ID,
		Mode:      st.Mode,
		StartedAt: st.StartedAt.UTC().Format(time.RFC3339),
		ExpiresAt: st.ExpiresAt.UTC().Format(time.RFC3339),
		EndedAt:   supportNow().UTC().Format(time.RFC3339),
		Reason:    reason,
	}
	b, err := json.MarshalIndent(ev, "", "  ")
	if err != nil {
		return err
	}
	if err := writeFile(supportLastFile, append(b, '\n'), 0600); err != nil {
		return err
	}
	if os.Geteuid() == 0 {
		_ = os.Chown(supportLastFile, 0, 0)
		_ = os.Chmod(supportLastFile, 0600)
	}
	return nil
}

func readSupportLastEnded() *SupportEnded {
	b, err := os.ReadFile(supportLastFile)
	if err != nil {
		return nil
	}
	var ev SupportEnded
	if err := json.Unmarshal(b, &ev); err != nil || ev.ID == "" {
		return nil
	}
	return &ev
}

func supportAuthorizedKeyLine(publicKey string, expires time.Time) string {
	options := fmt.Sprintf(`no-port-forwarding,no-agent-forwarding,no-X11-forwarding,no-user-rc,expiry-time="%s"`,
		expires.UTC().Format("20060102150405Z"))
	return options + " " + strings.TrimSpace(publicKey) + " " + supportUserName
}

func supportHostKeyInfo() (string, string, string) {
	for _, p := range supportHostKeyFiles {
		b, err := os.ReadFile(p)
		if err != nil {
			continue
		}
		fields := strings.Fields(string(b))
		if len(fields) < 2 {
			continue
		}
		blob, err := decodeBase64Flexible(fields[1])
		if err != nil {
			continue
		}
		sum := sha256.Sum256(blob)
		return fields[0], "SHA256:" + base64.RawStdEncoding.EncodeToString(sum[:]), fields[0] + " " + fields[1]
	}
	return "", "", ""
}

func decodeBase64Flexible(s string) ([]byte, error) {
	if b, err := base64.StdEncoding.DecodeString(s); err == nil {
		return b, nil
	}
	return base64.RawStdEncoding.DecodeString(s)
}

func collectSupportConnections() []SupportConnection {
	out, err := supportRun(8*time.Second, "loginctl", "list-sessions", "--no-legend", "--no-pager", "--full")
	if err != nil {
		return []SupportConnection{}
	}
	var ids []string
	for _, line := range strings.Split(out, "\n") {
		fields := strings.Fields(line)
		if len(fields) >= 3 && fields[2] == supportUserName && isDigits(fields[0]) {
			ids = append(ids, fields[0])
		}
	}
	conns := make([]SupportConnection, 0, len(ids))
	for _, id := range ids {
		so, err := supportRun(8*time.Second, "loginctl", "show-session", id, "--no-pager",
			"-p", "Id", "-p", "Name", "-p", "RemoteHost", "-p", "Service", "-p", "State", "-p", "TTY", "-p", "Timestamp")
		if err != nil {
			continue
		}
		props := map[string]string{}
		for _, line := range strings.Split(so, "\n") {
			if k, v, ok := strings.Cut(strings.TrimSpace(line), "="); ok {
				props[k] = v
			}
		}
		if props["Name"] != "" && props["Name"] != supportUserName {
			continue
		}
		state := props["State"]
		if state == "closing" {
			continue
		}
		remote := strings.TrimSpace(props["RemoteHost"])
		if remote == "-" {
			remote = ""
		}
		conns = append(conns, SupportConnection{
			Session:    id,
			RemoteHost: remote,
			LoginAt:    parseLoginctlTimestamp(props["Timestamp"]),
			State:      state,
			TTY:        props["TTY"],
			Service:    props["Service"],
		})
	}
	sort.Slice(conns, func(i, j int) bool { return conns[i].Session < conns[j].Session })
	return conns
}

func isDigits(s string) bool {
	if s == "" {
		return false
	}
	for _, r := range s {
		if r < '0' || r > '9' {
			return false
		}
	}
	return true
}

func parseLoginctlTimestamp(ts string) string {
	ts = strings.TrimSpace(ts)
	if ts == "" || ts == "-" {
		return ""
	}
	out, err := supportRun(5*time.Second, "date", "-d", ts, "+%Y-%m-%dT%H:%M:%S%z")
	if err == nil {
		if t, perr := time.Parse("2006-01-02T15:04:05-0700", strings.TrimSpace(out)); perr == nil {
			return t.UTC().Format(time.RFC3339)
		}
	}
	return ts
}

func randomSupportID() string {
	var b [16]byte
	if _, err := rand.Read(b[:]); err != nil {
		return strconv.FormatInt(supportNow().UnixNano(), 16)
	}
	return fmt.Sprintf("%x", b[:])
}

func wireString(buf *bytes.Buffer, b []byte) {
	var l [4]byte
	binary.BigEndian.PutUint32(l[:], uint32(len(b)))
	buf.Write(l[:])
	buf.Write(b)
}

func wireUint32(buf *bytes.Buffer, v uint32) {
	var l [4]byte
	binary.BigEndian.PutUint32(l[:], v)
	buf.Write(l[:])
}

// generateSupportKeypair egy egyszeri Ed25519 kulcspárt készít OpenSSH
// privátkulcs-formátumban és authorized_keys sorhoz való nyilvános kulccsal.
func generateSupportKeypair() (privateKeyPEM string, publicKey string, err error) {
	pub, priv, err := ed25519.GenerateKey(rand.Reader)
	if err != nil {
		return "", "", err
	}

	var pubBlob bytes.Buffer
	wireString(&pubBlob, []byte("ssh-ed25519"))
	wireString(&pubBlob, pub)

	var check [4]byte
	if _, err := rand.Read(check[:]); err != nil {
		return "", "", err
	}
	var privSection bytes.Buffer
	wireUint32(&privSection, binary.BigEndian.Uint32(check[:]))
	wireUint32(&privSection, binary.BigEndian.Uint32(check[:]))
	wireString(&privSection, []byte("ssh-ed25519"))
	wireString(&privSection, pub)
	wireString(&privSection, priv)
	wireString(&privSection, []byte(supportUserName))
	for i := byte(1); privSection.Len()%8 != 0; i++ {
		privSection.WriteByte(i)
	}

	var outer bytes.Buffer
	outer.WriteString("openssh-key-v1\x00")
	wireString(&outer, []byte("none"))
	wireString(&outer, []byte("none"))
	wireString(&outer, nil)
	wireUint32(&outer, 1)
	wireString(&outer, pubBlob.Bytes())
	wireString(&outer, privSection.Bytes())

	pemBytes := pem.EncodeToMemory(&pem.Block{Type: "OPENSSH PRIVATE KEY", Bytes: outer.Bytes()})
	publicKey = "ssh-ed25519 " + base64.StdEncoding.EncodeToString(pubBlob.Bytes())
	return string(pemBytes), publicKey, nil
}

func (a *Agent) handleSupportStatus(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodGet {
		writeJSONError(w, http.StatusMethodNotAllowed, "method not allowed")
		return
	}
	writeJSON(w, http.StatusOK, a.supportManager().status())
}

func (a *Agent) handleSupportStart(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		writeJSONError(w, http.StatusMethodNotAllowed, "method not allowed")
		return
	}
	var req struct {
		Mode          string `json:"mode"`
		DurationHours int    `json:"duration_hours"`
	}
	if err := json.NewDecoder(io.LimitReader(r.Body, 1<<16)).Decode(&req); err != nil {
		writeJSONError(w, http.StatusBadRequest, "hibás kérés")
		return
	}
	res, err := a.supportManager().start(req.Mode, req.DurationHours)
	if err != nil {
		switch {
		case errors.Is(err, errSupportAlreadyActive):
			writeJSONError(w, http.StatusConflict, "%s", err.Error())
		case errors.Is(err, errSupportInvalidMode), errors.Is(err, errSupportInvalidDuration):
			writeJSONError(w, http.StatusBadRequest, "%s", err.Error())
		default:
			writeJSONError(w, http.StatusInternalServerError, "%s", err.Error())
		}
		return
	}
	writeJSON(w, http.StatusOK, res)
}

func (a *Agent) handleSupportStop(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		writeJSONError(w, http.StatusMethodNotAllowed, "method not allowed")
		return
	}
	res, err := a.supportManager().stop()
	if err != nil {
		writeJSONError(w, http.StatusInternalServerError, "a támogatási hozzáférés megszakítása sikertelen: %s", err.Error())
		return
	}
	writeJSON(w, http.StatusOK, res)
}
