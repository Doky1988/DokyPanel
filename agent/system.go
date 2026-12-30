package main

import (
	"net/http"
	"os"
	"strconv"
	"strings"
	"sync"
	"time"
)

var installedAtFile = "/var/lib/dokypanel/installed-at"

const systemCheckCacheTTL = 30 * time.Second

// A lassú rendszerellenőrző próbák külön goroutine-ban futnak, és a rendszerállapot
// oldal számára rövid ideig cache-eljük az összesített eredményt.
var (
	systemSSHConfigFn = sshEffectiveConfig
	systemUpdatesFn   = simulateUpgrades
	systemFirewallFn  = firewallSnapshot
	systemFail2banFn  = fail2banSummary
	systemBackupsFn   = listBackups
)

type UpdateInfo struct {
	Total    int      `json:"total"`
	Security int      `json:"security"`
	List     []string `json:"list"`
	HeldBack []string `json:"held_back"`
}

func readInstalledAt() string {
	b, err := os.ReadFile(installedAtFile)
	if err != nil {
		return ""
	}
	return strings.TrimSpace(string(b))
}

// parseSimulateOutput extracts pending upgrades and kept-back packages from `apt-get -s upgrade`.
func parseSimulateOutput(out string) UpdateInfo {
	updates := UpdateInfo{List: []string{}, HeldBack: []string{}}
	inHeld := false
	for _, line := range strings.Split(out, "\n") {
		if strings.HasPrefix(line, "The following packages have been kept back:") {
			inHeld = true
			rest := strings.TrimSpace(strings.TrimPrefix(line, "The following packages have been kept back:"))
			if rest != "" {
				updates.HeldBack = append(updates.HeldBack, strings.Fields(rest)...)
			}
			continue
		}
		if inHeld {
			if strings.HasPrefix(line, " ") || strings.HasPrefix(line, "\t") {
				updates.HeldBack = append(updates.HeldBack, strings.Fields(line)...)
				continue
			}
			inHeld = false
		}
		if !strings.HasPrefix(line, "Inst ") {
			continue
		}
		updates.Total++
		low := strings.ToLower(line)
		if strings.Contains(low, "security") {
			updates.Security++
		}
		if len(updates.List) < 30 {
			f := strings.Fields(line)
			entry := f[1]
			if i := strings.Index(line, "("); i >= 0 {
				rest := line[i+1:]
				if j := strings.Index(rest, " "); j > 0 {
					entry += " → " + rest[:j]
				}
			}
			updates.List = append(updates.List, entry)
		}
	}
	return updates
}

// simulateUpgrades runs `apt-get -s --with-new-pkgs upgrade` (no locks, no changes)
// and parses the result, matching what the actual package update will do.
func simulateUpgrades() (UpdateInfo, error) {
	out, err := runCmd(90*time.Second, "apt-get", "-s", "-o", "Debug::NoLocking=1", "--with-new-pkgs", "upgrade")
	if err != nil && out == "" {
		return UpdateInfo{List: []string{}, HeldBack: []string{}}, err
	}
	return parseSimulateOutput(out), nil
}

type Fail2banJail struct {
	Name        string `json:"name"`
	Banned      int    `json:"banned"`
	TotalBanned int    `json:"total_banned"`
}

func sshEffectiveConfig() map[string]string {
	ssh := map[string]string{}
	if out, err := runCmd(10*time.Second, "sshd", "-T"); err == nil {
		for _, line := range strings.Split(out, "\n") {
			f := strings.Fields(line)
			if len(f) >= 2 {
				switch f[0] {
				case "permitrootlogin", "passwordauthentication", "pubkeyauthentication", "permitemptypasswords":
					ssh[f[0]] = f[1]
				}
			}
		}
	}
	return ssh
}

