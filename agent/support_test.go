package main

import (
	"crypto/sha256"
	"encoding/base64"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"log"
	"net/http"
	"net/http/httptest"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"testing"
	"time"
)

type supportTestEnv struct {
	t            *testing.T
	base         string
	userExists   bool
	cmds         [][]string
	listSessions string
	showSessions map[string]string
	dateOut      string
	now          time.Time
	hostKeyType  string
	hostKeyFP    string
	scheduled    []time.Duration
	failVisudo   bool
	failACL      bool
	failKill     bool
	terminateErr bool
}

func newSupportTestEnv(t *testing.T) *supportTestEnv {
	t.Helper()
	base := t.TempDir()
	env := &supportTestEnv{
		t:            t,
		base:         base,
		showSessions: map[string]string{},
		now:          time.Date(2026, 12, 28, 10, 0, 0, 0, time.UTC),
	}

	oldHome, oldAuth, oldSudoers := supportHome, supportAuthorizedKeysFile, supportSudoersFile
	oldState, oldLast := supportStateFile, supportLastFile
	oldLogPaths, oldTraversePaths, oldHostKeys := supportLogPaths, supportTraversePaths, supportHostKeyFiles
	oldRun, oldLookup, oldGroup := supportRun, supportUserLookup, supportGroupExists
	oldNow, oldHostname, oldPort, oldSchedule := supportNow, supportHostname, supportSSHPort, supportScheduleExpiry
	oldVerify := supportVerifyProcesses
	t.Cleanup(func() {
		supportHome, supportAuthorizedKeysFile, supportSudoersFile = oldHome, oldAuth, oldSudoers
		supportStateFile, supportLastFile = oldState, oldLast
		supportLogPaths, supportTraversePaths, supportHostKeyFiles = oldLogPaths, oldTraversePaths, oldHostKeys
		supportRun, supportUserLookup, supportGroupExists = oldRun, oldLookup, oldGroup
		supportNow, supportHostname, supportSSHPort, supportScheduleExpiry = oldNow, oldHostname, oldPort, oldSchedule
		supportVerifyProcesses = oldVerify
	})
	supportVerifyProcesses = func() bool { return false }

	supportHome = filepath.Join(base, "home")
	supportAuthorizedKeysFile = filepath.Join(supportHome, ".ssh", "authorized_keys")
	supportSudoersFile = filepath.Join(base, "sudoers.d", "dokypanel-support")
	supportStateFile = filepath.Join(base, "state", "support-session.json")
	supportLastFile = filepath.Join(base, "state", "support-last.json")

	logDir := filepath.Join(base, "var", "log", "dokypanel")
	traverseRoot := filepath.Join(base, "opt", "dokypanel")
	panelLogs := filepath.Join(traverseRoot, "panel", "storage", "logs")
	for _, d := range []string{logDir, panelLogs} {
		if err := os.MkdirAll(d, 0755); err != nil {
			t.Fatal(err)
		}
	}
	supportLogPaths = []string{logDir}
	supportTraversePaths = []string{traverseRoot}

	keyBlob := []byte("dokypanel-test-host-key")
	env.hostKeyType = "ssh-ed25519"
	env.hostKeyFP = "SHA256:" + base64.RawStdEncoding.EncodeToString(sha256Sum(keyBlob))
	hostKey := filepath.Join(base, "ssh_host_ed25519_key.pub")
	if err := os.WriteFile(hostKey, []byte("ssh-ed25519 "+base64.StdEncoding.EncodeToString(keyBlob)+" root@server\n"), 0644); err != nil {
		t.Fatal(err)
	}
	supportHostKeyFiles = []string{hostKey}

	supportUserLookup = func() (int, int, bool) {
		if env.userExists {
			return 1001, 1001, true
		}
		return 0, 0, false
	}
	supportGroupExists = func(name string) bool { return name == "adm" || name == "systemd-journal" }
	supportNow = func() time.Time { return env.now }
	supportHostname = func() (string, error) { return "server.example.com", nil }
	supportSSHPort = func() int { return 2222 }
	supportScheduleExpiry = func(d time.Duration, f func()) *time.Timer {
		env.scheduled = append(env.scheduled, d)
		return nil
	}
	supportRun = func(timeout time.Duration, name string, args ...string) (string, error) {
		cmd := append([]string{name}, args...)
		env.cmds = append(env.cmds, cmd)
		switch name {
		case "useradd":
			env.userExists = true
			return "", nil
		case "usermod":
			return "", nil
		case "setfacl":
			if env.failACL {
				return "setfacl: Operation not permitted", errors.New("exit 1")
			}
			return "", nil
		case "find":
			return "", nil
		case "visudo":
			if env.failVisudo {
				return "syntax error", errors.New("exit 1")
			}
			return "", nil
		case "loginctl":
			if len(args) == 0 {
				return "", nil
			}
			switch args[0] {
			case "list-sessions":
				return env.listSessions, nil
			case "show-session":
				if len(args) >= 2 {
					return env.showSessions[args[1]], nil
				}
			}
			if strings.Contains(strings.Join(args, " "), "kill-session") {
				if env.failKill {
					return "kill failed", errors.New("exit 1")
				}
				env.listSessions = ""
				return "", nil
			}
			if args[0] == "terminate-user" {
				if env.failKill {
					return "terminate failed", errors.New("exit 1")
				}
				if env.terminateErr {
					return "Could not terminate user: User ID 993 is not logged in or lingering", errors.New("exit 1")
				}
				env.listSessions = ""
				return "", nil
			}
			return "", nil
		case "pkill":
			if env.failKill {
				return "pkill failed", errors.New("exit 1")
			}
			env.listSessions = ""
			return "", nil
		case "date":
			if env.dateOut == "" {
				return "", errors.New("no date stub")
			}
			return env.dateOut, nil
		default:
			return "", fmt.Errorf("unexpected command: %s %v", name, args)
		}
	}
	return env
}

