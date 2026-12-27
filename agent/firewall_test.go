package main

import (
	"encoding/json"
	"fmt"
	"io"
	"log"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
	"time"
)

type fwLine struct {
	To     string // base, without " (v6)"
	Action string // pl. "ALLOW IN"
	From   string // base, without " (v6)"
	V6     bool
}

type fakeUFW struct {
	rules        []fwLine
	failAdd      bool
	failDeleteAt int // 1-based delete call that fails (0 = soha)
	deleteCalls  int
	addCalls     int
}

func (f *fakeUFW) combined() []fwLine {
	var out []fwLine
	for _, r := range f.rules {
		if !r.V6 {
			out = append(out, r)
		}
	}
	for _, r := range f.rules {
		if r.V6 {
			out = append(out, r)
		}
	}
	return out
}

func (f *fakeUFW) has(to, action, from string, v6 bool) bool {
	for _, r := range f.rules {
		if r.To == to && r.Action == action && r.From == from && r.V6 == v6 {
			return true
		}
	}
	return false
}

func (f *fakeUFW) run(timeout time.Duration, args ...string) (string, error) {
	if len(args) >= 2 && args[0] == "status" && args[1] == "numbered" {
		var b strings.Builder
		b.WriteString("Status: active\n\n     To                         Action      From\n     --                         ------      ----\n")
		for i, r := range f.combined() {
			to := r.To
			from := r.From
			if r.V6 {
				to += " (v6)"
				if from == "Anywhere" {
					from += " (v6)"
				}
			}
			fmt.Fprintf(&b, "[%2d] %-26s %-11s %s\n", i+1, to, r.Action, from)
		}
		return b.String(), nil
	}
	if len(args) >= 2 && args[0] == "--force" && args[1] == "delete" {
		f.deleteCalls++
		if f.failDeleteAt > 0 && f.deleteCalls == f.failDeleteAt {
			return "ERROR: delete failed", fmt.Errorf("exit status 1")
		}
		var n int
		fmt.Sscanf(args[2], "%d", &n)
		all := f.combined()
		if n < 1 || n > len(all) {
			return "ERROR: invalid rule number", fmt.Errorf("exit status 1")
		}
		del := all[n-1]
		for i, r := range f.rules {
			if r == del {
				f.rules = append(f.rules[:i], f.rules[i+1:]...)
				break
			}
		}
		return "Rule deleted", nil
	}

	// ufw <action> ... (add)
	f.addCalls++
	if f.failAdd {
		return "ERROR: add failed", fmt.Errorf("exit status 1")
	}
	action := strings.ToUpper(args[0]) + " IN"
	var port, proto, from string
	if len(args) == 2 && strings.Contains(args[1], "/") {
		parts := strings.SplitN(args[1], "/", 2)
		port, proto, from = parts[0], parts[1], ""
	} else if len(args) == 9 && args[1] == "from" {
		from, port, proto = args[2], args[6], args[8]
	} else {
		return "ERROR: unexpected args", fmt.Errorf("exit status 1")
	}
	to := port + "/" + proto
	addOne := func(v6 bool) {
		storedFrom := from
		if storedFrom == "" {
			storedFrom = "Anywhere"
		}
		if f.has(to, action, storedFrom, v6) {
			return
		}
		line := fwLine{To: to, Action: action, From: storedFrom, V6: v6}
		if v6 {
			f.rules = append(f.rules, line)
			return
		}
		idx := 0
		for i, r := range f.rules {
			if !r.V6 {
				idx = i + 1
			}
		}
		f.rules = append(f.rules, fwLine{})
		copy(f.rules[idx+1:], f.rules[idx:])
		f.rules[idx] = line
	}
	if from == "" {
		addOne(false)
		addOne(true)
	} else if strings.Contains(from, ":") {
		addOne(true)
	} else {
		addOne(false)
	}
	return "Rules updated", nil
}

func preserveFirewallVars(t *testing.T) {
	t.Helper()
	oldUFW, oldSSH := ufwRun, sshPortLookup
	t.Cleanup(func() { ufwRun, sshPortLookup = oldUFW, oldSSH })
	sshPortLookup = func() int { return 22 }
}

func newTestAgent() *Agent {
	return &Agent{logger: log.New(io.Discard, "", 0)}
}

func defaultFakeUFW() *fakeUFW {
	return &fakeUFW{rules: []fwLine{
		{To: "22/tcp", Action: "ALLOW IN", From: "Anywhere"},
		{To: "443/tcp", Action: "ALLOW IN", From: "Anywhere"},
		{To: "22/tcp", Action: "ALLOW IN", From: "Anywhere", V6: true},
		{To: "443/tcp", Action: "ALLOW IN", From: "Anywhere", V6: true},
	}}
}

