package main

import (
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"log"
	"mime"
	"net/http"
	"net/mail"
	"net/smtp"
	"os"
	"path/filepath"
	"regexp"
	"strings"
	"syscall"
	"time"
)

// Az automatikus karbantartás fájljai és a teszteléshez átirányítható függvények.
var (
	updatesConfFile           = "/etc/dokypanel/updates.conf"
	maintenanceDir            = "/var/lib/dokypanel"
	maintenanceLockPath       = "/run/dokypanel/maintenance.lock"
	maintenanceTimerFile      = "/etc/systemd/system/dokypanel-maintenance.timer"
	maintenanceTimerDropinDir = "/etc/systemd/system/dokypanel-maintenance.timer.d"
	maintenanceApplyTimer     = applyMaintenanceTimerDefault

	maintAptUpdate = func() (string, error) { return runCmd(180*time.Second, "apt-get", "update") }
	maintSimulate  = simulateUpgrades
	maintBackup    = func() (string, error) {
		m, err := runBackup()
		if err != nil {
			return "", err
		}
		return m.ID, nil
	}
	maintUpgrade   = runPackageUpdates
	maintPMAStatus = phpMyAdminStatus
	maintPMAUpdate = func() (map[string]any, error) { return runPmaUpdate(false, "") }
	maintRCStatus  = roundcubeStatus
	maintRCUpdate  = func() (map[string]any, error) { return runRoundcubeUpdate(false, "") }
	maintHealth    = collectHealth
	maintSendMail  = sendLocalMail
)

const maintenanceInfoCacheTTL = 10 * time.Second

var maintenanceTimerStatusFn = func() string {
	timer := "unknown"
	if out, _ := runCmd(5*time.Second, "systemctl", "is-active", "dokypanel-maintenance.timer"); strings.TrimSpace(out) != "" {
		timer = strings.TrimSpace(out)
	}
	return timer
}

// ---------- beállítások (/etc/dokypanel/updates.conf) ----------

type MaintenanceConfig struct {
	Enabled        bool   `json:"enabled"`
	Time           string `json:"time"`
	PhpMyAdminAuto bool   `json:"phpmyadmin_auto"`
	RoundcubeAuto  bool   `json:"roundcube_auto"`
	NotifyEmail    string `json:"notify_email"`
	NotifyMode     string `json:"notify_mode"` // changes | always
}

var maintTimeRe = regexp.MustCompile(`^([01][0-9]|2[0-3]):[0-5][0-9]$`)

func defaultMaintenanceConfig() MaintenanceConfig {
	return MaintenanceConfig{Enabled: true, Time: "03:30", PhpMyAdminAuto: true, RoundcubeAuto: true, NotifyMode: "changes"}
}

func validMaintenanceConfig(cfg MaintenanceConfig) error {
	if !maintTimeRe.MatchString(cfg.Time) {
		return errors.New("az időpont formátuma ÓÓ:PP legyen (pl. 03:30)")
	}
	if cfg.NotifyMode != "changes" && cfg.NotifyMode != "always" {
		return errors.New("az értesítési mód csak 'changes' vagy 'always' lehet")
	}
	if cfg.NotifyEmail != "" {
		addr, err := mail.ParseAddress(cfg.NotifyEmail)
		if err != nil || addr.Address != cfg.NotifyEmail || !strings.Contains(cfg.NotifyEmail, "@") {
			return errors.New("az értesítési e-mail cím érvénytelen")
		}
	}
	return nil
}

func loadMaintenanceConfig() MaintenanceConfig {
	cfg := defaultMaintenanceConfig()
	b, err := os.ReadFile(updatesConfFile)
	if err != nil {
		return cfg
	}
	for _, line := range strings.Split(string(b), "\n") {
		line = strings.TrimSpace(line)
		if line == "" || strings.HasPrefix(line, "#") {
			continue
		}
		k, v, ok := strings.Cut(line, "=")
		if !ok {
			continue
		}
		k, v = strings.TrimSpace(k), strings.TrimSpace(v)
		switch k {
		case "enabled":
			cfg.Enabled = v == "yes" || v == "true" || v == "1"
		case "time":
			cfg.Time = v
		case "phpmyadmin_auto":
			cfg.PhpMyAdminAuto = v == "yes" || v == "true" || v == "1"
		case "roundcube_auto":
			cfg.RoundcubeAuto = v == "yes" || v == "true" || v == "1"
		case "notify_email":
			cfg.NotifyEmail = v
		case "notify_mode":
			cfg.NotifyMode = v
		}
	}
	if !maintTimeRe.MatchString(cfg.Time) {
		cfg.Time = "03:30"
	}
	if cfg.NotifyMode != "changes" && cfg.NotifyMode != "always" {
		cfg.NotifyMode = "changes"
	}
	return cfg
}