func sha256Sum(b []byte) []byte {
	sum := sha256.Sum256(b)
	return sum[:]
}

func (e *supportTestEnv) ran(name string, substrings ...string) bool {
	for _, cmd := range e.cmds {
		if len(cmd) == 0 || cmd[0] != name {
			continue
		}
		joined := strings.Join(cmd, " ")
		ok := true
		for _, s := range substrings {
			if !strings.Contains(joined, s) {
				ok = false
				break
			}
		}
		if ok {
			return true
		}
	}
	return false
}

func (e *supportTestEnv) allCommandsContainAny(needles ...string) bool {
	for _, cmd := range e.cmds {
		joined := strings.Join(cmd, " ")
		for _, n := range needles {
			if strings.Contains(joined, n) {
				return true
			}
		}
	}
	return false
}

func (e *supportTestEnv) manager() *supportManager {
	return newSupportManager(log.New(io.Discard, "", 0))
}

func TestSupportDiagnosticsLogPathsIncludeRspamd(t *testing.T) {
	found := false
	for _, p := range supportLogPaths {
		if p == "/var/log/rspamd" {
			found = true
			break
		}
	}
	if !found {
		t.Fatalf("supportLogPaths must include /var/log/rspamd so diagnostics can read the Rspamd log: %v", supportLogPaths)
	}
}

func TestSupportKeypairProducesValidOpenSSHKey(t *testing.T) {
	priv, pub, err := generateSupportKeypair()
	if err != nil {
		t.Fatalf("generateSupportKeypair: %v", err)
	}
	if !strings.HasPrefix(priv, "-----BEGIN OPENSSH PRIVATE KEY-----\n") ||
		!strings.HasSuffix(priv, "-----END OPENSSH PRIVATE KEY-----\n") {
		t.Fatalf("unexpected private key PEM:\n%s", priv)
	}
	if !strings.HasPrefix(pub, "ssh-ed25519 ") {
		t.Fatalf("unexpected public key: %q", pub)
	}
	if sshKeygen, err := exec.LookPath("ssh-keygen"); err == nil {
		p := filepath.Join(t.TempDir(), "id_ed25519")
		if err := os.WriteFile(p, []byte(priv), 0600); err != nil {
			t.Fatal(err)
		}
		out, err := exec.Command(sshKeygen, "-y", "-f", p).CombinedOutput()
		if err != nil {
			t.Fatalf("ssh-keygen rejected generated key: %v\n%s", err, out)
		}
		gotFields := strings.Fields(string(out))
		if len(gotFields) < 2 || gotFields[0]+" "+gotFields[1] != pub {
			t.Fatalf("ssh-keygen public key = %q, want %q", strings.TrimSpace(string(out)), pub)
		}
	}

	expires := time.Date(2026, 12, 28, 16, 30, 45, 0, time.UTC)
	line := supportAuthorizedKeyLine(pub, expires)
	for _, want := range []string{
		"no-port-forwarding", "no-agent-forwarding", "no-X11-forwarding", "no-user-rc",
		`expiry-time="20261228163045Z"`, " " + pub + " dokypanel-support",
	} {
		if !strings.Contains(line, want) {
			t.Errorf("authorized_keys line missing %q: %s", want, line)
		}
	}
	for _, forbidden := range []string{"restrict", "no-pty", "no-exec"} {
		if strings.Contains(line, forbidden) {
			t.Errorf("authorized_keys line must keep interactive SSH usable (found %q): %s", forbidden, line)
		}
	}
}

