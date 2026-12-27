package main

import (
	"encoding/json"
	"fmt"
	"net"
	"net/http"
	"regexp"
	"sort"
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
	Editable  bool   `json:"editable"`
	IPv6      bool   `json:"ipv6"`
	Mode      string `json:"mode,omitempty"`
	Port      string `json:"port,omitempty"`
	Proto     string `json:"proto,omitempty"`
	Source    string `json:"source,omitempty"`
}

var ufwRuleRe = regexp.MustCompile(`^\[\s*(\d+)\]\s+(.+?)\s{2,}((?:ALLOW|DENY|LIMIT|REJECT)(?: (?:IN|OUT|FWD))?)\s+(.+?)\s*$`)
var portSpecRe = regexp.MustCompile(`^(\d{1,5})(?::(\d{1,5}))?$`)
var editableToRe = regexp.MustCompile(`^(\d{1,5}(?::\d{1,5})?)/(tcp|udp)$`)

// Injectable for unit tests.
var ufwRun = func(timeout time.Duration, args ...string) (string, error) {
	return runCmd(timeout, "ufw", args...)
}

var sshPortLookup = sshPort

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

func stripV6Suffix(s string) string {
	s = strings.TrimSpace(s)
	return strings.TrimSpace(strings.TrimSuffix(s, "(v6)"))
}

func validFirewallSource(s string) bool {
	if net.ParseIP(s) != nil {
		return true
	}
	_, _, err := net.ParseCIDR(s)
	return err == nil
}

// ruleIsSshProtection reports whether the rule allows SSH from anywhere (such a
// rule must never be deleted or replaced by a deny rule).
func ruleIsSshProtection(to, action, from string) bool {
	to = stripV6Suffix(to)
	from = stripV6Suffix(from)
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
	ssh := sshPortLookup()
	return start <= ssh && ssh <= end
}

func fillFirewallFields(rule *FirewallRule) {
	rawTo := strings.TrimSpace(rule.To)
	rawFrom := strings.TrimSpace(rule.From)
	rule.IPv6 = strings.HasSuffix(rawTo, "(v6)") || strings.HasSuffix(rawFrom, "(v6)")
	to := stripV6Suffix(rawTo)
	from := stripV6Suffix(rawFrom)

	rule.Source = ""
	if !strings.EqualFold(from, "Anywhere") {
		rule.Source = from
	}

	mode := ""
	act := strings.Fields(strings.ToUpper(rule.Action))
	if len(act) == 2 && act[1] == "IN" {
		switch act[0] {
		case "ALLOW", "LIMIT", "DENY":
			mode = strings.ToLower(act[0])
		}
	}
	rule.Mode = mode

	if m := editableToRe.FindStringSubmatch(to); m != nil {
		if _, _, ok := parsePortRange(m[1]); ok {
			rule.Port = m[1]
			rule.Proto = m[2]
		}
	}

	rule.Editable = !rule.Protected && rule.Mode != "" && rule.Port != "" && rule.Proto != "" &&
		(rule.Source == "" || validFirewallSource(rule.Source))
}

func firewallSnapshot() (enabled bool, rules []FirewallRule) {
	out, _ := ufwRun(10*time.Second, "status", "numbered")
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
		fillFirewallFields(&rule)
		rules = append(rules, rule)
	}
	return enabled, rules
}

// firewallLineSignature identifies a rule's semantic line (ignoring the "(v6)"
// marker and the rule number). The IPv4 and IPv6 variants share a signature.
func firewallLineSignature(rule FirewallRule) string {
	to := stripV6Suffix(rule.To)
	act := strings.Join(strings.Fields(strings.ToUpper(rule.Action)), " ")
	from := stripV6Suffix(rule.From)
	return to + "|" + act + "|" + from
}

func firewallLineKey(rule FirewallRule) string {
	return firewallLineSignature(rule) + "|v6=" + strconv.FormatBool(rule.IPv6)
}

func firewallExpectedRule(action, port, proto, from string) FirewallRule {
	to := port + "/" + proto
	if from != "" {
		return FirewallRule{To: to, Action: strings.ToUpper(action) + " IN", From: from, Mode: strings.ToLower(action), Port: port, Proto: proto, Source: from}
	}
	return FirewallRule{To: to, Action: strings.ToUpper(action) + " IN", From: "Anywhere", Mode: strings.ToLower(action), Port: port, Proto: proto}
}

type firewallParams struct {
	action string
	port   string
	proto  string
	from   string
	args   []string
	errMsg string
}

