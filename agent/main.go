// DokyPanel Agent
//
// A privileged helper of the DokyPanel control panel. It exposes a small,
// strictly whitelisted JSON API on a local Unix socket. Only the panel
// system user (group "dokypanel") can reach the socket and every request
// must carry the shared token.
package main

import (
	"bytes"
	"context"
	"errors"
	"flag"
	"fmt"
	"log"
	"net"
	"net/http"
	"os"
	"os/exec"
	"os/signal"
	"strings"
	"sync"
	"syscall"
	"time"
)

const Version = "0.1.0"

type Config struct {
	SocketPath string
	TokenPath  string
	SocketMode os.FileMode
	SocketGID  int
}

type Agent struct {
	cfg    Config
	token  string
	svcs   []ServiceDef
	cache  *VersionCache
	jobs   *JobRunner
	logger *log.Logger

	cpuMu        sync.Mutex
	cpuPrevIdle  uint64
	cpuPrevTotal uint64
	cpuValue     float64

	statusMu      sync.Mutex
	statusCache   SystemStatus
	statusExpires time.Time

	servicesMu      sync.Mutex
	servicesCache   []ServiceState
	servicesExpires time.Time

	appInfoMu      sync.Mutex
	appInfoCache   AppInfo
	appInfoStamp   appVersionStamp
	appInfoExpires time.Time

	checkMu      sync.Mutex
	checkCache   map[string]any
	checkExpires time.Time

	maintMu      sync.Mutex
	maintCache   map[string]any
	maintExpires time.Time

	reloadMu       sync.Mutex
	reloadTimer    *time.Timer
	pendingReloads map[string]bool

	supportOnce sync.Once
	supportMgr  *supportManager
}

func main() {
	var cfg Config
	var backupOnly bool
	var maintenanceOnly bool
	flag.StringVar(&cfg.SocketPath, "socket", "/run/dokypanel/agent.sock", "path of the Unix socket to listen on")
	flag.StringVar(&cfg.TokenPath, "token-file", "/etc/dokypanel/agent.token", "file containing the shared API token")
	flag.BoolVar(&backupOnly, "backup", false, "run a full backup and exit (used by the systemd backup timer)")
	flag.BoolVar(&maintenanceOnly, "maintenance", false, "run automatic maintenance (backup, updates, phpMyAdmin, health check, e-mail) and exit (used by the maintenance timer)")
	flag.Parse()

	logger := log.New(os.Stdout, "dokypanel-agent ", log.LstdFlags|log.LUTC)

	if backupOnly {
		m, err := runBackup()
		if err != nil {
			logger.Fatalf("backup failed: %v", err)
		}
		logger.Printf("backup finished: %s (%d bytes)", m.ID, m.SizeBytes)
		return
	}
	if maintenanceOnly {
		runMaintenanceCLI(logger)
		return
	}

	if n := upgradeStarterPages(sitesBase); n > 0 {
		logger.Printf("starter pages upgraded: %d", n)
	}

	token, err := loadToken(cfg.TokenPath)
	if err != nil {
		logger.Fatalf("cannot load token: %v", err)
	}

	a := &Agent{
		cfg:    cfg,
		token:  token,
		svcs:   managedServices(),
		cache:  newVersionCache(),
		jobs:   newJobRunner(),
		logger: logger,
	}
	if gid, err := lookupGroupGID("dokypanel"); err == nil {
		a.cfg.SocketGID = gid
	}
	a.cfg.SocketMode = 0660

	if err := a.serve(); err != nil {
		logger.Fatalf("server error: %v", err)
	}
}

func loadToken(path string) (string, error) {
	b, err := os.ReadFile(path)
	if err != nil {
		return "", err
	}
	t := strings.TrimSpace(string(b))
	if len(t) < 32 {
		return "", errors.New("token in " + path + " is too short")
	}
	return t, nil
}