func TestSupportStartRejectsInvalidParametersAndAlreadyActive(t *testing.T) {
	env := newSupportTestEnv(t)
	m := env.manager()

	if _, err := m.start("root", 1); !errors.Is(err, errSupportInvalidMode) {
		t.Fatalf("invalid mode error = %v", err)
	}
	for _, hours := range []int{0, 3, 6, 24, -1} {
		if _, err := m.start("diagnostics", hours); !errors.Is(err, errSupportInvalidDuration) {
			t.Fatalf("hours=%d error = %v", hours, err)
		}
	}
	if len(env.cmds) != 0 || env.userExists {
		t.Fatalf("invalid requests must not touch the system: %v", env.cmds)
	}

	res, err := m.start("diagnostics", 1)
	if err != nil {
		t.Fatalf("start: %v", err)
	}
	if res.Support.ID == "" || !res.Support.Active {
		t.Fatalf("unexpected start status: %#v", res.Support)
	}
	if _, err := m.start("fix", 2); !errors.Is(err, errSupportAlreadyActive) {
		t.Fatalf("second start error = %v", err)
	}
	if len(env.scheduled) != 1 || env.scheduled[0] != time.Hour {
		t.Fatalf("expiry timer schedule = %v", env.scheduled)
	}
}

func TestSupportDiagnosticsStartUsesGroupsAndReadOnlyACLs(t *testing.T) {
	env := newSupportTestEnv(t)
	m := env.manager()

	res, err := m.start("diagnostics", 2)
	if err != nil {
		t.Fatalf("start diagnostics: %v", err)
	}
	if !res.OK || !res.Support.Active || res.Support.Mode != "diagnostics" {
		t.Fatalf("unexpected result: %#v", res)
	}
	if res.Support.RemainingSeconds != 7200 {
		t.Fatalf("remaining = %d, want 7200", res.Support.RemainingSeconds)
	}
	if res.Support.User != "dokypanel-support" || res.Support.SSHPort != 2222 || res.Support.Hostname != "server.example.com" {
		t.Fatalf("unexpected connection details: %#v", res.Support)
	}
	if res.Support.HostKeyFingerprint != env.hostKeyFP || res.Support.HostKeyType != env.hostKeyType {
		t.Fatalf("host key = %q/%q, want %q/%q", res.Support.HostKeyType, res.Support.HostKeyFingerprint, env.hostKeyType, env.hostKeyFP)
	}
	if res.Support.HostKeyPublic == "" || res.Connection.HostKeyPublic != res.Support.HostKeyPublic {
		t.Fatalf("public host key missing from status/connection: %#v", res.Support.HostKeyPublic)
	}
	if !strings.Contains(res.PrivateKey, "BEGIN OPENSSH PRIVATE KEY") {
		t.Fatalf("private key missing from start response")
	}
	if res.Connection.Port != 2222 || !strings.Contains(res.Connection.Command, "dokypanel-support@server.example.com") ||
		!strings.Contains(res.Connection.Command, "-p 2222") || !strings.Contains(res.Connection.Command, "IdentitiesOnly=yes") {
		t.Fatalf("unexpected connection info: %#v", res.Connection)
	}

	if !env.ran("useradd", "--system", "--user-group", "--no-create-home", "--home-dir", supportHome, "--shell", "/usr/sbin/nologin", "dokypanel-support") {
		t.Errorf("missing useradd command: %v", env.cmds)
	}
	if !env.ran("usermod", "--home", supportHome, "--shell", "/bin/bash", "dokypanel-support") {
		t.Errorf("missing shell enable command: %v", env.cmds)
	}
	if !env.ran("usermod", "--groups", "adm,systemd-journal", "dokypanel-support") {
		t.Errorf("missing diagnostics group assignment: %v", env.cmds)
	}
	if !env.ran("setfacl", "-R", "-P", "-m", "u:dokypanel-support:rX", "--", supportLogPaths[0]) {
		t.Errorf("missing recursive read ACL: %v", env.cmds)
	}
	if !env.ran("find", supportLogPaths[0], "-type", "d", "-exec", "setfacl", "-m", "d:u:dokypanel-support:rX", "{}", "+") {
		t.Errorf("missing default log ACL for new files: %v", env.cmds)
	}
	if !env.ran("setfacl", "-m", "u:dokypanel-support:--x", "--", supportTraversePaths[0]) {
		t.Errorf("missing traverse-only parent ACL: %v", env.cmds)
	}
	if env.ran("visudo") {
		t.Errorf("diagnostics mode must not write sudoers: %v", env.cmds)
	}
	if _, err := os.Stat(supportSudoersFile); !errors.Is(err, os.ErrNotExist) {
		t.Fatalf("sudoers file must not exist in diagnostics mode: %v", err)
	}

	keyBytes, err := os.ReadFile(supportAuthorizedKeysFile)
	if err != nil {
		t.Fatalf("authorized_keys missing: %v", err)
	}
	expectedExpiry := env.now.Add(2 * time.Hour).Format("20060102150405Z")
	if !strings.Contains(string(keyBytes), `expiry-time="`+expectedExpiry+`"`) {
		t.Fatalf("authorized_keys expiry missing %q: %s", expectedExpiry, keyBytes)
	}
	if strings.Contains(string(keyBytes), "PRIVATE KEY") {
		t.Fatal("private key leaked into authorized_keys")
	}
	if strings.Contains(string(keyBytes), "restrict") || strings.Contains(string(keyBytes), "no-pty") {
		t.Fatalf("authorized_keys must allow interactive terminal: %s", keyBytes)
	}
	if fi, err := os.Stat(supportAuthorizedKeysFile); err != nil || fi.Mode().Perm() != 0644 {
		t.Fatalf("authorized_keys mode = %v, err=%v", fi.Mode().Perm(), err)
	}

	stateBytes, err := os.ReadFile(supportStateFile)
	if err != nil {
		t.Fatalf("state file missing: %v", err)
	}
	if strings.Contains(string(stateBytes), "PRIVATE KEY") {
		t.Fatal("private key leaked into state file")
	}
	if fi, err := os.Stat(supportStateFile); err != nil || fi.Mode().Perm() != 0600 {
		t.Fatalf("state file mode = %v, err=%v", fi.Mode().Perm(), err)
	}
	var st supportSession
	if err := json.Unmarshal(stateBytes, &st); err != nil || st.Mode != "diagnostics" || st.ID != res.Support.ID {
		t.Fatalf("unexpected state file: %s (%v)", stateBytes, err)
	}

	if env.allCommandsContainAny("/root/.ssh", "sshd_config", "authorized_keys2") {
		t.Fatalf("support access must not touch root SSH files or sshd_config: %v", env.cmds)
	}
}