func boolYes(b bool) string {
	if b {
		return "yes"
	}
	return "no"
}

func writeMaintenanceConfig(cfg MaintenanceConfig) error {
	if err := validMaintenanceConfig(cfg); err != nil {
		return err
	}
	content := fmt.Sprintf("# DokyPanel – automatikus karbantartás beállításai (a panel írja)\n"+
		"enabled=%s\ntime=%s\nphpmyadmin_auto=%s\nroundcube_auto=%s\nnotify_email=%s\nnotify_mode=%s\n",
		boolYes(cfg.Enabled), cfg.Time, boolYes(cfg.PhpMyAdminAuto), boolYes(cfg.RoundcubeAuto), cfg.NotifyEmail, cfg.NotifyMode)
	return atomicWrite(updatesConfFile, []byte(content), 0600)
}

func atomicWrite(path string, data []byte, mode os.FileMode) error {
	if err := os.MkdirAll(filepath.Dir(path), 0750); err != nil {
		return err
	}
	tmp := path + ".tmp"
	if err := os.WriteFile(tmp, data, mode); err != nil {
		return err
	}
	return os.Rename(tmp, path)
}

// maintenanceTimerDropin returns the systemd drop-in overriding the timer schedule.
func maintenanceTimerDropin(cfg MaintenanceConfig) string {
	return "[Timer]\nOnCalendar=\nOnCalendar=*-*-* " + cfg.Time + ":00\n"
}

// applyMaintenanceTimerDefault rewrites the timer schedule drop-in and restarts the timer.
func applyMaintenanceTimerDefault(cfg MaintenanceConfig) error {
	if _, err := os.Stat(maintenanceTimerFile); err != nil {
		// A timer nincs telepítve (pl. fejlesztői környezet) – nincs mit tenni.
		return nil
	}
	if err := atomicWrite(filepath.Join(maintenanceTimerDropinDir, "schedule.conf"), []byte(maintenanceTimerDropin(cfg)), 0644); err != nil {
		return err
	}
	if out, err := runCmd(30*time.Second, "systemctl", "daemon-reload"); err != nil {
		return fmt.Errorf("systemctl daemon-reload: %s", lastLines(out, 1))
	}
	if out, err := runCmd(30*time.Second, "systemctl", "restart", "dokypanel-maintenance.timer"); err != nil {
		return fmt.Errorf("a karbantartási timer újraindítása sikertelen: %s", lastLines(out, 1))
	}
	return nil
}

// ---------- közös zár (CLI karbantartás vs. agent feladatok) ----------

func acquireMaintenanceLock() (*os.File, error) {
	if err := os.MkdirAll(filepath.Dir(maintenanceLockPath), 0750); err != nil {
		return nil, err
	}
	f, err := os.OpenFile(maintenanceLockPath, os.O_CREATE|os.O_RDWR, 0600)
	if err != nil {
		return nil, err
	}
	if err := syscall.Flock(int(f.Fd()), syscall.LOCK_EX|syscall.LOCK_NB); err != nil {
		_ = f.Close()
		return nil, errors.New("már fut egy karbantartási vagy frissítési feladat")
	}
	return f, nil
}

func releaseMaintenanceLock(f *os.File) {
	if f == nil {
		return
	}
	_ = syscall.Flock(int(f.Fd()), syscall.LOCK_UN)
	_ = f.Close()
}

// ---------- eredmény és előzmények ----------

type MaintenancePMA struct {
	Previous   string `json:"previous,omitempty"`
	Installed  string `json:"installed,omitempty"`
	Changed    bool   `json:"changed"`
	Error      string `json:"error,omitempty"`
	RolledBack bool   `json:"rolled_back,omitempty"`
	Backup     string `json:"backup,omitempty"`
}

// MaintenanceRC is the automatic Roundcube update result in a maintenance run.
type MaintenanceRC = MaintenancePMA

