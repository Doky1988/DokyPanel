package main

import (
	"encoding/json"
	"net"
	"net/http"
	"regexp"
	"strconv"
	"strings"
	"time"
)

type FirewallRule struct {
	Number    int    `json:"number"`
	To        string `json:"to"`
	Action    string `json:"action"`
	From      string `json:"from"`
	Protected bool   `json:"protected"`
}

var ufwRuleRe = regexp.MustCompile(`^\[\s*(\d+)\]\s+(.+?)\s{2,}((?:ALLOW|DENY|LIMIT|REJECT)(?: (?:IN|OUT|FWD))?)\s+(.+?)\s*$`)
var portSpecRe = regexp.MustCompile(`^(\d{1,5})(?::(\d{1,5}))?$`)

func sshPort() int {
	out, err := runCmd(5*time.Second, "sshd", "-T")
	if err == nil {
		for _, line := range strings.Split(out, "\n") {
			if strings.HasPrefix(strings.ToLower(line), "port ") {
				if p, err := strconv.Atoi(strings.TrimSpace(strings.TrimPrefix(line, "port "))); err == nil && p > 0 && p < 65536 {
					return p
				}
			}
		}
	}
	return 22
}

func parsePortRange(spec string) (int, int, bool) {
	m := portSpecRe.FindStringSubmatch(strings.TrimSpace(spec))
	if m == nil {
		return 0, 0, false
	}
	start, err := strconv.Atoi(m[1])
	if err != nil || start < 1 || start > 65535 {
		return 0, 0, false
	}
	end := start
	if m[2] != "" {
		end, err = strconv.Atoi(m[2])
		if err != nil || end < 1 || end > 65535 || end < start {
			return 0, 0, false
		}
	}
	return start, end, true
}

// ruleIsSshProtection reports whether the rule allows SSH from anywhere (such a
// rule must never be deleted or replaced by a deny rule).
func ruleIsSshProtection(to, action, from string) bool {
	clean := func(s string) string {
		s = strings.TrimSpace(s)
		s = strings.TrimSuffix(s, "(v6)")
		return strings.TrimSpace(s)
	}
	to = clean(to)
	from = clean(from)
	act := strings.ToUpper(action)
	if !strings.Contains(act, "ALLOW") && !strings.Contains(act, "LIMIT") {
		return false
	}
	if from != "Anywhere" {
		return false
	}
	portPart := to
	if i := strings.Index(to, " "); i >= 0 {
		portPart = to[:i]
	}
	portPart = strings.TrimSuffix(portPart, "/tcp")
	portPart = strings.TrimSuffix(portPart, "/udp")
	start, end, ok := parsePortRange(portPart)
	if !ok {
		return false
	}
	ssh := sshPort()
	return start <= ssh && ssh <= end
}

func firewallSnapshot() (enabled bool, rules []FirewallRule) {
	out, _ := runCmd(10*time.Second, "ufw", "status", "numbered")
	rules = []FirewallRule{}
	for _, line := range strings.Split(out, "\n") {
		line = strings.TrimRight(line, "\r")
		if strings.HasPrefix(line, "Status:") {
			enabled = strings.Contains(line, "active")
			continue
		}
		m := ufwRuleRe.FindStringSubmatch(line)
		if m == nil {
			continue
		}
		num, _ := strconv.Atoi(m[1])
		rule := FirewallRule{Number: num, To: strings.TrimSpace(m[2]), Action: strings.TrimSpace(m[3]), From: strings.TrimSpace(m[4])}
		rule.Protected = ruleIsSshProtection(rule.To, rule.Action, rule.From)
		rules = append(rules, rule)
	}
	return enabled, rules
}

func (a *Agent) handleFirewallList(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodGet {
		writeJSONError(w, http.StatusMethodNotAllowed, "method not allowed")
		return
	}
	enabled, rules := firewallSnapshot()
	writeJSON(w, http.StatusOK, map[string]any{"ok": true, "enabled": enabled, "rules": rules, "ssh_port": sshPort()})
}