func TestSupportFixStartWritesValidatedSudoersAndNoLogACL(t *testing.T) {
	env := newSupportTestEnv(t)
	m := env.manager()

	res, err := m.start("fix", 12)
	if err != nil {
		t.Fatalf("start fix: %v", err)
	}
	if !res.Support.Active || res.Support.Mode != "fix" || res.Support.RemainingSeconds != 12*3600 {
		t.Fatalf("unexpected status: %#v", res.Support)
	}
	if env.scheduled[0] != 12*time.Hour {
		t.Fatalf("timer = %v", env.scheduled)
	}
	if !env.ran("usermod", "--groups", "dokypanel-support") {
		t.Errorf("fix mode must clear supplementary groups: %v", env.cmds)
	}
	if !env.ran("visudo", "-cf") {
		t.Errorf("missing visudo validation: %v", env.cmds)
	}
	sudoers, err := os.ReadFile(supportSudoersFile)
	if err != nil {
		t.Fatalf("sudoers file missing: %v", err)
	}
	if !strings.Contains(string(sudoers), "dokypanel-support ALL=(ALL:ALL) NOPASSWD: ALL") {
		t.Fatalf("unexpected sudoers content: %s", sudoers)
	}
	if fi, err := os.Stat(supportSudoersFile); err != nil || fi.Mode().Perm() != 0440 {
		t.Fatalf("sudoers mode = %v, err=%v", fi.Mode().Perm(), err)
	}
	if env.ran("setfacl") {
		t.Errorf("fix mode should rely on sudo, not extra ACL commands: %v", env.cmds)
	}
	stateBytes, _ := os.ReadFile(supportStateFile)
	if strings.Contains(string(stateBytes), "PRIVATE KEY") {
		t.Fatal("private key leaked into state file")
	}
}