type MaintenanceResult struct {
	ID             string          `json:"id"`
	Started        string          `json:"started"`
	Finished       string          `json:"finished"`
	DurationSec    int             `json:"duration_sec"`
	Trigger        string          `json:"trigger"` // automatic | manual
	OK             bool            `json:"ok"`
	Error          string          `json:"error,omitempty"`
	BackupID       string          `json:"backup,omitempty"`
	PendingBefore  int             `json:"pending_before"`
	PendingAfter   int             `json:"pending_after"`
	Upgraded       []string        `json:"upgraded"`
	UpgradedCount  int             `json:"upgraded_count"`
	AddedCount     int             `json:"added_count"`
	PMA            *MaintenancePMA `json:"phpmyadmin,omitempty"`
	RC             *MaintenanceRC  `json:"roundcube,omitempty"`
	HeldBack       []string        `json:"held_back"`
	RebootRequired bool            `json:"reboot_required"`
	Health         *HealthReport   `json:"health,omitempty"`
	Problems       []string        `json:"problems"`
	Notices        []string        `json:"notices"`
	LogPath        string          `json:"log_path,omitempty"`
	EmailSent      bool            `json:"email_sent"`
	EmailError     string          `json:"email_error,omitempty"`
}

const maintenanceHistoryKeep = 30

func maintenanceLastPath() string { return filepath.Join(maintenanceDir, "maintenance.json") }
func maintenanceHistoryPath() string {
	return filepath.Join(maintenanceDir, "maintenance-history.json")
}

func loadMaintenanceState() (*MaintenanceResult, []MaintenanceResult) {
	var last *MaintenanceResult
	if b, err := os.ReadFile(maintenanceLastPath()); err == nil {
		var r MaintenanceResult
		if json.Unmarshal(b, &r) == nil {
			last = &r
		}
	}
	history := []MaintenanceResult{}
	if b, err := os.ReadFile(maintenanceHistoryPath()); err == nil {
		_ = json.Unmarshal(b, &history)
	}
	if history == nil {
		history = []MaintenanceResult{}
	}
	return last, history
}

func saveMaintenanceResult(res MaintenanceResult) error {
	_, history := loadMaintenanceState()
	history = append([]MaintenanceResult{res}, history...)
	if len(history) > maintenanceHistoryKeep {
		history = history[:maintenanceHistoryKeep]
	}
	b1, err := json.MarshalIndent(res, "", "  ")
	if err != nil {
		return err
	}
	b2, err := json.MarshalIndent(history, "", "  ")
	if err != nil {
		return err
	}
	if err := atomicWrite(maintenanceLastPath(), b1, 0600); err != nil {
		return err
	}
	return atomicWrite(maintenanceHistoryPath(), b2, 0600)
}

// ---------- e-mail értesítés ----------

func maintenanceFromAddress() (from, helo string) {
	domain := serverHostname()
	if domain == "" {
		domain = panelHost()
	}
	if domain == "" {
		domain = "localhost"
	}
	return "dokypanel@" + domain, domain
}

func maintenancePanelURL() string {
	if h := panelHost(); h != "" {
		return "https://" + h + "/karbantartas"
	}
	return ""
}

// shouldNotify decides whether the admin gets an e-mail about a finished run.
func shouldNotify(cfg MaintenanceConfig, res *MaintenanceResult) bool {
	if strings.TrimSpace(cfg.NotifyEmail) == "" {
		return false
	}
	if cfg.NotifyMode == "always" {
		return true
	}
	healthBad := res.Health != nil && !res.Health.OK
	return !res.OK || healthBad || len(res.Problems) > 0 || res.RebootRequired ||
		res.UpgradedCount > 0 || (res.PMA != nil && (res.PMA.Changed || res.PMA.Error != "")) ||
		(res.RC != nil && (res.RC.Changed || res.RC.Error != ""))
}