func doFirewallRequest(t *testing.T, a *Agent, body any, path string) (*httptest.ResponseRecorder, map[string]any) {
	t.Helper()
	data, _ := json.Marshal(body)
	req := httptest.NewRequest(http.MethodPost, path, strings.NewReader(string(data)))
	rec := httptest.NewRecorder()
	a.handleFirewallUpdate(rec, req)
	var resp map[string]any
	_ = json.Unmarshal(rec.Body.Bytes(), &resp)
	return rec, resp
}

func TestFirewallSnapshotParsesEditableFieldsAndProtectsSsh(t *testing.T) {
	preserveFirewallVars(t)
	f := &fakeUFW{rules: []fwLine{
		{To: "22/tcp", Action: "ALLOW IN", From: "Anywhere"},
		{To: "8443/tcp", Action: "LIMIT IN", From: "203.0.113.0/24"},
		{To: "22/tcp", Action: "ALLOW IN", From: "Anywhere", V6: true},
		{To: "8445/tcp", Action: "ALLOW IN", From: "2001:db8::/32", V6: true},
		{To: "443", Action: "ALLOW IN", From: "Anywhere"},
	}}
	ufwRun = f.run

	enabled, rules := firewallSnapshot()
	if !enabled || len(rules) != 5 {
		t.Fatalf("enabled=%v rules=%d", enabled, len(rules))
	}
	if !rules[0].Protected || rules[0].Editable {
		t.Errorf("ssh v4 must be protected and not editable: %#v", rules[0])
	}
	if !rules[3].Protected {
		t.Errorf("ssh v6 must be protected: %#v", rules[3])
	}
	r := rules[1]
	if r.Editable != true || r.Port != "8443" || r.Proto != "tcp" || r.Mode != "limit" || r.Source != "203.0.113.0/24" || r.IPv6 {
		t.Errorf("unexpected fields: %#v", r)
	}
	r = rules[4]
	if !r.Editable || !r.IPv6 || r.Port != "8445" || r.Proto != "tcp" || r.Source != "2001:db8::/32" {
		t.Errorf("unexpected IPv6 rule fields: %#v", r)
	}
	if rules[2].Editable {
		t.Errorf("proto nélküli szabály ne legyen szerkeszthető: %#v", rules[2])
	}
}

func TestFirewallUpdateReplacesRuleAndIpv6Pair(t *testing.T) {
	preserveFirewallVars(t)
	f := defaultFakeUFW()
	ufwRun = f.run

	rec, resp := doFirewallRequest(t, newTestAgent(), map[string]any{
		"number": 2, "action": "limit", "port": "8443", "proto": "tcp", "from": "",
	}, "/v1/firewall/update")
	if rec.Code != http.StatusOK || resp["unchanged"] != false {
		t.Fatalf("code=%d resp=%v", rec.Code, resp)
	}
	if f.has("443/tcp", "ALLOW IN", "Anywhere", false) || f.has("443/tcp", "ALLOW IN", "Anywhere", true) {
		t.Errorf("old rule and v6 pair must be gone: %#v", f.rules)
	}
	if !f.has("8443/tcp", "LIMIT IN", "Anywhere", false) || !f.has("8443/tcp", "LIMIT IN", "Anywhere", true) {
		t.Errorf("new rule must exist on v4 and v6: %#v", f.rules)
	}
	if !f.has("22/tcp", "ALLOW IN", "Anywhere", false) || !f.has("22/tcp", "ALLOW IN", "Anywhere", true) {
		t.Errorf("ssh rules must be untouched: %#v", f.rules)
	}
}

func TestFirewallUpdateRefusesProtectedSshAndDenySsh(t *testing.T) {
	preserveFirewallVars(t)
	f := defaultFakeUFW()
	ufwRun = f.run

	rec, _ := doFirewallRequest(t, newTestAgent(), map[string]any{
		"number": 1, "action": "limit", "port": "22", "proto": "tcp", "from": "",
	}, "/v1/firewall/update")
	if rec.Code != http.StatusBadRequest {
		t.Fatalf("protected rule: code=%d", rec.Code)
	}
	rec, _ = doFirewallRequest(t, newTestAgent(), map[string]any{
		"number": 2, "action": "deny", "port": "22", "proto": "tcp", "from": "",
	}, "/v1/firewall/update")
	if rec.Code != http.StatusBadRequest {
		t.Fatalf("deny ssh: code=%d", rec.Code)
	}
	if f.addCalls != 0 || f.deleteCalls != 0 {
		t.Errorf("no ufw change expected: add=%d delete=%d", f.addCalls, f.deleteCalls)
	}
}