func TestSupportStatusReportsConnectionsAndAutoExpires(t *testing.T) {
	env := newSupportTestEnv(t)
	m := env.manager()

	start, err := m.start("diagnostics", 2)
	if err != nil {
		t.Fatalf("start: %v", err)
	}
	id := start.Support.ID

	env.listSessions = "SESSION UID USER SEAT LEADER CLASS TTY IDLE SINCE\n" +
		"341 1001 dokypanel-support - 1234 user pts/0 no -\n" +
		"342 0 root - 1 user - no -\n"
	env.showSessions["341"] = "Id=341\nName=dokypanel-support\nRemoteHost=203.0.113.24\nService=sshd\nState=active\nTTY=pts/0\nTimestamp=Tue 2026-12-22 20:49:10 CET\n"
	env.dateOut = "2026-12-22T20:49:10+0100"

	st := m.status()
	if !st.Active || !st.Connected || len(st.Connections) != 1 {
		t.Fatalf("expected one active connection: %#v", st)
	}
	conn := st.Connections[0]
	if conn.Session != "341" || conn.RemoteHost != "203.0.113.24" || conn.LoginAt != "2026-12-22T19:49:10Z" ||
		conn.State != "active" || conn.TTY != "pts/0" || conn.Service != "sshd" {
		t.Fatalf("unexpected connection: %#v", conn)
	}
	if st.RemainingSeconds != 7200 {
		t.Fatalf("remaining = %d, want 7200", st.RemainingSeconds)
	}

	// Lejárat után a status lekérdezés is azonnal takarít.
	env.now = env.now.Add(2*time.Hour + time.Second)
	st = m.status()
	if st.Active || st.Connected || len(st.Connections) != 0 {
		t.Fatalf("expired session must be inactive: %#v", st)
	}
	if st.LastEnded == nil || st.LastEnded.Reason != "expired" || st.LastEnded.ID != id || st.LastEnded.Mode != "diagnostics" {
		t.Fatalf("unexpected last_ended: %#v", st.LastEnded)
	}
	if _, err := os.Stat(supportAuthorizedKeysFile); !errors.Is(err, os.ErrNotExist) {
		t.Fatalf("authorized_keys must be removed after expiry: %v", err)
	}
	if _, err := os.Stat(supportStateFile); !errors.Is(err, os.ErrNotExist) {
		t.Fatalf("state file must be removed after expiry: %v", err)
	}
	if !env.ran("loginctl", "--signal=SIGKILL", "--kill-whom=all", "kill-session", "341") {
		t.Errorf("expiry must kill active support session: %v", env.cmds)
	}
	if !env.ran("pkill", "-KILL", "-u", "dokypanel-support") {
		t.Errorf("expiry must kill remaining support processes: %v", env.cmds)
	}
	if !env.ran("usermod", "--shell", "/usr/sbin/nologin", "dokypanel-support") {
		t.Errorf("expiry must disable the support shell: %v", env.cmds)
	}
	if !env.ran("usermod", "--groups", "dokypanel-support") {
		t.Errorf("expiry must clear supplementary groups: %v", env.cmds)
	}
	if !env.ran("setfacl", "-R", "-P", "-x", "u:dokypanel-support", "--", supportLogPaths[0]) {
		t.Errorf("expiry must remove log ACLs: %v", env.cmds)
	}
	if !env.ran("find", supportLogPaths[0], "-type", "d", "-exec", "setfacl", "-x", "d:u:dokypanel-support", "{}", "+") {
		t.Errorf("expiry must remove default log ACLs: %v", env.cmds)
	}
	if !env.ran("setfacl", "-x", "u:dokypanel-support", "--", supportTraversePaths[0]) {
		t.Errorf("expiry must remove traverse ACL: %v", env.cmds)
	}
	lastBytes, _ := os.ReadFile(supportLastFile)
	if strings.Contains(string(lastBytes), "PRIVATE KEY") {
		t.Fatal("private key leaked into last event")
	}
	if fi, _ := os.Stat(supportLastFile); fi == nil || fi.Mode().Perm() != 0600 {
		t.Fatalf("last event must be 0600, got %v", fi)
	}
}