func buildMaintenanceEmail(res *MaintenanceResult, panelURL string) (subject, body string) {
	changed := res.UpgradedCount > 0 || (res.PMA != nil && res.PMA.Changed) || (res.RC != nil && res.RC.Changed)
	healthBad := res.Health != nil && !res.Health.OK
	warn := res.OK && !healthBad && len(res.Problems) == 0

	switch {
	case !res.OK:
		subject = "DokyPanel karbantartás: HIBA"
	case !warn:
		subject = "DokyPanel karbantartás: figyelmeztetés"
	case res.RebootRequired:
		subject = "DokyPanel karbantartás: kész – újraindítás szükséges"
	case changed:
		parts := []string{}
		if res.UpgradedCount > 0 {
			parts = append(parts, fmt.Sprintf("%d csomag frissítve", res.UpgradedCount))
		}
		if res.PMA != nil && res.PMA.Changed {
			parts = append(parts, "phpMyAdmin "+res.PMA.Installed)
		}
		if res.RC != nil && res.RC.Changed {
			parts = append(parts, "Roundcube "+res.RC.Installed)
		}
		subject = "DokyPanel karbantartás: kész – " + strings.Join(parts, ", ")
	default:
		subject = "DokyPanel karbantartás: minden naprakész"
	}

	trigger := "automatikus"
	if res.Trigger == "manual" {
		trigger = "kézi indítás"
	}
	result := "rendben"
	if !res.OK {
		result = "HIBA"
	} else if !warn {
		result = "figyelmeztetés"
	}

	var b strings.Builder
	b.WriteString("DokyPanel automatikus karbantartás\n\n")
	fmt.Fprintf(&b, "Időpont: %s\n", formatHuTime(res.Finished, res.Started))
	fmt.Fprintf(&b, "Indította: %s\n", trigger)
	fmt.Fprintf(&b, "Eredmény: %s\n", result)
	if res.DurationSec > 0 {
		fmt.Fprintf(&b, "Időtartam: %d mp\n", res.DurationSec)
	}
	b.WriteString("\n")
	if res.Error != "" {
		fmt.Fprintf(&b, "Hiba: %s\n\n", res.Error)
	}
	if res.BackupID != "" {
		fmt.Fprintf(&b, "Biztonsági mentés a frissítés előtt: %s\n", res.BackupID)
	}
	if res.UpgradedCount > 0 {
		fmt.Fprintf(&b, "Frissített csomagok (%d):\n", res.UpgradedCount)
		for i, u := range res.Upgraded {
			if i >= 40 {
				fmt.Fprintf(&b, "  … és további %d csomag\n", len(res.Upgraded)-40)
				break
			}
			fmt.Fprintf(&b, "  - %s\n", u)
		}
		if res.AddedCount > 0 {
			fmt.Fprintf(&b, "  (+ %d új csomag telepítve)\n", res.AddedCount)
		}
	}
	if res.PMA != nil {
		switch {
		case res.PMA.Error != "" && res.PMA.RolledBack:
			fmt.Fprintf(&b, "phpMyAdmin: a frissítés sikertelen, a korábbi verzió (%s) visszaállítva – %s\n", res.PMA.Previous, res.PMA.Error)
		case res.PMA.Error != "":
			fmt.Fprintf(&b, "phpMyAdmin: a frissítés sikertelen – %s\n", res.PMA.Error)
		case res.PMA.Changed:
			fmt.Fprintf(&b, "phpMyAdmin: %s → %s\n", res.PMA.Previous, res.PMA.Installed)
		}
	}
	if res.RC != nil {
		switch {
		case res.RC.Error != "" && res.RC.RolledBack:
			fmt.Fprintf(&b, "Roundcube: a frissítés sikertelen, a korábbi verzió (%s) visszaállítva – %s\n", res.RC.Previous, res.RC.Error)
		case res.RC.Error != "":
			fmt.Fprintf(&b, "Roundcube: a frissítés sikertelen – %s\n", res.RC.Error)
		case res.RC.Changed:
			fmt.Fprintf(&b, "Roundcube: %s → %s\n", res.RC.Previous, res.RC.Installed)
		}
	}
	if res.Health != nil {
		if res.Health.OK {
			fmt.Fprintf(&b, "Ellenőrzés: rendben (%d/%d szolgáltatás aktív)\n", res.Health.ServicesActive, res.Health.ServicesTotal)
		} else {
			b.WriteString("Ellenőrzés: PROBLÉMA\n")
			for _, p := range res.Health.Problems {
				fmt.Fprintf(&b, "  - %s\n", p)
			}
		}
	}
	for _, p := range res.Problems {
		fmt.Fprintf(&b, "Probléma: %s\n", p)
	}
	for _, n := range res.Notices {
		fmt.Fprintf(&b, "Megjegyzés: %s\n", n)
	}
	if len(res.HeldBack) > 0 {
		fmt.Fprintf(&b, "Visszatartott csomagok (kézi figyelmet igényelnek): %s\n", strings.Join(res.HeldBack, ", "))
	}
	if res.RebootRequired {
		b.WriteString("\nÚJRAINDÍTÁS SZÜKSÉGES – a szerver nem indul újra magától. A panelen a Rendszerállapot oldalon indítható.\n")
	}
	if res.BackupID != "" && (!res.OK || (res.Health != nil && !res.Health.OK)) {
		fmt.Fprintf(&b, "\nHa szükséges, a frissítés előtti biztonsági mentés (%s) a panel Biztonsági mentés oldaláról visszaállítható.\n", res.BackupID)
	}
	if res.LogPath != "" {
		fmt.Fprintf(&b, "\nNapló a szerveren: %s\n", res.LogPath)
	}
	if panelURL != "" {
		fmt.Fprintf(&b, "Panel: %s\n", panelURL)
	}
	return subject, b.String()
}