func parseFirewallParams(action, port, proto, from string) firewallParams {
	p := firewallParams{
		action: strings.ToLower(strings.TrimSpace(action)),
		port:   strings.TrimSpace(port),
		proto:  strings.ToLower(strings.TrimSpace(proto)),
		from:   strings.TrimSpace(from),
	}
	if p.action != "allow" && p.action != "deny" && p.action != "limit" {
		p.errMsg = "a művelet csak allow, deny vagy limit lehet"
		return p
	}
	if p.proto != "tcp" && p.proto != "udp" {
		p.errMsg = "a protokoll csak tcp vagy udp lehet"
		return p
	}
	start, end, ok := parsePortRange(p.port)
	if !ok {
		p.errMsg = "érvénytelen port vagy porttartomány (pl. 443 vagy 40110:40210)"
		return p
	}
	ssh := sshPortLookup()
	if p.action == "deny" && start <= ssh && ssh <= end {
		p.errMsg = fmt.Sprintf("az SSH portjának (%d) tiltása nem engedélyezett – ezzel kizárnád magadat a szerverről", ssh)
		return p
	}
	if p.from != "" && !validFirewallSource(p.from) {
		p.errMsg = "a forrás csak érvényes IP-cím vagy CIDR lehet (pl. 203.0.113.7 vagy 203.0.113.0/24)"
		return p
	}
	if p.from == "" {
		p.args = []string{p.action, p.port + "/" + p.proto}
	} else {
		p.args = []string{p.action, "from", p.from, "to", "any", "port", p.port, "proto", p.proto}
	}
	return p
}

func buildFirewallArgs(action, port, proto, from string) []string {
	if from == "" {
		return []string{action, port + "/" + proto}
	}
	return []string{action, "from", from, "to", "any", "port", port, "proto", proto}
}

func findFirewallRule(rules []FirewallRule, number int) *FirewallRule {
	for i := range rules {
		if rules[i].Number == number {
			return &rules[i]
		}
	}
	return nil
}

func (a *Agent) handleFirewallList(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodGet {
		writeJSONError(w, http.StatusMethodNotAllowed, "method not allowed")
		return
	}
	enabled, rules := firewallSnapshot()
	writeJSON(w, http.StatusOK, map[string]any{"ok": true, "enabled": enabled, "rules": rules, "ssh_port": sshPortLookup()})
}

func (a *Agent) handleFirewallAdd(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		writeJSONError(w, http.StatusMethodNotAllowed, "method not allowed")
		return
	}
	defer a.invalidateCaches()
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
	p := parseFirewallParams(req.Action, req.Port, req.Proto, req.From)
	if p.errMsg != "" {
		writeJSONError(w, http.StatusBadRequest, "%s", p.errMsg)
		return
	}
	a.logger.Printf("firewall add: ufw %s", strings.Join(p.args, " "))
	out, err := ufwRun(20*time.Second, p.args...)
	if err != nil {
		writeJSONError(w, http.StatusInternalServerError, "a szabály hozzáadása sikertelen: %s", lastLines(out, 4))
		return
	}
	writeJSON(w, http.StatusOK, map[string]any{"ok": true, "output": out})
}