func TestSupportStopIsImmediateAndIdempotent(t *testing.T) {
	env := newSupportTestEnv(t)
	m := env.manager()

	start, err := m.start("fix", 4)
	if err != nil {
		t.Fatalf("start: %v", err)
	}
	env.listSessions = "SESSION UID USER SEAT LEADER CLASS TTY IDLE SINCE\n341 1001 dokypanel-support - 1234 user pts/0 no -\n"
	env.showSessions["341"] = "Id=341\nName=dokypanel-support\nRemoteHost=203.0.113.24\nService=sshd\nState=active\nTTY=pts/0\nTimestamp=\n"

	res, err := m.stop()
	if err != nil {
		t.Fatalf("stop: %v", err)
	}
	if !res.Stopped || res.Support.Active || res.Ended == nil || res.Ended.Reason != "stopped" || res.Ended.ID != start.Support.ID {
		t.Fatalf("unexpected stop result: %#v", res)
	}
	for _, p := range []string{supportAuthorizedKeysFile, supportSudoersFile, supportStateFile} {
		if _, err := os.Stat(p); !errors.Is(err, os.ErrNotExist) {
			t.Errorf("%s still exists after stop: %v", p, err)
		}
	}
	if !env.ran("loginctl", "--signal=SIGKILL", "--kill-whom=all", "kill-session", "341") {
		t.Errorf("stop must kill active session: %v", env.cmds)
	}
	if !env.ran("usermod", "--shell", "/usr/sbin/nologin", "dokypanel-support") {
		t.Errorf("stop must disable support shell: %v", env.cmds)
	}
	if !env.ran("usermod", "--groups", "dokypanel-support") {
		t.Errorf("stop must clear support groups: %v", env.cmds)
	}

	res2, err := m.stop()
	if err != nil {
		t.Fatalf("second stop: %v", err)
	}
	if res2.Stopped || res2.Support.Active {
		t.Fatalf("second stop must be a no-op: %#v", res2)
	}
}

func TestSupportStartSkipsTerminateUserWhenNoSessionExists(t *testing.T) {
	env := newSupportTestEnv(t)
	env.userExists = true
	m := env.manager()

	if _, err := m.start("diagnostics", 1); err != nil {
		t.Fatalf("start without active session must succeed: %v", err)
	}
	if env.ran("loginctl", "terminate-user") {
		t.Fatalf("terminate-user must not run when there is no session: %v", env.cmds)
	}
}

func TestSupportStartIgnoresNotLoggedInFromTerminateUser(t *testing.T) {
	env := newSupportTestEnv(t)
	env.userExists = true
	env.terminateErr = true
	env.listSessions = "SESSION UID USER SEAT LEADER CLASS TTY IDLE SINCE\n341 1001 dokypanel-support - 1234 user pts/0 no -\n"
	env.showSessions["341"] = "Id=341\nName=dokypanel-support\nRemoteHost=203.0.113.24\nService=sshd\nState=active\nTTY=pts/0\nTimestamp=\n"
	m := env.manager()

	res, err := m.start("diagnostics", 1)
	if err != nil {
		t.Fatalf("start must ignore 'not logged in or lingering': %v", err)
	}
	if !res.OK || !res.Support.Active {
		t.Fatalf("unexpected start result: %#v", res)
	}
}