func formatHuTime(iso, fallback string) string {
	t, err := time.Parse(time.RFC3339, iso)
	if err != nil {
		t, err = time.Parse(time.RFC3339, fallback)
	}
	if err != nil {
		return iso
	}
	return t.Local().Format("2006. 01. 02. 15:04:05")
}

// sendLocalMail delivers a plain text mail through the local Postfix (127.0.0.1:25, loopback relay).
func sendLocalMail(to, subject, body string) error {
	from, helo := maintenanceFromAddress()
	var msg strings.Builder
	fmt.Fprintf(&msg, "From: DokyPanel <%s>\r\n", from)
	fmt.Fprintf(&msg, "To: <%s>\r\n", to)
	fmt.Fprintf(&msg, "Subject: %s\r\n", mime.QEncoding.Encode("utf-8", subject))
	fmt.Fprintf(&msg, "Date: %s\r\n", time.Now().Format(time.RFC1123Z))
	msg.WriteString("MIME-Version: 1.0\r\n")
	msg.WriteString("Content-Type: text/plain; charset=UTF-8\r\n")
	msg.WriteString("Content-Transfer-Encoding: 8bit\r\n")
	msg.WriteString("Auto-Submitted: auto-generated\r\n\r\n")
	msg.WriteString(strings.ReplaceAll(body, "\n", "\r\n"))

	c, err := smtp.Dial("127.0.0.1:25")
	if err != nil {
		return fmt.Errorf("a helyi levelező szerver (127.0.0.1:25) nem érhető el: %v", err)
	}
	defer c.Close()
	_ = c.Hello(helo)
	if err := c.Mail(from); err != nil {
		return fmt.Errorf("feladó elutasítva: %v", err)
	}
	if err := c.Rcpt(to); err != nil {
		return fmt.Errorf("címzett elutasítva: %v", err)
	}
	w, err := c.Data()
	if err != nil {
		return err
	}
	if _, err := w.Write([]byte(msg.String())); err != nil {
		return err
	}
	if err := w.Close(); err != nil {
		return err
	}
	return c.Quit()
}

// ---------- futtatás ----------

func toStringSlice(v any) []string {
	if s, ok := v.([]string); ok {
		out := append([]string{}, s...)
		return out
	}
	if arr, ok := v.([]any); ok {
		out := make([]string, 0, len(arr))
		for _, e := range arr {
			out = append(out, fmt.Sprint(e))
		}
		return out
	}
	return nil
}

func toInt(v any) int {
	switch n := v.(type) {
	case int:
		return n
	case float64:
		return int(n)
	case int64:
		return int(n)
	}
	return 0
}

func resultToMap(res MaintenanceResult) map[string]any {
	b, _ := json.Marshal(res)
	var m map[string]any
	_ = json.Unmarshal(b, &m)
	return m
}