func (a *Agent) serve() error {
	// Agent-újraindítás után nem maradhat nyitva támogatási hozzáférés.
	a.supportManager().startupCleanup()

	if err := os.MkdirAll(dirOf(a.cfg.SocketPath), 0750); err != nil {
		return err
	}
	_ = os.Remove(a.cfg.SocketPath)
	ln, err := net.Listen("unix", a.cfg.SocketPath)
	if err != nil {
		return err
	}
	if err := os.Chmod(a.cfg.SocketPath, a.cfg.SocketMode); err == nil && a.cfg.SocketGID > 0 {
		_ = os.Chown(a.cfg.SocketPath, 0, a.cfg.SocketGID)
	}

	mux := http.NewServeMux()
	a.routes(mux)
	go a.cpuSampler()
	go a.warmVersionCaches()
	go a.updatePoller()
	go a.migrateSiteIsolation()

	srv := &http.Server{
		Handler:           a.authMiddleware(mux),
		ReadHeaderTimeout: 10 * time.Second,
		ReadTimeout:       30 * time.Second,
		WriteTimeout:      180 * time.Second,
		IdleTimeout:       60 * time.Second,
	}

	go func() {
		sig := make(chan os.Signal, 1)
		signal.Notify(sig, syscall.SIGINT, syscall.SIGTERM)
		<-sig
		ctx, cancel := context.WithTimeout(context.Background(), 10*time.Second)
		defer cancel()
		_ = srv.Shutdown(ctx)
	}()

	a.logger.Printf("listening on %s (version %s)", a.cfg.SocketPath, Version)
	err = srv.Serve(ln)
	if errors.Is(err, http.ErrServerClosed) {
		return nil
	}
	return err
}

func (a *Agent) authMiddleware(next http.Handler) http.Handler {
	return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		// Constant time comparison to avoid token timing leaks.
		got := strings.TrimSpace(strings.TrimPrefix(r.Header.Get("Authorization"), "Bearer "))
		if len(got) != len(a.token) || !constantTimeEqual(got, a.token) {
			writeJSON(w, http.StatusUnauthorized, map[string]any{"error": "unauthorized"})
			return
		}
		r.Body = http.MaxBytesReader(w, r.Body, 2<<20)
		next.ServeHTTP(w, r)
	})
}

func constantTimeEqual(a, b string) bool {
	if len(a) != len(b) {
		return false
	}
	var v byte
	for i := 0; i < len(a); i++ {
		v |= a[i] ^ b[i]
	}
	return v == 0
}

func dirOf(p string) string {
	i := strings.LastIndex(p, "/")
	if i <= 0 {
		return "/"
	}
	return p[:i]
}

type limitedBuffer struct {
	buf bytes.Buffer
	max int
}

func (b *limitedBuffer) Write(p []byte) (int, error) {
	if b.buf.Len() < b.max {
		remaining := b.max - b.buf.Len()
		if len(p) > remaining {
			_, _ = b.buf.Write(p[:remaining])
		} else {
			_, _ = b.buf.Write(p)
		}
	}
	// Mindig jelezzük a teljes írást, különben a gyermekfolyamat blokkolna.
	return len(p), nil
}

func (b *limitedBuffer) String() string {
	return b.buf.String()
}

func newManagedCmd(ctx context.Context, name string, args ...string) *exec.Cmd {
	cmd := exec.CommandContext(ctx, name, args...)
	cmd.Env = append(os.Environ(), "LC_ALL=C", "DEBIAN_FRONTEND=noninteractive")
	cmd.SysProcAttr = &syscall.SysProcAttr{Setpgid: true}
	cmd.Cancel = func() error {
		if cmd.Process == nil {
			return nil
		}
		return syscall.Kill(-cmd.Process.Pid, syscall.SIGKILL)
	}
	cmd.WaitDelay = 2 * time.Second
	return cmd
}

// runCmd executes a command with a timeout and returns combined output.
func runCmd(timeout time.Duration, name string, args ...string) (string, error) {
	ctx, cancel := context.WithTimeout(context.Background(), timeout)
	defer cancel()
	cmd := newManagedCmd(ctx, name, args...)
	out, err := cmd.CombinedOutput()
	return strings.TrimSpace(string(out)), err
}

// runCmdLimited caps memory used by the output while the command is running.
func runCmdLimited(timeout time.Duration, maxBytes int, name string, args ...string) (string, error) {
	ctx, cancel := context.WithTimeout(context.Background(), timeout)
	defer cancel()
	cmd := newManagedCmd(ctx, name, args...)
	out := &limitedBuffer{max: maxBytes}
	cmd.Stdout = out
	cmd.Stderr = out
	err := cmd.Run()
	return strings.TrimSpace(out.String()), err
}

func writeJSON(w http.ResponseWriter, status int, v any) {
	w.Header().Set("Content-Type", "application/json; charset=utf-8")
	w.Header().Set("Cache-Control", "no-store")
	w.WriteHeader(status)
	enc := jsonEncoder(w)
	if err := enc.Encode(v); err != nil {
		fmt.Fprintf(w, `{"error":"encode failed"}`)
	}
}