func TestSupportCleanupFailureKeepsSessionActiveForRetry(t *testing.T) {
	env := newSupportTestEnv(t)
	m := env.manager()

	start, err := m.start("fix", 1)
	if err != nil {
		t.Fatalf("start: %v", err)
	}
	env.listSessions = "SESSION UID USER SEAT LEADER CLASS TTY IDLE SINCE\n341 1001 dokypanel-support - 1234 user pts/0 no -\n"
	env.showSessions["341"] = "Id=341\nName=dokypanel-support\nRemoteHost=203.0.113.24\nService=sshd\nState=active\nTTY=pts/0\nTimestamp=\n"
	env.failKill = true

	if _, err := m.stop(); err == nil {
		t.Fatal("stop must fail while support processes cannot be terminated")
	}
	status := m.status()
	if !status.Active || status.CleanupError == "" {
		t.Fatalf("failed cleanup must keep the session visibly active: %#v", status)
	}
	if _, err := os.Stat(supportStateFile); err != nil {
		t.Fatalf("state file must remain for retry after failed cleanup: %v", err)
	}
	if len(env.scheduled) == 0 {
		t.Fatal("failed cleanup must schedule a retry")
	}

	env.failKill = false
	res, err := m.stop()
	if err != nil {
		t.Fatalf("retry stop: %v", err)
	}
	if !res.Stopped || res.Support.Active || res.Ended == nil || res.Ended.ID != start.Support.ID {
		t.Fatalf("unexpected stop result after retry: %#v", res)
	}
	if _, err := os.Stat(supportStateFile); !errors.Is(err, os.ErrNotExist) {
		t.Fatalf("state file must be removed after successful cleanup: %v", err)
	}
}