// maintenanceRun executes one maintenance cycle: backup (when something will change),
// package upgrades, phpMyAdmin update (same major only), health check, e-mail report.
// The system is never rebooted.
func maintenanceRun(cfg MaintenanceConfig, trigger string) (map[string]any, error) {
	start := time.Now()
	res := MaintenanceResult{
		ID:       start.Format("20060102-150405"),
		Started:  start.Format(time.RFC3339),
		Trigger:  trigger,
		Upgraded: []string{},
		HeldBack: []string{},
		Problems: []string{},
		Notices:  []string{},
	}
	var logBuf strings.Builder
	logf := func(format string, args ...any) {
		fmt.Fprintf(&logBuf, format+"\n", args...)
	}
	logf("== DokyPanel karbantartás (%s, %s) ==", res.ID, trigger)
	logf("beállítások: enabled=%v time=%s phpmyadmin_auto=%v roundcube_auto=%v notify_mode=%s notify_email=%s",
		cfg.Enabled, cfg.Time, cfg.PhpMyAdminAuto, cfg.RoundcubeAuto, cfg.NotifyMode, cfg.NotifyEmail)
	_ = os.MkdirAll(updateLogDir, 0750)
	res.LogPath = filepath.Join(updateLogDir, res.ID+"-maintenance.log")

	// 1) friss csomaglisták
	logf("== apt-get update")
	if out, err := maintAptUpdate(); err != nil {
		logf("%s", out)
		res.Problems = append(res.Problems, "az apt-get update sikertelen: "+lastLines(out, 1))
	} else if out != "" {
		logf("%s", lastLines(out, 4))
	}

	// 2) várakozó frissítések
	sim, simErr := maintSimulate()
	if simErr != nil {
		logf("az apt szimuláció sikertelen: %v", simErr)
	}
	res.PendingBefore = sim.Total
	logf("várakozó frissítés: %d, visszatartva: %d", sim.Total, len(sim.HeldBack))

	// 3) phpMyAdmin állapota
	pmaInfo := maintPMAStatus()
	pmaCanUpdate, _ := pmaInfo["can_update"].(bool)
	pmaMajor, _ := pmaInfo["major_update"].(bool)
	pmaInstalled := fmt.Sprint(pmaInfo["installed"])
	doPMA := cfg.PhpMyAdminAuto && pmaCanUpdate
	if cfg.PhpMyAdminAuto {
		if pmaMajor {
			res.Notices = append(res.Notices, fmt.Sprintf("A phpMyAdmin újabb főverziója (%v) érhető el – csak kézi vagy DokyPanel-frissítés utáni telepítés lehetséges.", pmaInfo["latest"]))
		}
	} else if pmaCanUpdate {
		res.Notices = append(res.Notices, fmt.Sprintf("phpMyAdmin frissítés érhető el (%v → %v), de az automatikus phpMyAdmin-frissítés ki van kapcsolva.", pmaInstalled, pmaInfo["latest"]))
	}

	// 3b) Roundcube állapota
	rcInfo := maintRCStatus()
	rcCanUpdate, _ := rcInfo["can_update"].(bool)
	rcMajor, _ := rcInfo["major_update"].(bool)
	rcInstalled := fmt.Sprint(rcInfo["installed"])
	doRC := cfg.RoundcubeAuto && rcCanUpdate
	if cfg.RoundcubeAuto {
		if rcMajor {
			res.Notices = append(res.Notices, fmt.Sprintf("A Roundcube újabb főverziója (%v) érhető el – csak kézi frissítéssel telepíthető.", rcInfo["latest"]))
		}
	} else if rcCanUpdate {
		res.Notices = append(res.Notices, fmt.Sprintf("Roundcube frissítés érhető el (%v → %v), de az automatikus Roundcube-frissítés ki van kapcsolva.", rcInstalled, rcInfo["latest"]))
	}

	// 4) biztonsági mentés, ha bármi változni fog
	needBackup := sim.Total > 0 || doPMA || doRC
	backupOK := true
	if needBackup {
		logf("== biztonsági mentés a frissítés előtt")
		id, err := maintBackup()
		if err != nil {
			backupOK = false
			res.Error = "a frissítés előtti biztonsági mentés sikertelen: " + err.Error()
			res.Problems = append(res.Problems, res.Error)
			logf("HIBA: %s", res.Error)
		} else {
			res.BackupID = id
			logf("mentés: %s", id)
		}
	}

	// 5) csomagfrissítés
	if backupOK && sim.Total > 0 {
		logf("== csomagfrissítés (%d várakozó)", sim.Total)
		details, err := maintUpgrade()
		if err != nil {
			res.Error = err.Error()
			res.Problems = append(res.Problems, res.Error)
			logf("HIBA: %s", res.Error)
		} else {
			res.Upgraded = toStringSlice(details["upgraded"])
			res.UpgradedCount = toInt(details["upgraded_count"])
			res.AddedCount = toInt(details["added_count"])
			logf("frissítve: %d csomag, új: %d", res.UpgradedCount, res.AddedCount)
		}
	}

	// 6) phpMyAdmin frissítés (csak azonos főverzión belül)
	if backupOK && doPMA {
		logf("== phpMyAdmin frissítés (%v → %v)", pmaInstalled, pmaInfo["latest"])
		p := &MaintenancePMA{Previous: pmaInstalled, Installed: pmaInstalled}
		details, err := maintPMAUpdate()
		if details != nil {
			if b, ok := details["backup"].(string); ok {
				p.Backup = b
			}
			if rb, ok := details["rolled_back"].(bool); ok {
				p.RolledBack = rb
			}
			if inst, ok := details["installed"].(string); ok && inst != "" {
				p.Installed = inst
			}
		}
		if err != nil {
			p.Error = err.Error()
			res.Problems = append(res.Problems, "phpMyAdmin: "+err.Error())
			logf("HIBA: %s", err.Error())
		} else {
			p.Changed = p.Installed != p.Previous
			logf("phpMyAdmin: %s → %s", p.Previous, p.Installed)
		}
		res.PMA = p
	}

	// 6b) Roundcube frissítés (csak azonos ágon, pl. 1.7.x)
	if backupOK && doRC {
		logf("== Roundcube frissítés (%v → %v)", rcInstalled, rcInfo["latest"])
		r := &MaintenanceRC{Previous: rcInstalled, Installed: rcInstalled}
		details, err := maintRCUpdate()
		if details != nil {
			if b, ok := details["backup"].(string); ok {
				r.Backup = b
			}
			if rb, ok := details["rolled_back"].(bool); ok {
				r.RolledBack = rb
			}
			if inst, ok := details["installed"].(string); ok && inst != "" {
				r.Installed = inst
			}
		}
		if err != nil {
			r.Error = err.Error()
			res.Problems = append(res.Problems, "Roundcube: "+err.Error())
			logf("HIBA: %s", err.Error())
		} else {
			r.Changed = r.Installed != r.Previous
			logf("Roundcube: %s → %s", r.Previous, r.Installed)
		}
		res.RC = r
	}

	// 7) friss állapot és visszatartott csomagok
	sim2 := sim
	if s2, err := maintSimulate(); err == nil {
		sim2 = s2
	}
	res.PendingAfter = sim2.Total
	if len(sim2.HeldBack) > 0 {
		res.HeldBack = append([]string{}, sim2.HeldBack...)
	}
	if sim2.Total > 0 {
		res.Notices = append(res.Notices, fmt.Sprintf("%d csomag továbbra is frissíthető maradt (pl. visszatartott függőségek miatt) – nézd meg a Rendszerállapot oldalt.", sim2.Total))
	}

	// 8) utóellenőrzés
	logf("== utóellenőrzés")
	h := maintHealth()
	res.Health = &h
	seen := map[string]bool{}
	for _, p := range res.Problems {
		seen[p] = true
	}
	for _, p := range h.Problems {
		if !seen[p] {
			res.Problems = append(res.Problems, p)
		}
	}
	logf("ellenőrzés: ok=%v (%d/%d szolgáltatás aktív)", h.OK, h.ServicesActive, h.ServicesTotal)

	if _, err := os.Stat("/var/run/reboot-required"); err == nil {
		res.RebootRequired = true
	}

	res.OK = res.Error == ""
	res.Finished = time.Now().Format(time.RFC3339)
	res.DurationSec = int(time.Since(start).Seconds())

	// 9) értesítés
	if shouldNotify(cfg, &res) {
		subject, body := buildMaintenanceEmail(&res, maintenancePanelURL())
		if err := maintSendMail(cfg.NotifyEmail, subject, body); err != nil {
			res.EmailError = err.Error()
			logf("e-mail küldés sikertelen: %v", err)
		} else {
			res.EmailSent = true
			logf("e-mail elküldve: %s – %s", cfg.NotifyEmail, subject)
		}
	} else {
		logf("e-mail értesítés nem szükséges")
	}

	logf("eredmény: ok=%v problémák=%v", res.OK, res.Problems)
	_ = os.WriteFile(res.LogPath, []byte(logBuf.String()), 0600)
	if err := saveMaintenanceResult(res); err != nil {
		return resultToMap(res), fmt.Errorf("az eredmény mentése sikertelen: %v", err)
	}
	return resultToMap(res), nil
}