// handleFirewallUpdate replaces an existing rule with a new definition. UFW has
// no in-place edit, so the new rule is added first and the old rule (plus its
// IPv4/IPv6 sibling line) is removed afterwards. On failure the old rule is
// restored.
func (a *Agent) handleFirewallUpdate(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		writeJSONError(w, http.StatusMethodNotAllowed, "method not allowed")
		return
	}
	defer a.invalidateCaches()
	var req struct {
		Number int    `json:"number"`
		Action string `json:"action"`
		Port   string `json:"port"`
		Proto  string `json:"proto"`
		From   string `json:"from"`
	}
	if err := json.NewDecoder(r.Body).Decode(&req); err != nil || req.Number < 1 {
		writeJSONError(w, http.StatusBadRequest, "hibás kérés")
		return
	}
	p := parseFirewallParams(req.Action, req.Port, req.Proto, req.From)
	if p.errMsg != "" {
		writeJSONError(w, http.StatusBadRequest, "%s", p.errMsg)
		return
	}

	_, before := firewallSnapshot()
	target := findFirewallRule(before, req.Number)
	if target == nil {
		writeJSONError(w, http.StatusNotFound, "a szabály nem található")
		return
	}
	if target.Protected {
		writeJSONError(w, http.StatusBadRequest, "az SSH-t mindenhonnan engedélyező szabály nem szerkeszthető a panelről")
		return
	}
	if !target.Editable {
		writeJSONError(w, http.StatusBadRequest, "ez a szabály a panelen nem szerkeszthető (csak port/protokoll alapú bejövő szabály)")
		return
	}
	old := *target
	oldSig := firewallLineSignature(old)

	// Find the IPv4/IPv6 sibling line of the same rule (UFW stores them separately).
	var pair *FirewallRule
	for i := range before {
		cand := before[i]
		if cand.Number != old.Number && firewallLineSignature(cand) == oldSig && cand.IPv6 != old.IPv6 {
			c := cand
			pair = &c
			break
		}
	}
	if pair != nil && pair.Protected {
		writeJSONError(w, http.StatusBadRequest, "az SSH-t mindenhonnan engedélyező szabály nem szerkeszthető a panelről")
		return
	}

	expected := firewallExpectedRule(p.action, p.port, p.proto, p.from)
	newSig := firewallLineSignature(expected)
	if newSig == oldSig {
		writeJSON(w, http.StatusOK, map[string]any{"ok": true, "unchanged": true})
		return
	}

	beforeCounts := map[string]int{}
	for _, rule := range before {
		beforeCounts[firewallLineKey(rule)]++
	}

	a.logger.Printf("firewall update #%d: %s -> ufw %s", old.Number, oldSig, strings.Join(p.args, " "))
	out, err := ufwRun(20*time.Second, p.args...)
	if err != nil {
		writeJSONError(w, http.StatusInternalServerError, "a szabály hozzáadása sikertelen: %s", lastLines(out, 4))
		return
	}

	_, afterAdd := firewallSnapshot()
	afterCounts := map[string]int{}
	for _, rule := range afterAdd {
		afterCounts[firewallLineKey(rule)]++
	}
	added := map[string]int{}
	newV4 := FirewallRule{To: expected.To, Action: expected.Action, From: expected.From, IPv6: false}
	newV6 := FirewallRule{To: expected.To + " (v6)", Action: expected.Action, From: expected.From + " (v6)", IPv6: true}
	for _, key := range []string{firewallLineKey(newV4), firewallLineKey(newV6)} {
		if d := afterCounts[key] - beforeCounts[key]; d > 0 {
			added[key] = d
		}
	}
	totalAdded := 0
	for _, n := range added {
		totalAdded += n
	}
	if totalAdded == 0 {
		// UFW skipped the add because an equivalent rule already exists. If it is
		// the target itself (different textual form only), nothing changed.
		hasNewSig := false
		for _, rule := range afterAdd {
			if firewallLineSignature(rule) == newSig {
				hasNewSig = true
				break
			}
		}
		if !hasNewSig {
			writeJSON(w, http.StatusOK, map[string]any{"ok": true, "unchanged": true})
			return
		}
	}

	// Delete the old rule line(s): target + its v4/v6 sibling.
	deleteKeys := []string{firewallLineKey(old)}
	if pair != nil {
		deleteKeys = append(deleteKeys, firewallLineKey(*pair))
	}
	deletedAny := false
	deleteErr := ""
	for _, key := range deleteKeys {
		_, snap := firewallSnapshot()
		var toDelete *FirewallRule
		for i := range snap {
			if firewallLineKey(snap[i]) == key {
				toDelete = &snap[i]
				break
			}
		}
		if toDelete == nil {
			continue
		}
		n := toDelete.Number
		dout, derr := ufwRun(20*time.Second, "--force", "delete", strconv.Itoa(n))
		if derr != nil {
			deleteErr = lastLines(dout, 4)
			if deleteErr == "" {
				deleteErr = derr.Error()
			}
			break
		}
		deletedAny = true
	}

	if deleteErr != "" {
		rollbackErr := rollbackFirewallUpdate(added, deletedAny, oldSig, buildFirewallArgs(old.Mode, old.Port, old.Proto, old.Source))
		if rollbackErr != "" {
			a.logger.Printf("firewall update rollback failed: %s", rollbackErr)
			writeJSONError(w, http.StatusInternalServerError, "a régi szabály törlése sikertelen (%s), és a visszaállítás sem sikerült teljesen (%s) – ellenőrizd a tűzfalszabályokat", deleteErr, rollbackErr)
			return
		}
		writeJSONError(w, http.StatusInternalServerError, "a régi szabály törlése sikertelen (%s), a módosítás visszaállítva", deleteErr)
		return
	}

	writeJSON(w, http.StatusOK, map[string]any{"ok": true, "unchanged": false})
}