func (a *Agent) handleFirewallAdd(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		writeJSONError(w, http.StatusMethodNotAllowed, "method not allowed")
		return
	}
	var req struct {
		Action string `json:"action"`
		Port   string `json:"port"`
		Proto  string `json:"proto"`
		From   string `json:"from"`
	}
	if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
		writeJSONError(w, http.StatusBadRequest, "hibás kérés")
		return
	}
	req.Action = strings.ToLower(strings.TrimSpace(req.Action))
	req.Proto = strings.ToLower(strings.TrimSpace(req.Proto))
	req.Port = strings.TrimSpace(req.Port)
	req.From = strings.TrimSpace(req.From)
	if req.Action != "allow" && req.Action != "deny" && req.Action != "limit" {
		writeJSONError(w, http.StatusBadRequest, "a művelet csak allow, deny vagy limit lehet")
		return
	}
	if req.Proto != "tcp" && req.Proto != "udp" {
		writeJSONError(w, http.StatusBadRequest, "a protokoll csak tcp vagy udp lehet")
		return
	}
	start, end, ok := parsePortRange(req.Port)
	if !ok {
		writeJSONError(w, http.StatusBadRequest, "érvénytelen port vagy porttartomány (pl. 443 vagy 40110:40210)")
		return
	}
	ssh := sshPort()
	if req.Action == "deny" && start <= ssh && ssh <= end {
		writeJSONError(w, http.StatusBadRequest, "az SSH portjának (%d) tiltása nem engedélyezett – ezzel kizárnád magadat a szerverről", ssh)
		return
	}
	if req.From != "" {
		if net.ParseIP(req.From) == nil {
			if _, _, err := net.ParseCIDR(req.From); err != nil {
				writeJSONError(w, http.StatusBadRequest, "a forrás csak érvényes IP-cím vagy CIDR lehet (pl. 203.0.113.7 vagy 203.0.113.0/24)")
				return
			}
		}
		// Guard against locking out SSH from the current admin source: denying SSH from a range is refused.
		if req.Action == "deny" && start <= ssh && ssh <= end {
			writeJSONError(w, http.StatusBadRequest, "az SSH tiltása nem engedélyezett")
			return
		}
	}

	var args []string
	if req.From == "" {
		args = []string{req.Action, req.Port + "/" + req.Proto}
	} else {
		args = []string{req.Action, "from", req.From, "to", "any", "port", req.Port, "proto", req.Proto}
	}
	a.logger.Printf("firewall add: ufw %s", strings.Join(args, " "))
	out, err := runCmd(20*time.Second, "ufw", args...)
	if err != nil {
		writeJSONError(w, http.StatusInternalServerError, "a szabály hozzáadása sikertelen: %s", lastLines(out, 4))
		return
	}
	writeJSON(w, http.StatusOK, map[string]any{"ok": true, "output": out})
}

func (a *Agent) handleFirewallDelete(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		writeJSONError(w, http.StatusMethodNotAllowed, "method not allowed")
		return
	}
	var req struct {
		Number int `json:"number"`
	}
	if err := json.NewDecoder(r.Body).Decode(&req); err != nil || req.Number < 1 {
		writeJSONError(w, http.StatusBadRequest, "hibás kérés")
		return
	}
	_, rules := firewallSnapshot()
	var target *FirewallRule
	for i := range rules {
		if rules[i].Number == req.Number {
			target = &rules[i]
			break
		}
	}
	if target == nil {
		writeJSONError(w, http.StatusNotFound, "a szabály nem található")
		return
	}
	if target.Protected {
		writeJSONError(w, http.StatusBadRequest, "az SSH-t mindenhonnan engedélyező szabály nem törölhető a panelről")
		return
	}
	a.logger.Printf("firewall delete: #%d %s %s %s", target.Number, target.To, target.Action, target.From)
	out, err := runCmd(20*time.Second, "ufw", "--force", "delete", strconv.Itoa(target.Number))
	if err != nil {
		writeJSONError(w, http.StatusInternalServerError, "a szabály törlése sikertelen: %s", lastLines(out, 4))
		return
	}
	writeJSON(w, http.StatusOK, map[string]any{"ok": true})
}
