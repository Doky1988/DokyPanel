package main

import (
	"net/http"
	"os"
	"strconv"
	"strings"
	"time"
)

type UpdateInfo struct {
	Total    int      `json:"total"`
	Security int      `json:"security"`
	List     []string `json:"list"`
}

type Fail2banJail struct {
	Name        string `json:"name"`
	Banned      int    `json:"banned"`
	TotalBanned int    `json:"total_banned"`
}

func (a *Agent) handleSystemCheck(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodGet {
		writeJSONError(w, http.StatusMethodNotAllowed, "method not allowed")
		return
	}

	res := map[string]any{}
	res["time"] = time.Now().Format(time.RFC3339)

	_, rebootErr := os.Stat("/var/run/reboot-required")
	res["reboot_required"] = rebootErr == nil

	// SSH effective configuration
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
	res["ssh"] = ssh

	// Pending package updates (simulation, no lock needed)
	updates := UpdateInfo{List: []string{}}
	if out, err := runCmd(90*time.Second, "apt-get", "-s", "-o", "Debug::NoLocking=1", "upgrade"); err == nil {
		for _, line := range strings.Split(out, "\n") {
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
	}
	res["updates"] = updates

	// Firewall summary
	fwEnabled, rules := firewallSnapshot()
	res["firewall"] = map[string]any{"enabled": fwEnabled, "rules": len(rules)}

	// fail2ban summary
	jails := []Fail2banJail{}
	bannedTotal := 0
	if out, err := runCmd(10*time.Second, "fail2ban-client", "status"); err == nil {
		for _, line := range strings.Split(out, "\n") {
			if !strings.Contains(line, "Jail list:") {
				continue
			}
			part := strings.SplitN(line, "Jail list:", 2)[1]
			for _, j := range strings.Split(part, ",") {
				name := strings.TrimSpace(j)
				if name == "" {
					continue
				}
				jail := Fail2banJail{Name: name}
				if so, err := runCmd(5*time.Second, "fail2ban-client", "status", name); err == nil {
					for _, sl := range strings.Split(so, "\n") {
						sl = strings.TrimSpace(sl)
						if strings.HasPrefix(sl, "Currently banned:") {
							jail.Banned, _ = strconv.Atoi(strings.TrimSpace(strings.TrimPrefix(sl, "Currently banned:")))
						}
						if strings.HasPrefix(sl, "Total banned:") {
							jail.TotalBanned, _ = strconv.Atoi(strings.TrimSpace(strings.TrimPrefix(sl, "Total banned:")))
						}
					}
				}
				bannedTotal += jail.Banned
				jails = append(jails, jail)
			}
		}
	}
	res["fail2ban"] = map[string]any{"jails": jails, "banned": bannedTotal}

	backups := listBackups()
	last := ""
	if len(backups) > 0 {
		last = backups[0].CreatedAt
	}
	res["backups"] = map[string]any{"count": len(backups), "last": last}

	writeJSON(w, http.StatusOK, res)
}