func TestFirewallUpdateUnchangedIsNoop(t *testing.T) {
	preserveFirewallVars(t)
	f := defaultFakeUFW()
	ufwRun = f.run

	rec, resp := doFirewallRequest(t, newTestAgent(), map[string]any{
		"number": 2, "action": "allow", "port": "443", "proto": "tcp", "from": "",
	}, "/v1/firewall/update")
	if rec.Code != http.StatusOK || resp["unchanged"] != true {
		t.Fatalf("code=%d resp=%v", rec.Code, resp)
	}
	if f.addCalls != 0 || f.deleteCalls != 0 {
		t.Errorf("unchanged update must not call ufw: add=%d delete=%d", f.addCalls, f.deleteCalls)
	}
}

func TestFirewallUpdateSourceNarrowsToSingleIpv4Line(t *testing.T) {
	preserveFirewallVars(t)
	f := defaultFakeUFW()
	ufwRun = f.run

	rec, _ := doFirewallRequest(t, newTestAgent(), map[string]any{
		"number": 2, "action": "allow", "port": "443", "proto": "tcp", "from": "203.0.113.0/24",
	}, "/v1/firewall/update")
	if rec.Code != http.StatusOK {
		t.Fatalf("code=%d body=%s", rec.Code, rec.Body.String())
	}
	if len(f.rules) != 3 {
		t.Fatalf("expected 3 rules (ssh v4+v6, 443 from CIDR), got %#v", f.rules)
	}
	if !f.has("443/tcp", "ALLOW IN", "203.0.113.0/24", false) || f.has("443/tcp", "ALLOW IN", "203.0.113.0/24", true) {
		t.Errorf("sourced rule must exist only on v4: %#v", f.rules)
	}
}

func TestFirewallUpdateAddFailureLeavesOldRule(t *testing.T) {
	preserveFirewallVars(t)
	f := defaultFakeUFW()
	f.failAdd = true
	ufwRun = f.run

	rec, _ := doFirewallRequest(t, newTestAgent(), map[string]any{
		"number": 2, "action": "allow", "port": "8443", "proto": "tcp", "from": "",
	}, "/v1/firewall/update")
	if rec.Code != http.StatusInternalServerError {
		t.Fatalf("code=%d", rec.Code)
	}
	if f.deleteCalls != 0 {
		t.Errorf("delete must not run after failed add")
	}
	if !f.has("443/tcp", "ALLOW IN", "Anywhere", false) || !f.has("443/tcp", "ALLOW IN", "Anywhere", true) {
		t.Errorf("old rule must stay intact: %#v", f.rules)
	}
}

func TestFirewallUpdateDeleteFailureRollsBack(t *testing.T) {
	preserveFirewallVars(t)
	f := defaultFakeUFW()
	f.failDeleteAt = 2 // az első törlés (v4) sikerül, a v6 pár törlése elbukik
	ufwRun = f.run

	rec, _ := doFirewallRequest(t, newTestAgent(), map[string]any{
		"number": 2, "action": "allow", "port": "8443", "proto": "tcp", "from": "",
	}, "/v1/firewall/update")
	if rec.Code != http.StatusInternalServerError {
		t.Fatalf("code=%d", rec.Code)
	}
	if strings.Contains(rec.Body.String(), "visszaállítva") == false {
		t.Errorf("expected rollback message, got %s", rec.Body.String())
	}
	if f.has("8443/tcp", "LIMIT IN", "Anywhere", false) || f.has("8443/tcp", "LIMIT IN", "Anywhere", true) ||
		f.has("8443/tcp", "ALLOW IN", "Anywhere", false) || f.has("8443/tcp", "ALLOW IN", "Anywhere", true) {
		t.Errorf("new rules must be removed on rollback: %#v", f.rules)
	}
	if !f.has("443/tcp", "ALLOW IN", "Anywhere", false) || !f.has("443/tcp", "ALLOW IN", "Anywhere", true) {
		t.Errorf("old rule must be restored on both protocols: %#v", f.rules)
	}
	if !f.has("22/tcp", "ALLOW IN", "Anywhere", false) || !f.has("22/tcp", "ALLOW IN", "Anywhere", true) {
		t.Errorf("ssh rules must be intact: %#v", f.rules)
	}
}

