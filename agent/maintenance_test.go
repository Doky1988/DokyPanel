package main

import (
	"encoding/json"
	"errors"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func preserveMaintenanceVars(t *testing.T) string {
	t.Helper()
	oldDir, oldLog, oldConf, oldLock := maintenanceDir, updateLogDir, updatesConfFile, maintenanceLockPath
	oldPanelEnv := panelEnvFile
	oldApt, oldSim, oldBackup, oldUpgrade := maintAptUpdate, maintSimulate, maintBackup, maintUpgrade
	oldPMAStatus, oldPMAUpdate, oldHealth, oldMail := maintPMAStatus, maintPMAUpdate, maintHealth, maintSendMail
	oldRCStatus, oldRCUpdate := maintRCStatus, maintRCUpdate
	oldApply := maintenanceApplyTimer
	t.Cleanup(func() {
		maintenanceDir, updateLogDir, updatesConfFile, maintenanceLockPath = oldDir, oldLog, oldConf, oldLock
		panelEnvFile = oldPanelEnv
		maintAptUpdate, maintSimulate, maintBackup, maintUpgrade = oldApt, oldSim, oldBackup, oldUpgrade
		maintPMAStatus, maintPMAUpdate, maintHealth, maintSendMail = oldPMAStatus, oldPMAUpdate, oldHealth, oldMail
		maintRCStatus, maintRCUpdate = oldRCStatus, oldRCUpdate
		maintenanceApplyTimer = oldApply
	})
	base := t.TempDir()
	maintenanceDir = filepath.Join(base, "state")
	updateLogDir = filepath.Join(base, "logs")
	updatesConfFile = filepath.Join(base, "updates.conf")
	maintenanceLockPath = filepath.Join(base, "maintenance.lock")
	panelEnvFile = filepath.Join(base, "empty.env")
	_ = os.WriteFile(panelEnvFile, nil, 0644)
	// alapértelmezés: a Roundcube naprakész, így a tesztek nem hívják a GitHubot
	maintRCStatus = func() map[string]any {
		return map[string]any{"installed": "1.7.7", "latest": "1.7.7", "update_available": false, "can_update": false, "major_update": false, "reachable": true}
	}
	maintRCUpdate = func() (map[string]any, error) {
		return map[string]any{"previous": "1.7.7", "installed": "1.7.7"}, nil
	}
	return base
}

func TestMaintenanceConfigRoundTripAndValidation(t *testing.T) {
	preserveMaintenanceVars(t)

	// hiányzó fájl -> alapértékek
	cfg := loadMaintenanceConfig()
	if !cfg.Enabled || cfg.Time != "03:30" || !cfg.PhpMyAdminAuto || !cfg.RoundcubeAuto || cfg.NotifyMode != "changes" || cfg.NotifyEmail != "" {
		t.Fatalf("unexpected defaults: %#v", cfg)
	}

	cfg.Enabled = false
	cfg.Time = "04:15"
	cfg.PhpMyAdminAuto = false
	cfg.RoundcubeAuto = false
	cfg.NotifyEmail = "admin@example.com"
	cfg.NotifyMode = "always"
	if err := writeMaintenanceConfig(cfg); err != nil {
		t.Fatalf("write config: %v", err)
	}
	info, _ := os.Stat(updatesConfFile)
	if info.Mode().Perm() != 0600 {
		t.Fatalf("config permissions = %v, want 0600", info.Mode().Perm())
	}
	got := loadMaintenanceConfig()
	if got != cfg {
		t.Fatalf("round trip mismatch: %#v != %#v", got, cfg)
	}

	for _, bad := range []MaintenanceConfig{
		{Enabled: true, Time: "25:00", NotifyMode: "changes"},
		{Enabled: true, Time: "3:30", NotifyMode: "changes"},
		{Enabled: true, Time: "03:30", NotifyMode: "sometimes"},
		{Enabled: true, Time: "03:30", NotifyMode: "changes", NotifyEmail: "not-an-email"},
		{Enabled: true, Time: "03:30", NotifyMode: "changes", NotifyEmail: "Name <a@example.com>"},
	} {
		if err := validMaintenanceConfig(bad); err == nil {
			t.Errorf("config should be invalid: %#v", bad)
		}
		if err := writeMaintenanceConfig(bad); err == nil {
			t.Errorf("writeMaintenanceConfig must reject: %#v", bad)
		}
	}
}

func TestMaintenanceTimerDropin(t *testing.T) {
	got := maintenanceTimerDropin(MaintenanceConfig{Time: "04:30"})
	want := "[Timer]\nOnCalendar=\nOnCalendar=*-*-* 04:30:00\n"
	if got != want {
		t.Fatalf("drop-in = %q, want %q", got, want)
	}
}

func TestMaintenanceLockIsExclusive(t *testing.T) {
	preserveMaintenanceVars(t)

	f1, err := acquireMaintenanceLock()
	if err != nil {
		t.Fatalf("first lock failed: %v", err)
	}
	if _, err := acquireMaintenanceLock(); err == nil {
		t.Fatalf("second lock must fail while the first is held")
	}
	releaseMaintenanceLock(f1)
	f2, err := acquireMaintenanceLock()
	if err != nil {
		t.Fatalf("lock after release failed: %v", err)
	}
	releaseMaintenanceLock(f2)
}

func TestParseSimulateOutputKeepsHeldBackPackages(t *testing.T) {
	out := `NOTE: This is only a simulation!
Reading package lists...
Calculating upgrade...
The following packages have been kept back:
  linux-image-amd64 mariadb-server
The following packages will be upgraded:
  php8.4-fpm libssl3t64 curl
Inst php8.4-fpm [8.4.29-1] (8.4.30-1 Debian-Security:13/trixie [amd64])
Inst libssl3t64 [3.5.10-1] (3.5.10-2 Debian:13/trixie [amd64])
Inst curl [8.14.1-1] (8.14.1-2 Debian:13/trixie [amd64])
Conf php8.4-fpm (8.4.30-1 Debian-Security:13/trixie [amd64])
`
	info := parseSimulateOutput(out)
	if info.Total != 3 || info.Security != 1 {
		t.Fatalf("total/security = %d/%d, want 3/1", info.Total, info.Security)
	}
	if len(info.List) != 3 || info.List[0] != "php8.4-fpm → 8.4.30-1" || info.List[2] != "curl → 8.14.1-2" {
		t.Fatalf("list = %v", info.List)
	}
	if len(info.HeldBack) != 2 || info.HeldBack[0] != "linux-image-amd64" || info.HeldBack[1] != "mariadb-server" {
		t.Fatalf("held back = %v", info.HeldBack)
	}

	empty := parseSimulateOutput("0 upgraded, 0 newly installed, 0 to remove.\n")
	if empty.Total != 0 || len(empty.List) != 0 || len(empty.HeldBack) != 0 {
		t.Fatalf("empty parse = %#v", empty)
	}
}

func TestShouldNotify(t *testing.T) {
	okHealth := &HealthReport{OK: true}
	badHealth := &HealthReport{OK: false, Problems: []string{"x"}}
	cfg := MaintenanceConfig{NotifyEmail: "a@example.com", NotifyMode: "changes"}

	if shouldNotify(MaintenanceConfig{NotifyEmail: "", NotifyMode: "always"}, &MaintenanceResult{OK: true}) {
		t.Fatalf("no address -> never notify")
	}
	if shouldNotify(cfg, &MaintenanceResult{OK: true, Health: okHealth}) {
		t.Fatalf("changes mode: nothing changed -> no mail")
	}
	if !shouldNotify(cfg, &MaintenanceResult{OK: true, Health: okHealth, UpgradedCount: 1}) {
		t.Fatalf("changes mode: upgrades -> mail")
	}
	if !shouldNotify(cfg, &MaintenanceResult{OK: true, Health: okHealth, RebootRequired: true}) {
		t.Fatalf("changes mode: reboot required -> mail")
	}
	if !shouldNotify(cfg, &MaintenanceResult{OK: true, Health: badHealth}) {
		t.Fatalf("changes mode: health problem -> mail")
	}
	if !shouldNotify(cfg, &MaintenanceResult{OK: false}) {
		t.Fatalf("changes mode: error -> mail")
	}
	if !shouldNotify(cfg, &MaintenanceResult{OK: true, Health: okHealth, PMA: &MaintenancePMA{Changed: true}}) {
		t.Fatalf("changes mode: phpMyAdmin change -> mail")
	}
	if !shouldNotify(MaintenanceConfig{NotifyEmail: "a@example.com", NotifyMode: "always"}, &MaintenanceResult{OK: true, Health: okHealth}) {
		t.Fatalf("always mode -> mail")
	}
}

func TestBuildMaintenanceEmail(t *testing.T) {
	base := MaintenanceResult{
		ID: "20261227-033000", Started: "2026-12-27T03:30:00+01:00", Finished: "2026-12-27T03:30:25+01:00",
		Trigger: "automatic", OK: true, DurationSec: 25, BackupID: "20261227-033000",
		Upgraded: []string{"php8.4-fpm 8.4.29-1 → 8.4.30-1"}, UpgradedCount: 1,
		PMA:    &MaintenancePMA{Previous: "5.2.3", Installed: "5.2.4", Changed: true},
		Health: &HealthReport{OK: true, ServicesActive: 9, ServicesTotal: 9},
	}

	subj, body := buildMaintenanceEmail(&base, "https://panel.example.com/karbantartas")
	if !strings.Contains(subj, "kész – 1 csomag frissítve, phpMyAdmin 5.2.4") {
		t.Fatalf("subject = %q", subj)
	}
	for _, want := range []string{"DokyPanel automatikus karbantartás", "php8.4-fpm 8.4.29-1 → 8.4.30-1", "phpMyAdmin: 5.2.3 → 5.2.4", "Ellenőrzés: rendben (9/9", "Biztonsági mentés a frissítés előtt: 20261227-033000", "https://panel.example.com/karbantartas", "automatikus"} {
		if !strings.Contains(body, want) {
			t.Errorf("body missing %q:\n%s", want, body)
		}
	}

	// semmi sem változott
	quiet := MaintenanceResult{ID: "x", OK: true, Trigger: "automatic", Health: &HealthReport{OK: true, ServicesActive: 9, ServicesTotal: 9}}
	subj, _ = buildMaintenanceEmail(&quiet, "")
	if subj != "DokyPanel karbantartás: minden naprakész" {
		t.Fatalf("quiet subject = %q", subj)
	}

	// reboot szükséges
	reboot := base
	reboot.RebootRequired = true
	subj, body = buildMaintenanceEmail(&reboot, "")
	if !strings.Contains(subj, "újraindítás szükséges") || !strings.Contains(body, "ÚJRAINDÍTÁS SZÜKSÉGES") {
		t.Fatalf("reboot mail wrong: %q", subj)
	}

	// hiba
	failed := MaintenanceResult{ID: "y", OK: false, Error: "az apt-get upgrade sikertelen", Trigger: "manual", Health: &HealthReport{OK: true}}
	subj, body = buildMaintenanceEmail(&failed, "")
	if subj != "DokyPanel karbantartás: HIBA" || !strings.Contains(body, "Hiba: az apt-get upgrade sikertelen") || !strings.Contains(body, "kézi indítás") {
		t.Fatalf("error mail wrong: %q\n%s", subj, body)
	}

	// egészségügyi probléma
	bad := MaintenanceResult{ID: "z", OK: true, Health: &HealthReport{OK: false, Problems: []string{"nem aktív szolgáltatás: Apache (apache2)"}}, Problems: []string{"nem aktív szolgáltatás: Apache (apache2)"}}
	subj, body = buildMaintenanceEmail(&bad, "")
	if !strings.Contains(subj, "figyelmeztetés") || !strings.Contains(body, "Ellenőrzés: PROBLÉMA") || !strings.Contains(body, "nem aktív szolgáltatás: Apache (apache2)") {
		t.Fatalf("health warning mail wrong: %q\n%s", subj, body)
	}
}

func TestMaintenanceHistoryKeepsLastThirty(t *testing.T) {
	preserveMaintenanceVars(t)
	for i := 0; i < 35; i++ {
		res := MaintenanceResult{ID: "run-" + string(rune('A'+i%26)) + string(rune('0'+i/26)), OK: true, Trigger: "automatic", Upgraded: []string{}, HeldBack: []string{}, Problems: []string{}, Notices: []string{}}
		if err := saveMaintenanceResult(res); err != nil {
			t.Fatalf("save: %v", err)
		}
	}
	last, history := loadMaintenanceState()
	if last == nil || len(history) != maintenanceHistoryKeep {
		t.Fatalf("last=%v history=%d, want %d", last != nil, len(history), maintenanceHistoryKeep)
	}
	if history[0].ID == history[len(history)-1].ID {
		t.Fatalf("history should contain different runs")
	}
	info, err := os.Stat(maintenanceHistoryPath())
	if err != nil || info.Mode().Perm() != 0600 {
		t.Fatalf("history file permissions: %v %v", info, err)
	}
}

type maintFlowRecorder struct {
	order    []string
	mailTo   string
	mailSub  string
	mailText string
	mailHTML string
	mailCnt  int
}

func maintenanceStubs(t *testing.T, rec *maintFlowRecorder) {
	t.Helper()
	maintAptUpdate = func() (string, error) { rec.order = append(rec.order, "apt-update"); return "Hit:1 ...", nil }
	maintBackup = func() (string, error) { rec.order = append(rec.order, "backup"); return "20261227-033000", nil }
	maintUpgrade = func() (map[string]any, error) {
		rec.order = append(rec.order, "upgrade")
		return map[string]any{"upgraded": []string{"php8.4-fpm 8.4.29-1 → 8.4.30-1"}, "upgraded_count": 1, "added_count": 0}, nil
	}
	maintPMAStatus = func() map[string]any {
		return map[string]any{"installed": "5.2.3", "latest": "5.2.4", "update_available": true, "can_update": true, "major_update": false, "reachable": true}
	}
	maintPMAUpdate = func() (map[string]any, error) {
		rec.order = append(rec.order, "pma-update")
		return map[string]any{"previous": "5.2.3", "installed": "5.2.4", "backup": "/var/backups/dokypanel/phpmyadmin-5.2.3-x.tar.gz", "verified": true}, nil
	}
	maintHealth = func() HealthReport {
		rec.order = append(rec.order, "health")
		return HealthReport{OK: true, ServicesTotal: 9, ServicesActive: 9, Problems: []string{}, PHPPools: map[string]string{"8.4": "active"}, PanelHTTP: 200, WebmailHTTP: 200, ApacheConfigTest: true}
	}
	maintSendMail = func(to, subject, textBody, htmlBody string) error {
		rec.order = append(rec.order, "mail")
		rec.mailTo, rec.mailSub, rec.mailText, rec.mailHTML = to, subject, textBody, htmlBody
		rec.mailCnt++
		return nil
	}
}

func TestMaintenanceRunSuccessFlow(t *testing.T) {
	preserveMaintenanceVars(t)
	rec := &maintFlowRecorder{}
	maintenanceStubs(t, rec)
	// előtte 1 várakozó csomag, utána 0
	calls := 0
	maintSimulate = func() (UpdateInfo, error) {
		calls++
		if calls == 1 {
			return UpdateInfo{Total: 1, List: []string{"php8.4-fpm → 8.4.30-1"}, HeldBack: []string{"mariadb-server"}}, nil
		}
		return UpdateInfo{Total: 0, List: []string{}, HeldBack: []string{}}, nil
	}

	cfg := MaintenanceConfig{Enabled: true, Time: "03:30", PhpMyAdminAuto: true, NotifyEmail: "admin@example.com", NotifyMode: "changes"}
	out, err := maintenanceRun(cfg, "automatic")
	if err != nil {
		t.Fatalf("maintenanceRun: %v", err)
	}
	if ok, _ := out["ok"].(bool); !ok {
		t.Fatalf("result should be ok: %#v", out)
	}
	wantOrder := []string{"apt-update", "backup", "upgrade", "pma-update", "health", "mail"}
	if strings.Join(rec.order, ",") != strings.Join(wantOrder, ",") {
		t.Fatalf("order = %v, want %v", rec.order, wantOrder)
	}
	if rec.mailTo != "admin@example.com" || !strings.Contains(rec.mailSub, "kész – 1 csomag frissítve, phpMyAdmin 5.2.4") {
		t.Fatalf("mail = %q -> %q", rec.mailTo, rec.mailSub)
	}
	if !strings.Contains(rec.mailText, "DokyPanel automatikus karbantartás") || !strings.Contains(rec.mailHTML, "<!doctype html>") || !strings.Contains(rec.mailHTML, "A karbantartás elkészült") {
		t.Fatalf("mail parts wrong: text=%q html=%q", rec.mailText, rec.mailHTML)
	}

	last, history := loadMaintenanceState()
	if last == nil || !last.OK || last.UpgradedCount != 1 || last.BackupID != "20261227-033000" {
		t.Fatalf("last result wrong: %#v", last)
	}
	if last.PMA == nil || last.PMA.Previous != "5.2.3" || last.PMA.Installed != "5.2.4" || !last.PMA.Changed {
		t.Fatalf("pma result wrong: %#v", last.PMA)
	}
	if last.Health == nil || !last.Health.OK || last.PendingAfter != 0 || len(last.HeldBack) != 0 {
		t.Fatalf("health/pending wrong: %#v", last)
	}
	if !last.EmailSent || last.EmailError != "" || len(history) != 1 || history[0].Trigger != "automatic" {
		t.Fatalf("email/history wrong: %#v", last)
	}
	if _, err := os.Stat(last.LogPath); err != nil {
		t.Fatalf("log file missing: %v", err)
	}
}

func TestMaintenanceRunAbortsWhenBackupFails(t *testing.T) {
	preserveMaintenanceVars(t)
	rec := &maintFlowRecorder{}
	maintenanceStubs(t, rec)
	maintSimulate = func() (UpdateInfo, error) { return UpdateInfo{Total: 2, List: []string{}, HeldBack: []string{}}, nil }
	maintBackup = func() (string, error) {
		rec.order = append(rec.order, "backup-failed")
		return "", errors.New("a lemez megtelt")
	}

	cfg := MaintenanceConfig{Enabled: true, Time: "03:30", PhpMyAdminAuto: true, NotifyEmail: "admin@example.com", NotifyMode: "changes"}
	out, _ := maintenanceRun(cfg, "automatic")
	if ok, _ := out["ok"].(bool); ok {
		t.Fatalf("run must fail when backup fails: %#v", out)
	}
	for _, step := range rec.order {
		if step == "upgrade" || step == "pma-update" {
			t.Fatalf("no update may run when the backup failed: %v", rec.order)
		}
	}
	if rec.mailCnt != 1 || rec.mailSub != "DokyPanel karbantartás: HIBA" {
		t.Fatalf("failure mail missing: %d %q", rec.mailCnt, rec.mailSub)
	}
	last, _ := loadMaintenanceState()
	if last == nil || last.OK || !strings.Contains(last.Error, "biztonsági mentés sikertelen") || len(last.Problems) == 0 {
		t.Fatalf("failure result wrong: %#v", last)
	}
}

func TestMaintenanceRunRecordsRollbackAsWarning(t *testing.T) {
	preserveMaintenanceVars(t)
	rec := &maintFlowRecorder{}
	maintenanceStubs(t, rec)
	maintSimulate = func() (UpdateInfo, error) { return UpdateInfo{Total: 0, List: []string{}, HeldBack: []string{}}, nil }
	maintPMAUpdate = func() (map[string]any, error) {
		rec.order = append(rec.order, "pma-update")
		return map[string]any{"rolled_back": true, "backup": "/var/backups/dokypanel/phpmyadmin-5.2.3-x.tar.gz"}, errors.New("a frissítés utáni ellenőrzés sikertelen – a korábbi verzió (5.2.3) visszaállítva")
	}

	cfg := MaintenanceConfig{Enabled: true, Time: "03:30", PhpMyAdminAuto: true, NotifyEmail: "admin@example.com", NotifyMode: "changes"}
	out, _ := maintenanceRun(cfg, "automatic")
	if ok, _ := out["ok"].(bool); !ok {
		t.Fatalf("a sikeres rollback nem fatális hiba: %#v", out)
	}
	last, _ := loadMaintenanceState()
	if last.PMA == nil || last.PMA.Error == "" || !last.PMA.RolledBack || len(last.Problems) == 0 {
		t.Fatalf("pma rollback details wrong: %#v", last.PMA)
	}
	if rec.mailCnt != 1 || !strings.Contains(rec.mailSub, "figyelmeztetés") {
		t.Fatalf("warning mail missing: %d %q", rec.mailCnt, rec.mailSub)
	}
}

func TestMaintenanceRunNoChangesDoesNotMailInChangesMode(t *testing.T) {
	preserveMaintenanceVars(t)
	rec := &maintFlowRecorder{}
	maintenanceStubs(t, rec)
	maintSimulate = func() (UpdateInfo, error) { return UpdateInfo{Total: 0, List: []string{}, HeldBack: []string{}}, nil }
	maintPMAStatus = func() map[string]any {
		return map[string]any{"installed": "5.2.3", "latest": "5.2.3", "update_available": false, "can_update": false, "major_update": false, "reachable": true}
	}

	cfg := MaintenanceConfig{Enabled: true, Time: "03:30", PhpMyAdminAuto: true, NotifyEmail: "admin@example.com", NotifyMode: "changes"}
	_, _ = maintenanceRun(cfg, "automatic")
	if rec.mailCnt != 0 {
		t.Fatalf("no mail expected when nothing changed (changes mode), got %q", rec.mailSub)
	}
	for _, step := range rec.order {
		if step == "backup" || step == "upgrade" || step == "pma-update" {
			t.Fatalf("nothing to do, but ran %v", rec.order)
		}
	}
	last, _ := loadMaintenanceState()
	if last == nil || !last.OK || last.BackupID != "" || last.EmailSent {
		t.Fatalf("quiet result wrong: %#v", last)
	}

	// always módban ugyanerre a futásra megy e-mail
	cfg.NotifyMode = "always"
	_, _ = maintenanceRun(cfg, "manual")
	if rec.mailCnt != 1 || rec.mailSub != "DokyPanel karbantartás: minden naprakész" {
		t.Fatalf("always mode mail missing: %d %q", rec.mailCnt, rec.mailSub)
	}
}

func TestMaintenanceRunRespectsPhpMyAdminToggleAndNotices(t *testing.T) {
	preserveMaintenanceVars(t)
	rec := &maintFlowRecorder{}
	maintenanceStubs(t, rec)
	maintSimulate = func() (UpdateInfo, error) { return UpdateInfo{Total: 0, List: []string{}, HeldBack: []string{}}, nil }
	maintPMAUpdate = func() (map[string]any, error) {
		rec.order = append(rec.order, "pma-update")
		return map[string]any{"previous": "5.2.3", "installed": "5.2.4"}, nil
	}

	// phpMyAdmin auto kikapcsolva -> nincs frissítés, csak jelzés
	cfg := MaintenanceConfig{Enabled: true, Time: "03:30", PhpMyAdminAuto: false, NotifyMode: "changes"}
	_, _ = maintenanceRun(cfg, "automatic")
	for _, step := range rec.order {
		if step == "pma-update" || step == "backup" {
			t.Fatalf("auto pma disabled, but ran %v", rec.order)
		}
	}
	last, _ := loadMaintenanceState()
	if last == nil || len(last.Notices) == 0 || !strings.Contains(strings.Join(last.Notices, " "), "ki van kapcsolva") {
		t.Fatalf("notice about disabled phpMyAdmin auto missing: %#v", last)
	}

	// nagyobb főverzió -> nem frissít, csak jelzés
	rec.order = nil
	maintPMAStatus = func() map[string]any {
		return map[string]any{"installed": "5.2.3", "latest": "6.0.0", "update_available": true, "can_update": false, "major_update": true, "reachable": true}
	}
	cfg.PhpMyAdminAuto = true
	_, _ = maintenanceRun(cfg, "automatic")
	for _, step := range rec.order {
		if step == "pma-update" || step == "backup" {
			t.Fatalf("major phpMyAdmin update must not be installed automatically: %v", rec.order)
		}
	}
	last, _ = loadMaintenanceState()
	if last == nil || !strings.Contains(strings.Join(last.Notices, " "), "főverziója (6.0.0)") {
		t.Fatalf("major version notice missing: %#v", last)
	}
}

func TestMaintenanceRunUpdatesRoundcubeWithinBranch(t *testing.T) {
	preserveMaintenanceVars(t)
	rec := &maintFlowRecorder{}
	maintenanceStubs(t, rec)
	maintSimulate = func() (UpdateInfo, error) { return UpdateInfo{Total: 0, List: []string{}, HeldBack: []string{}}, nil }
	maintPMAStatus = func() map[string]any {
		return map[string]any{"installed": "5.2.3", "latest": "5.2.3", "update_available": false, "can_update": false, "major_update": false, "reachable": true}
	}
	maintRCStatus = func() map[string]any {
		return map[string]any{"installed": "1.7.7", "latest": "1.7.8", "update_available": true, "can_update": true, "major_update": false, "reachable": true}
	}
	maintRCUpdate = func() (map[string]any, error) {
		rec.order = append(rec.order, "rc-update")
		return map[string]any{"previous": "1.7.7", "installed": "1.7.8", "backup": "/var/backups/dokypanel/roundcube-1.7.7-x.tar.gz", "db_backup": "/var/backups/dokypanel/roundcube-db-1.7.7-x.sql.gz", "verified": true}, nil
	}

	cfg := MaintenanceConfig{Enabled: true, Time: "03:30", PhpMyAdminAuto: true, RoundcubeAuto: true, NotifyEmail: "admin@example.com", NotifyMode: "changes"}
	out, err := maintenanceRun(cfg, "automatic")
	if err != nil {
		t.Fatalf("maintenanceRun: %v", err)
	}
	if ok, _ := out["ok"].(bool); !ok {
		t.Fatalf("result should be ok: %#v", out)
	}
	wantOrder := []string{"apt-update", "backup", "rc-update", "health", "mail"}
	if strings.Join(rec.order, ",") != strings.Join(wantOrder, ",") {
		t.Fatalf("order = %v, want %v", rec.order, wantOrder)
	}
	if !strings.Contains(rec.mailSub, "Roundcube 1.7.8") {
		t.Fatalf("mail subject missing Roundcube: %q", rec.mailSub)
	}
	last, _ := loadMaintenanceState()
	if last == nil || last.RC == nil || last.RC.Previous != "1.7.7" || last.RC.Installed != "1.7.8" || !last.RC.Changed {
		t.Fatalf("roundcube result wrong: %#v", last)
	}
	_, body := buildMaintenanceEmail(last, "")
	if !strings.Contains(body, "Roundcube: 1.7.7 → 1.7.8") {
		t.Fatalf("email body missing Roundcube: %s", body)
	}
}

func TestMaintenanceHTTPConfigEndpoint(t *testing.T) {
	preserveMaintenanceVars(t)
	applied := MaintenanceConfig{}
	maintenanceApplyTimer = func(cfg MaintenanceConfig) error {
		applied = cfg
		return nil
	}
	a := &Agent{jobs: newJobRunner()}

	body := `{"enabled":true,"time":"04:30","phpmyadmin_auto":false,"roundcube_auto":false,"notify_email":"admin@example.com","notify_mode":"always"}`
	rec := httptest.NewRecorder()
	a.handleMaintenanceConfig(rec, httptest.NewRequest(http.MethodPost, "/v1/system/maintenance/config", strings.NewReader(body)))
	if rec.Code != http.StatusOK {
		t.Fatalf("status = %d: %s", rec.Code, rec.Body.String())
	}
	var out map[string]any
	_ = json.Unmarshal(rec.Body.Bytes(), &out)
	if out["ok"] != true || out["timer_ok"] != true {
		t.Fatalf("response = %s", rec.Body.String())
	}
	saved := loadMaintenanceConfig()
	if saved.Time != "04:30" || saved.PhpMyAdminAuto || saved.RoundcubeAuto || saved.NotifyEmail != "admin@example.com" || saved.NotifyMode != "always" || !saved.Enabled {
		t.Fatalf("saved config wrong: %#v", saved)
	}
	if applied.Time != "04:30" {
		t.Fatalf("timer not updated: %#v", applied)
	}

	// érvénytelen időpont -> 400, a fájl nem változik
	rec = httptest.NewRecorder()
	a.handleMaintenanceConfig(rec, httptest.NewRequest(http.MethodPost, "/v1/system/maintenance/config", strings.NewReader(`{"enabled":true,"time":"99:99","phpmyadmin_auto":true,"notify_mode":"changes"}`)))
	if rec.Code != http.StatusBadRequest {
		t.Fatalf("invalid config status = %d", rec.Code)
	}
	if loadMaintenanceConfig().Time != "04:30" {
		t.Fatalf("invalid config must not be saved")
	}

	// GET info
	rec = httptest.NewRecorder()
	a.handleMaintenanceInfo(rec, httptest.NewRequest(http.MethodGet, "/v1/system/maintenance", nil))
	if rec.Code != http.StatusOK || !strings.Contains(rec.Body.String(), `"time":"04:30"`) {
		t.Fatalf("info = %d %s", rec.Code, rec.Body.String())
	}
	rec = httptest.NewRecorder()
	a.handleMaintenanceInfo(rec, httptest.NewRequest(http.MethodPost, "/v1/system/maintenance", nil))
	if rec.Code != http.StatusMethodNotAllowed {
		t.Fatalf("POST info status = %d", rec.Code)
	}
}

func TestMaintenanceTestEmailEndpoint(t *testing.T) {
	preserveMaintenanceVars(t)
	cfg := MaintenanceConfig{Enabled: true, Time: "03:30", PhpMyAdminAuto: true, NotifyMode: "changes"}
	if err := writeMaintenanceConfig(cfg); err != nil {
		t.Fatal(err)
	}
	a := &Agent{jobs: newJobRunner()}

	sentTo := ""
	maintSendMail = func(to, subject, textBody, htmlBody string) error {
		sentTo = to
		if subject != "DokyPanel teszt e-mail" || !strings.Contains(textBody, "teszt üzenet") || !strings.Contains(textBody, "Feladó:") {
			return errors.New("bad test mail content")
		}
		if !strings.Contains(htmlBody, "A levelezés beállítása működik") || !strings.Contains(htmlBody, "DokyPanel") {
			return errors.New("bad test mail HTML")
		}
		return nil
	}
	// cím nélkül
	rec := httptest.NewRecorder()
	a.handleMaintenanceTestEmail(rec, httptest.NewRequest(http.MethodPost, "/v1/system/maintenance/test-email", nil))
	if rec.Code != http.StatusOK || !strings.Contains(rec.Body.String(), `"ok":false`) {
		t.Fatalf("no address: %d %s", rec.Code, rec.Body.String())
	}
	// címmel
	cfg.NotifyEmail = "admin@example.com"
	_ = writeMaintenanceConfig(cfg)
	rec = httptest.NewRecorder()
	a.handleMaintenanceTestEmail(rec, httptest.NewRequest(http.MethodPost, "/v1/system/maintenance/test-email", nil))
	if rec.Code != http.StatusOK || !strings.Contains(rec.Body.String(), `"ok":true`) || sentTo != "admin@example.com" {
		t.Fatalf("test email: %d %s (%q)", rec.Code, rec.Body.String(), sentTo)
	}
	// SMTP hiba
	maintSendMail = func(to, subject, textBody, htmlBody string) error { return errors.New("kapcsolat megtagadva") }
	rec = httptest.NewRecorder()
	a.handleMaintenanceTestEmail(rec, httptest.NewRequest(http.MethodPost, "/v1/system/maintenance/test-email", nil))
	if rec.Code != http.StatusOK || !strings.Contains(rec.Body.String(), "kapcsolat megtagadva") {
		t.Fatalf("smtp failure: %d %s", rec.Code, rec.Body.String())
	}
}