// runMaintenanceCLI is the systemd-timer entry point (dokypanel-agent --maintenance).
func runMaintenanceCLI(logger *log.Logger) {
	cfg := loadMaintenanceConfig()
	if !cfg.Enabled {
		logger.Printf("maintenance skipped: disabled")
		return
	}
	lock, err := acquireMaintenanceLock()
	if err != nil {
		logger.Printf("maintenance skipped: %v", err)
		return
	}
	defer releaseMaintenanceLock(lock)
	res, err := maintenanceRun(cfg, "automatic")
	if err != nil {
		logger.Printf("maintenance error: %v", err)
		return
	}
	if ok, _ := res["ok"].(bool); ok {
		logger.Printf("maintenance finished: ok (id=%v, upgraded=%v, email_sent=%v)", res["id"], res["upgraded_count"], res["email_sent"])
	} else {
		logger.Printf("maintenance finished with error: %v (id=%v)", res["error"], res["id"])
	}
}

// ---------- HTTP végpontok ----------

func (a *Agent) maintenanceInfo(force bool) map[string]any {
	a.maintMu.Lock()
	defer a.maintMu.Unlock()
	if !force && time.Now().Before(a.maintExpires) && a.maintCache != nil {
		return a.maintCache
	}
	last, history := loadMaintenanceState()
	data := map[string]any{
		"config":  loadMaintenanceConfig(),
		"last":    last,
		"history": history,
		"timer":   maintenanceTimerStatusFn(),
	}
	a.maintCache = data
	a.maintExpires = time.Now().Add(maintenanceInfoCacheTTL)
	return data
}