// rollbackFirewallUpdate removes rules added by the failed update and restores
// the original rule when any of its lines had already been deleted.
func rollbackFirewallUpdate(added map[string]int, deletedAny bool, oldSig string, oldArgs []string) string {
	var problems []string
	for key, count := range added {
		for i := 0; i < count; i++ {
			_, snap := firewallSnapshot()
			var found *FirewallRule
			for j := range snap {
				if firewallLineKey(snap[j]) == key {
					found = &snap[j]
					break
				}
			}
			if found == nil {
				continue
			}
			n := found.Number
			if out, err := ufwRun(20*time.Second, "--force", "delete", strconv.Itoa(n)); err != nil {
				msg := lastLines(out, 3)
				if msg == "" {
					msg = err.Error()
				}
				problems = append(problems, "új szabály törlése: "+msg)
			}
		}
	}
	if deletedAny {
		// Remove any remaining line of the old signature, then re-add the old rule
		// (which recreates the v4/v6 pair if it had one).
		for {
			_, snap := firewallSnapshot()
			var found *FirewallRule
			for i := range snap {
				if firewallLineSignature(snap[i]) == oldSig {
					found = &snap[i]
					break
				}
			}
			if found == nil {
				break
			}
			n := found.Number
			if _, err := ufwRun(20*time.Second, "--force", "delete", strconv.Itoa(n)); err != nil {
				problems = append(problems, "régi szabály törlése a visszaállításhoz sikertelen")
				break
			}
		}
		if out, err := ufwRun(20*time.Second, oldArgs...); err != nil {
			msg := lastLines(out, 3)
			if msg == "" {
				msg = err.Error()
			}
			problems = append(problems, "régi szabály visszaállítása: "+msg)
		}
	}
	return strings.Join(problems, "; ")
}

func (a *Agent) handleFirewallDelete(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		writeJSONError(w, http.StatusMethodNotAllowed, "method not allowed")
		return
	}
	defer a.invalidateCaches()
	var req struct {
		Number int `json:"number"`
	}
	if err := json.NewDecoder(r.Body).Decode(&req); err != nil || req.Number < 1 {
		writeJSONError(w, http.StatusBadRequest, "hibás kérés")
		return
	}
	_, rules := firewallSnapshot()
	target := findFirewallRule(rules, req.Number)
	if target == nil {
		writeJSONError(w, http.StatusNotFound, "a szabály nem található")
		return
	}
	if target.Protected {
		writeJSONError(w, http.StatusBadRequest, "az SSH-t mindenhonnan engedélyező szabály nem törölhető a panelről")
		return
	}

	// Az UFW az IPv4-es és IPv6-os változatot külön tárolja; a törlés a párt
	// együtt kezeli, hogy ne maradjon „fél szabály”.
	old := *target
	oldSig := firewallLineSignature(old)
	numbers := []int{old.Number}
	for i := range rules {
		cand := rules[i]
		if cand.Number != old.Number && firewallLineSignature(cand) == oldSig && cand.IPv6 != old.IPv6 {
			if cand.Protected {
				writeJSONError(w, http.StatusBadRequest, "az SSH-t mindenhonnan engedélyező szabály nem törölhető a panelről")
				return
			}
			numbers = append(numbers, cand.Number)
			break
		}
	}
	sort.Sort(sort.Reverse(sort.IntSlice(numbers)))

	a.logger.Printf("firewall delete: #%d %s %s %s", old.Number, old.To, old.Action, old.From)
	deletedAny := false
	failMsg := ""
	for _, n := range numbers {
		out, err := ufwRun(20*time.Second, "--force", "delete", strconv.Itoa(n))
		if err != nil {
			failMsg = lastLines(out, 4)
			if failMsg == "" {
				failMsg = err.Error()
			}
			break
		}
		deletedAny = true
	}
	if failMsg != "" {
		if !deletedAny {
			writeJSONError(w, http.StatusInternalServerError, "a szabály törlése sikertelen: %s", failMsg)
			return
		}
		// Az egyik sor már törlődött: a régi szabály visszaállítása (ha a panel
		// által ismert formátumú). Előbb a megmaradt régi sorokat töröljük, hogy
		// ne keletkezzen dupla szabály.
		if old.Editable {
			for {
				_, snap := firewallSnapshot()
				var remaining *FirewallRule
				for i := range snap {
					if firewallLineSignature(snap[i]) == oldSig {
						remaining = &snap[i]
						break
					}
				}
				if remaining == nil {
					break
				}
				if _, err := ufwRun(20*time.Second, "--force", "delete", strconv.Itoa(remaining.Number)); err != nil {
					break
				}
			}
			if out, err := ufwRun(20*time.Second, buildFirewallArgs(old.Mode, old.Port, old.Proto, old.Source)...); err != nil {
				msg := lastLines(out, 3)
				if msg == "" {
					msg = err.Error()
				}
				writeJSONError(w, http.StatusInternalServerError, "a szabály törlése sikertelen (%s), és a visszaállítás sem sikerült (%s) – ellenőrizd a tűzfalszabályokat", failMsg, msg)
				return
			}
			writeJSONError(w, http.StatusInternalServerError, "a szabály törlése sikertelen (%s), a szabály visszaállítva", failMsg)
			return
		}
		writeJSONError(w, http.StatusInternalServerError, "a szabály törlése részben sikerült (%s), a visszaállítás nem lehetséges – ellenőrizd a tűzfalszabályokat", failMsg)
		return
	}
	writeJSON(w, http.StatusOK, map[string]any{"ok": true})
}