func TestFirewallUpdateRejectsNonEditableRuleAndBadInput(t *testing.T) {
	preserveFirewallVars(t)
	f := &fakeUFW{rules: []fwLine{{To: "Anywhere", Action: "ALLOW IN", From: "Anywhere"}}}
	ufwRun = f.run

	rec, _ := doFirewallRequest(t, newTestAgent(), map[string]any{
		"number": 1, "action": "allow", "port": "8443", "proto": "tcp", "from": "",
	}, "/v1/firewall/update")
	if rec.Code != http.StatusBadRequest {
		t.Fatalf("non-editable: code=%d", rec.Code)
	}
	rec, _ = doFirewallRequest(t, newTestAgent(), map[string]any{
		"number": 1, "action": "allow", "port": "abc", "proto": "tcp", "from": "",
	}, "/v1/firewall/update")
	if rec.Code != http.StatusBadRequest {
		t.Fatalf("bad port: code=%d", rec.Code)
	}
	rec, _ = doFirewallRequest(t, newTestAgent(), map[string]any{
		"number": 1, "action": "allow", "port": "8443", "proto": "tcp", "from": "nem-ip",
	}, "/v1/firewall/update")
	if rec.Code != http.StatusBadRequest {
		t.Fatalf("bad source: code=%d", rec.Code)
	}
	rec, _ = doFirewallRequest(t, newTestAgent(), map[string]any{
		"number": 99, "action": "allow", "port": "8443", "proto": "tcp", "from": "",
	}, "/v1/firewall/update")
	if rec.Code != http.StatusNotFound {
		t.Fatalf("missing rule: code=%d", rec.Code)
	}
}

func doFirewallDeleteRequest(t *testing.T, a *Agent, number int) (*httptest.ResponseRecorder, map[string]any) {
	t.Helper()
	data, _ := json.Marshal(map[string]any{"number": number})
	req := httptest.NewRequest(http.MethodPost, "/v1/firewall/delete", strings.NewReader(string(data)))
	rec := httptest.NewRecorder()
	a.handleFirewallDelete(rec, req)
	var resp map[string]any
	_ = json.Unmarshal(rec.Body.Bytes(), &resp)
	return rec, resp
}

func TestFirewallDeleteRemovesIpv6PairAndProtectsSsh(t *testing.T) {
	preserveFirewallVars(t)
	f := defaultFakeUFW()
	ufwRun = f.run
	a := newTestAgent()

	rec, _ := doFirewallDeleteRequest(t, a, 1)
	if rec.Code != http.StatusBadRequest {
		t.Fatalf("protected delete: code=%d", rec.Code)
	}
	if f.deleteCalls != 0 {
		t.Fatalf("protected delete must not call ufw")
	}

	rec, _ = doFirewallDeleteRequest(t, a, 2)
	if rec.Code != http.StatusOK {
		t.Fatalf("delete: code=%d body=%s", rec.Code, rec.Body.String())
	}
	if f.has("443/tcp", "ALLOW IN", "Anywhere", false) || f.has("443/tcp", "ALLOW IN", "Anywhere", true) {
		t.Errorf("both v4 and v6 rule lines must be gone: %#v", f.rules)
	}
	if !f.has("22/tcp", "ALLOW IN", "Anywhere", false) || !f.has("22/tcp", "ALLOW IN", "Anywhere", true) {
		t.Errorf("ssh rules must stay: %#v", f.rules)
	}
}

func TestFirewallDeleteFailureRollsBackThePair(t *testing.T) {
	preserveFirewallVars(t)
	f := defaultFakeUFW()
	f.failDeleteAt = 2 // v6 törlés sikeres, v4 törlés elbukik
	ufwRun = f.run

	rec, _ := doFirewallDeleteRequest(t, newTestAgent(), 2)
	if rec.Code != http.StatusInternalServerError {
		t.Fatalf("code=%d", rec.Code)
	}
	if !strings.Contains(rec.Body.String(), "visszaállítva") {
		t.Errorf("expected rollback message, got %s", rec.Body.String())
	}
	if !f.has("443/tcp", "ALLOW IN", "Anywhere", false) || !f.has("443/tcp", "ALLOW IN", "Anywhere", true) {
		t.Errorf("old rule pair must be restored: %#v", f.rules)
	}
	if !f.has("22/tcp", "ALLOW IN", "Anywhere", false) || !f.has("22/tcp", "ALLOW IN", "Anywhere", true) {
		t.Errorf("ssh rules must stay: %#v", f.rules)
	}
}

func TestFirewallDeleteWorksForNonEditableRule(t *testing.T) {
	preserveFirewallVars(t)
	f := &fakeUFW{rules: []fwLine{{To: "443", Action: "ALLOW IN", From: "Anywhere"}}}
	ufwRun = f.run

	rec, _ := doFirewallDeleteRequest(t, newTestAgent(), 1)
	if rec.Code != http.StatusOK {
		t.Fatalf("code=%d body=%s", rec.Code, rec.Body.String())
	}
	if len(f.rules) != 0 {
		t.Errorf("rule must be deleted: %#v", f.rules)
	}
}