func TestSupportStartupCleanupClosesAnyLeftoverSession(t *testing.T) {
	env := newSupportTestEnv(t)
	env.userExists = true
	if err := os.MkdirAll(filepath.Dir(supportAuthorizedKeysFile), 0755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(supportAuthorizedKeysFile, []byte("key\n"), 0644); err != nil {
		t.Fatal(err)
	}
	if err := os.MkdirAll(filepath.Dir(supportSudoersFile), 0755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(supportSudoersFile, []byte("sudoers\n"), 0440); err != nil {
		t.Fatal(err)
	}
	st := &supportSession{
		ID: "leftover", Mode: "fix", StartedAt: env.now.Add(-10 * time.Minute), ExpiresAt: env.now.Add(time.Hour),
	}
	if err := writeSupportStateFile(st); err != nil {
		t.Fatal(err)
	}

	m := env.manager()
	m.startupCleanup()

	for _, p := range []string{supportAuthorizedKeysFile, supportSudoersFile, supportStateFile} {
		if _, err := os.Stat(p); !errors.Is(err, os.ErrNotExist) {
			t.Errorf("%s still exists after startup cleanup: %v", p, err)
		}
	}
	if !env.ran("usermod", "--shell", "/usr/sbin/nologin", "dokypanel-support") {
		t.Errorf("startup cleanup must disable shell: %v", env.cmds)
	}
	status := m.status()
	if status.Active || status.LastEnded == nil || status.LastEnded.Reason != "startup" || status.LastEnded.ID != "leftover" {
		t.Fatalf("unexpected status after startup cleanup: %#v", status)
	}

	// Ha nincs semmi maradvány, az indulás nem futtat rendszerparancsokat.
	env2 := newSupportTestEnv(t)
	env2.manager().startupCleanup()
	if len(env2.cmds) != 0 {
		t.Fatalf("clean startup must not run commands: %v", env2.cmds)
	}
}

func TestSupportStartupCleanupMarksPastExpiryAsExpired(t *testing.T) {
	env := newSupportTestEnv(t)
	env.userExists = true
	st := &supportSession{
		ID: "old", Mode: "diagnostics", StartedAt: env.now.Add(-3 * time.Hour), ExpiresAt: env.now.Add(-time.Hour),
	}
	if err := writeSupportStateFile(st); err != nil {
		t.Fatal(err)
	}
	m := env.manager()
	m.startupCleanup()
	status := m.status()
	if status.LastEnded == nil || status.LastEnded.Reason != "expired" {
		t.Fatalf("unexpected last_ended: %#v", status.LastEnded)
	}
}

func TestSupportStartRollsBackWhenSudoersValidationFails(t *testing.T) {
	env := newSupportTestEnv(t)
	env.failVisudo = true
	m := env.manager()

	if _, err := m.start("fix", 1); err == nil {
		t.Fatal("start must fail when visudo rejects the file")
	}
	for _, p := range []string{supportAuthorizedKeysFile, supportSudoersFile, supportStateFile} {
		if _, err := os.Stat(p); !errors.Is(err, os.ErrNotExist) {
			t.Errorf("%s must not remain after failed start: %v", p, err)
		}
	}
	if !env.ran("usermod", "--shell", "/usr/sbin/nologin", "dokypanel-support") {
		t.Errorf("failed start must disable the support shell again: %v", env.cmds)
	}
	if st := m.status(); st.Active {
		t.Fatalf("failed start must not leave an active status: %#v", st)
	}
}

func TestSupportHTTPHandlers(t *testing.T) {
	env := newSupportTestEnv(t)
	a := &Agent{logger: log.New(io.Discard, "", 0), supportMgr: env.manager()}

	do := func(method, path string, body string) *httptest.ResponseRecorder {
		req := httptest.NewRequest(method, path, strings.NewReader(body))
		rec := httptest.NewRecorder()
		switch path {
		case "/v1/support/status":
			a.handleSupportStatus(rec, req)
		case "/v1/support/start":
			a.handleSupportStart(rec, req)
		case "/v1/support/stop":
			a.handleSupportStop(rec, req)
		}
		return rec
	}

	if rec := do(http.MethodGet, "/v1/support/start", ""); rec.Code != http.StatusMethodNotAllowed {
		t.Fatalf("GET start = %d", rec.Code)
	}
	if rec := do(http.MethodPost, "/v1/support/start", "not-json"); rec.Code != http.StatusBadRequest {
		t.Fatalf("bad JSON = %d", rec.Code)
	}
	if rec := do(http.MethodPost, "/v1/support/start", `{"mode":"other","duration_hours":1}`); rec.Code != http.StatusBadRequest {
		t.Fatalf("invalid mode = %d", rec.Code)
	}
	if rec := do(http.MethodPost, "/v1/support/start", `{"mode":"diagnostics","duration_hours":3}`); rec.Code != http.StatusBadRequest {
		t.Fatalf("invalid duration = %d", rec.Code)
	}

	rec := do(http.MethodPost, "/v1/support/start", `{"mode":"diagnostics","duration_hours":1}`)
	if rec.Code != http.StatusOK {
		t.Fatalf("start = %d %s", rec.Code, rec.Body.String())
	}
	var started supportStartResult
	if err := json.Unmarshal(rec.Body.Bytes(), &started); err != nil {
		t.Fatal(err)
	}
	if started.PrivateKey == "" || !started.OK || !started.Support.Active {
		t.Fatalf("unexpected start response: %#v", started)
	}
	if rec := do(http.MethodPost, "/v1/support/start", `{"mode":"fix","duration_hours":1}`); rec.Code != http.StatusConflict {
		t.Fatalf("second start = %d, want 409", rec.Code)
	}

	rec = do(http.MethodGet, "/v1/support/status", "")
	if rec.Code != http.StatusOK {
		t.Fatalf("status = %d", rec.Code)
	}
	if strings.Contains(rec.Body.String(), "PRIVATE KEY") {
		t.Fatal("status response must never contain the private key")
	}
	var status SupportStatus
	if err := json.Unmarshal(rec.Body.Bytes(), &status); err != nil {
		t.Fatal(err)
	}
	if !status.Active || status.ID != started.Support.ID {
		t.Fatalf("unexpected status response: %#v", status)
	}

	rec = do(http.MethodPost, "/v1/support/stop", "")
	if rec.Code != http.StatusOK {
		t.Fatalf("stop = %d %s", rec.Code, rec.Body.String())
	}
	var stopped supportStopResult
	if err := json.Unmarshal(rec.Body.Bytes(), &stopped); err != nil {
		t.Fatal(err)
	}
	if !stopped.Stopped || stopped.Support.Active {
		t.Fatalf("unexpected stop response: %#v", stopped)
	}
	if strings.Contains(rec.Body.String(), "PRIVATE KEY") {
		t.Fatal("stop response must never contain the private key")
	}
}