// fail2banSummary reads the jail list and queries all jail counters in parallel,
// avoiding a sequence of separate Python startups per jail.
func fail2banSummary() ([]Fail2banJail, int) {
	jails := []Fail2banJail{}
	out, _ := runCmd(10*time.Second, "fail2ban-client", "status")
	names := []string{}
	for _, line := range strings.Split(out, "\n") {
		if !strings.Contains(line, "Jail list:") {
			continue
		}
		part := strings.SplitN(line, "Jail list:", 2)[1]
		for _, j := range strings.Split(part, ",") {
			if name := strings.TrimSpace(j); name != "" {
				names = append(names, name)
			}
		}
	}
	if len(names) == 0 {
		return jails, 0
	}
	jails = make([]Fail2banJail, len(names))
	var wg sync.WaitGroup
	for i, name := range names {
		jails[i].Name = name
		wg.Add(1)
		go func(idx int, name string) {
			defer wg.Done()
			so, err := runCmd(5*time.Second, "fail2ban-client", "status", name)
			if err != nil {
				return
			}
			jails[idx].Banned, jails[idx].TotalBanned = parseFail2banJailStatus(so)
		}(i, name)
	}
	wg.Wait()
	bannedTotal := 0
	for _, j := range jails {
		bannedTotal += j.Banned
	}
	return jails, bannedTotal
}

// A fail2ban-client faágas kimenetet ad, például:
// "   |- Currently banned:\t14". A címkét ezért a sorban bárhol keressük.
func parseFail2banJailStatus(out string) (banned, totalBanned int) {
	const bannedLabel = "Currently banned:"
	const totalLabel = "Total banned:"
	for _, line := range strings.Split(out, "\n") {
		line = strings.TrimSpace(line)
		if idx := strings.Index(line, bannedLabel); idx >= 0 {
			banned, _ = strconv.Atoi(strings.TrimSpace(line[idx+len(bannedLabel):]))
		}
		if idx := strings.Index(line, totalLabel); idx >= 0 {
			totalBanned, _ = strconv.Atoi(strings.TrimSpace(line[idx+len(totalLabel):]))
		}
	}
	return banned, totalBanned
}

func collectSystemCheck() map[string]any {
	res := map[string]any{
		"time":         time.Now().Format(time.RFC3339),
		"installed_at": readInstalledAt(),
	}
	_, rebootErr := os.Stat("/var/run/reboot-required")
	res["reboot_required"] = rebootErr == nil

	var (
		ssh         map[string]string
		updates     UpdateInfo
		fwEnabled   bool
		fwRules     []FirewallRule
		jails       []Fail2banJail
		bannedTotal int
		backups     []BackupManifest
	)
	var wg sync.WaitGroup
	wg.Add(5)
	go func() { defer wg.Done(); ssh = systemSSHConfigFn() }()
	go func() { defer wg.Done(); updates, _ = systemUpdatesFn() }()
	go func() { defer wg.Done(); fwEnabled, fwRules = systemFirewallFn() }()
	go func() { defer wg.Done(); jails, bannedTotal = systemFail2banFn() }()
	go func() { defer wg.Done(); backups = systemBackupsFn() }()
	wg.Wait()

	if ssh == nil {
		ssh = map[string]string{}
	}
	if updates.List == nil {
		updates.List = []string{}
	}
	if updates.HeldBack == nil {
		updates.HeldBack = []string{}
	}
	if jails == nil {
		jails = []Fail2banJail{}
	}
	res["ssh"] = ssh
	res["updates"] = updates
	res["firewall"] = map[string]any{"enabled": fwEnabled, "rules": len(fwRules)}
	res["fail2ban"] = map[string]any{"jails": jails, "banned": bannedTotal}
	last := ""
	if len(backups) > 0 {
		last = backups[0].CreatedAt
	}
	res["backups"] = map[string]any{"count": len(backups), "last": last}
	return res
}

func (a *Agent) systemCheck(force bool) map[string]any {
	a.checkMu.Lock()
	defer a.checkMu.Unlock()
	if !force && time.Now().Before(a.checkExpires) && a.checkCache != nil {
		return a.checkCache
	}
	data := collectSystemCheck()
	a.checkCache = data
	a.checkExpires = time.Now().Add(systemCheckCacheTTL)
	return data
}

func (a *Agent) handleSystemCheck(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodGet {
		writeJSONError(w, http.StatusMethodNotAllowed, "method not allowed")
		return
	}
	refresh := r.URL.Query().Get("refresh")
	force := refresh == "1" || refresh == "true"
	writeJSON(w, http.StatusOK, a.systemCheck(force))
}