func (a *Agent) handleMaintenanceInfo(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodGet {
		writeJSONError(w, http.StatusMethodNotAllowed, "method not allowed")
		return
	}
	refresh := r.URL.Query().Get("refresh")
	force := refresh == "1" || refresh == "true"
	writeJSON(w, http.StatusOK, a.maintenanceInfo(force))
}

func (a *Agent) handleMaintenanceConfig(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		writeJSONError(w, http.StatusMethodNotAllowed, "method not allowed")
		return
	}
	var cfg MaintenanceConfig
	if err := json.NewDecoder(io.LimitReader(r.Body, 1<<16)).Decode(&cfg); err != nil {
		writeJSONError(w, http.StatusBadRequest, "érvénytelen kérés")
		return
	}
	cfg.NotifyEmail = strings.TrimSpace(cfg.NotifyEmail)
	if cfg.NotifyMode == "" {
		cfg.NotifyMode = "changes"
	}
	if err := validMaintenanceConfig(cfg); err != nil {
		writeJSONError(w, http.StatusBadRequest, "%s", err.Error())
		return
	}
	if err := writeMaintenanceConfig(cfg); err != nil {
		writeJSONError(w, http.StatusInternalServerError, "a beállítások mentése sikertelen: %v", err)
		return
	}
	out := map[string]any{"ok": true, "config": cfg, "timer_ok": true}
	if err := maintenanceApplyTimer(cfg); err != nil {
		out["timer_ok"] = false
		out["timer_error"] = err.Error()
	}
	a.invalidateCaches()
	writeJSON(w, http.StatusOK, out)
}

func (a *Agent) handleMaintenanceRun(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		writeJSONError(w, http.StatusMethodNotAllowed, "method not allowed")
		return
	}
	st, ok := a.jobRunner().start("maintenance", func() (map[string]any, error) {
		lock, lerr := acquireMaintenanceLock()
		if lerr != nil {
			return map[string]any{"ok": false, "error": lerr.Error()}, lerr
		}
		defer releaseMaintenanceLock(lock)
		defer a.invalidateCaches()
		return maintenanceRun(loadMaintenanceConfig(), "manual")
	})
	if !ok {
		writeJSONError(w, http.StatusConflict, "már fut egy karbantartási feladat")
		return
	}
	a.invalidateCaches()
	writeJSON(w, http.StatusAccepted, map[string]any{"ok": true, "job": st})
}

func (a *Agent) handleMaintenanceTestEmail(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		writeJSONError(w, http.StatusMethodNotAllowed, "method not allowed")
		return
	}
	cfg := loadMaintenanceConfig()
	if cfg.NotifyEmail == "" {
		writeJSON(w, http.StatusOK, map[string]any{"ok": false, "error": "nincs beállítva értesítési e-mail cím"})
		return
	}
	url := maintenancePanelURL()
	body := "DokyPanel teszt e-mail\n\nEz egy teszt üzenet a DokyPanel karbantartási értesítéseihez.\n" +
		"Ha megkaptad, az értesítések működnek: a karbantartás eredményéről (frissítések, hibák, újraindítás szükséges) ide fogsz értesítést kapni.\n"
	if url != "" {
		body += "\nPanel: " + url + "\n"
	}
	if err := maintSendMail(cfg.NotifyEmail, "DokyPanel teszt e-mail", body); err != nil {
		writeJSON(w, http.StatusOK, map[string]any{"ok": false, "error": err.Error()})
		return
	}
	writeJSON(w, http.StatusOK, map[string]any{"ok": true, "to": cfg.NotifyEmail})
}
