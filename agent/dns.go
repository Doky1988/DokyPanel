package main

import (
	"encoding/json"
	"fmt"
	"net"
	"net/http"
	"os"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"time"
)

const (
	dnsZonesDir  = "/var/lib/dokypanel/dns"
	dnsBindDir   = "/etc/bind/zones"
	dnsZonesConf = "/etc/bind/dokypanel-zones.conf"
)

var (
	dnsNameRe = regexp.MustCompile(`^(@|\*|(\*\.)?[a-z0-9_]([a-z0-9_-]{0,61}[a-z0-9_])?(\.[a-z0-9_]([a-z0-9_-]{0,61}[a-z0-9_])?)*)$`)
	hostRe    = regexp.MustCompile(`^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*\.$`)
	caaRe     = regexp.MustCompile(`^(0|128)\s+(issue|issuewild|iodef)\s+"[^"]+"$`)
)

type DNSRecord struct {
	Name     string `json:"name"`
	Type     string `json:"type"`
	Content  string `json:"content"`
	TTL      int    `json:"ttl"`
	Priority *int   `json:"priority"`
}

type DNSZoneReq struct {
	Domain      string      `json:"domain"`
	Records     []DNSRecord `json:"records"`
	Nameservers []string    `json:"nameservers"`
}

func normalizeHost(h string) (string, bool) {
	h = strings.ToLower(strings.TrimSpace(h))
	if h == "" {
		return "", false
	}
	if !strings.HasSuffix(h, ".") {
		h += "."
	}
	if len(h) > 254 || !hostRe.MatchString(h) {
		return "", false
	}
	return h, true
}

func normalizeLabel(name string) (string, bool) {
	name = strings.ToLower(strings.TrimSpace(name))
	if name == "" || name == "@" {
		return "@", true
	}
	name = strings.TrimSuffix(name, ".")
	if !dnsNameRe.MatchString(name) {
		return "", false
	}
	return name, true
}

// txtChunks formats a TXT value as one or more quoted strings of max 255 bytes.
func txtChunks(value string) (string, error) {
	value = strings.TrimSpace(value)
	if len(value) >= 2 && strings.HasPrefix(value, `"`) && strings.HasSuffix(value, `"`) {
		value = value[1 : len(value)-1]
	}
	if value == "" {
		return "", fmt.Errorf("üres TXT érték")
	}
	if len(value) > 2048 {
		return "", fmt.Errorf("a TXT érték túl hosszú")
	}
	for _, r := range value {
		if r < 32 || r == 127 {
			return "", fmt.Errorf("a TXT érték vezérlőkaraktert tartalmaz")
		}
	}
	var parts []string
	for len(value) > 0 {
		n := 250
		if len(value) < n {
			n = len(value)
		}
		// do not split a multi-byte UTF-8 rune
		for n > 0 && n < len(value) && value[n]&0xC0 == 0x80 {
			n--
		}
		chunk := value[:n]
		chunk = strings.ReplaceAll(chunk, `\`, `\\`)
		chunk = strings.ReplaceAll(chunk, `"`, `\"`)
		parts = append(parts, `"`+chunk+`"`)
		value = value[n:]
	}
	return strings.Join(parts, " "), nil
}

func formatRecord(r DNSRecord) (string, error) {
	name, ok := normalizeLabel(r.Name)
	if !ok {
		return "", fmt.Errorf("érvénytelen rekord név: %s", r.Name)
	}
	ttl := r.TTL
	if ttl == 0 {
		ttl = 300
	}
	if ttl < 30 || ttl > 86400 {
		return "", fmt.Errorf("a TTL 30 és 86400 között legyen")
	}
	typ := strings.ToUpper(strings.TrimSpace(r.Type))
	content := strings.TrimSpace(r.Content)
	if content == "" {
		return "", fmt.Errorf("üres rekord érték")
	}
	if len(content) > 2048 || strings.ContainsAny(content, "\r\n") {
		return "", fmt.Errorf("érvénytelen rekord érték")
	}

	switch typ {
	case "A":
		ip := net.ParseIP(content)
		if ip == nil || ip.To4() == nil {
			return "", fmt.Errorf("érvénytelen IPv4 cím: %s", content)
		}
		return fmt.Sprintf("%s %d IN A %s", name, ttl, ip.To4().String()), nil
	case "AAAA":
		ip := net.ParseIP(content)
		if ip == nil || ip.To4() != nil {
			return "", fmt.Errorf("érvénytelen IPv6 cím: %s", content)
		}
		return fmt.Sprintf("%s %d IN AAAA %s", name, ttl, ip.String()), nil
	case "CNAME", "NS":
		h, ok := normalizeHost(content)
		if !ok {
			return "", fmt.Errorf("érvénytelen cél hosztnév: %s", content)
		}
		return fmt.Sprintf("%s %d IN %s %s", name, ttl, typ, h), nil
	case "MX":
		if r.Priority == nil || *r.Priority < 0 || *r.Priority > 65535 {
			return "", fmt.Errorf("az MX rekordhoz prioritás (0-65535) szükséges")
		}
		h, ok := normalizeHost(content)
		if !ok {
			return "", fmt.Errorf("érvénytelen MX cél hosztnév: %s", content)
		}
		return fmt.Sprintf("%s %d IN MX %d %s", name, ttl, *r.Priority, h), nil
	case "TXT", "SPF", "DKIM", "DMARC":
		chunks, err := txtChunks(content)
		if err != nil {
			return "", err
		}
		return fmt.Sprintf("%s %d IN TXT %s", name, ttl, chunks), nil
	case "CAA":
		fields := strings.Fields(content)
		if len(fields) == 3 && !strings.HasPrefix(fields[2], `"`) {
			fallback := fmt.Sprintf("%s %s %s", fields[0], fields[1], fields[2])
			if !strings.Contains(fields[2], " ") && len(fields[2]) < 200 && !strings.ContainsAny(fields[2], `"'`) {
				content = fmt.Sprintf("%s %s \"%s\"", fields[0], fields[1], fields[2])
			} else {
				content = fallback
			}
		}
		if !caaRe.MatchString(content) {
			return "", fmt.Errorf("érvénytelen CAA érték (pl. 0 issue letsencrypt.org)")
		}
		return fmt.Sprintf("%s %d IN CAA %s", name, ttl, content), nil
	default:
		return "", fmt.Errorf("nem támogatott rekord típus: %s", typ)
	}
}

// buildZoneFile validates the records and builds the complete zone file.
func buildZoneFile(domain string, records []DNSRecord, nameservers []string, serial uint32) (string, error) {
	if len(nameservers) == 0 {
		nameservers = []string{"ns1." + domain + ".", "ns2." + domain + "."}
	}
	var ns []string
	for _, n := range nameservers {
		h, ok := normalizeHost(n)
		if !ok {
			return "", fmt.Errorf("érvénytelen névkiszolgáló: %s", n)
		}
		ns = append(ns, h)
	}

	var lines []string
	seenCNAME := map[string]bool{}
	hasCNAME := map[string]bool{}
	seen := map[string]bool{}
	typeSet := map[string]map[string]bool{}

	// First pass: normalize, detect conflicts.
	for _, r := range records {
		name, ok := normalizeLabel(r.Name)
		if !ok {
			return "", fmt.Errorf("érvénytelen rekord név: %s", r.Name)
		}
		typ := strings.ToUpper(strings.TrimSpace(r.Type))
		if typ == "SPF" || typ == "DKIM" || typ == "DMARC" {
			typ = "TXT"
		}
		if _, ok := typeSet[name]; !ok {
			typeSet[name] = map[string]bool{}
		}
		typeSet[name][typ] = true
		switch typ {
		case "A", "AAAA", "CNAME", "MX", "NS", "TXT", "CAA":
		default:
			return "", fmt.Errorf("nem támogatott rekord típus: %s", r.Type)
		}
		if typ == "CNAME" {
			if seenCNAME[name] {
				return "", fmt.Errorf("egy névhez csak egy CNAME rekord tartozhat: %s", name)
			}
			seenCNAME[name] = true
			hasCNAME[name] = true
		}
	}
	for name := range hasCNAME {
		if len(typeSet[name]) > 1 {
			return "", fmt.Errorf("a(z) %s névhez CNAME mellett más rekord nem adható", name)
		}
	}

	for _, r := range records {
		line, err := formatRecord(r)
		if err != nil {
			return "", err
		}
		if seen[line] {
			continue // silently skip duplicates
		}
		seen[line] = true
		lines = append(lines, line)
	}

	primary := ns[0]
	hostmaster := "hostmaster." + domain + "."
	var b strings.Builder
	fmt.Fprintf(&b, "; DokyPanel által generált zóna: %s\n", domain)
	fmt.Fprintf(&b, "$TTL 300\n")
	fmt.Fprintf(&b, "@ IN SOA %s %s (\n", primary, hostmaster)
	fmt.Fprintf(&b, "    %d ; serial\n", serial)
	fmt.Fprintf(&b, "    7200 ; refresh\n    900 ; retry\n    1209600 ; expire\n    300 ; minimum\n)\n")
	for _, n := range ns {
		fmt.Fprintf(&b, "@ IN NS %s\n", n)
	}
	for _, l := range lines {
		b.WriteString(l)
		b.WriteByte('\n')
	}
	return b.String(), nil
}

func dnsZoneListPath() string { return filepath.Join(dnsZonesDir, "zones.list") }

func readZoneList() []string {
	data, err := os.ReadFile(dnsZoneListPath())
	if err != nil {
		return nil
	}
	var out []string
	for _, line := range strings.Split(string(data), "\n") {
		line = strings.TrimSpace(line)
		if line != "" && validDomain(line) {
			out = append(out, line)
		}
	}
	return out
}

func writeZonesConf(domains []string) error {
	var b strings.Builder
	b.WriteString("// DokyPanel által generált zónák – ne szerkeszd kézzel.\n")
	for _, d := range domains {
		fmt.Fprintf(&b, "zone \"%s\" {\n    type primary;\n    file \"%s/db.%s\";\n};\n", d, dnsBindDir, d)
	}
	return writeFile(dnsZonesConf, []byte(b.String()), 0644)
}

func zoneSerial(domain string) uint32 {
	path := filepath.Join(dnsZonesDir, domain+".serial")
	now := uint32(time.Now().Unix())
	if data, err := os.ReadFile(path); err == nil {
		if prev, err := strconv.ParseUint(strings.TrimSpace(string(data)), 10, 32); err == nil {
			if uint32(prev)+1 > now {
				return uint32(prev) + 1
			}
		}
	}
	return now
}

func saveZoneSerial(domain string, serial uint32) {
	_ = os.WriteFile(filepath.Join(dnsZonesDir, domain+".serial"), []byte(strconv.FormatUint(uint64(serial), 10)+"\n"), 0600)
}

func (a *Agent) handleDNSApply(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		writeJSONError(w, http.StatusMethodNotAllowed, "method not allowed")
		return
	}
	var req DNSZoneReq
	if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
		writeJSONError(w, http.StatusBadRequest, "hibás kérés")
		return
	}
	req.Domain = strings.ToLower(strings.TrimSpace(req.Domain))
	if !validDomain(req.Domain) {
		writeJSONError(w, http.StatusBadRequest, "érvénytelen zóna név")
		return
	}
	if len(req.Records) > 500 {
		writeJSONError(w, http.StatusBadRequest, "túl sok rekord (max. 500)")
		return
	}
	serial := zoneSerial(req.Domain)
	zoneText, err := buildZoneFile(req.Domain, req.Records, req.Nameservers, serial)
	if err != nil {
		writeJSONError(w, http.StatusBadRequest, "%s", err.Error())
		return
	}

	zoneFile := filepath.Join(dnsBindDir, "db."+req.Domain)
	tmpFile := filepath.Join(dnsBindDir, ".db."+req.Domain+".tmp")
	if err := writeFile(tmpFile, []byte(zoneText), 0644); err != nil {
		writeJSONError(w, http.StatusInternalServerError, "a zónafájl írása sikertelen: %v", err)
		return
	}
	if out, err := runCmd(20*time.Second, "named-checkzone", req.Domain, tmpFile); err != nil {
		_ = os.Remove(tmpFile)
		writeJSONError(w, http.StatusUnprocessableEntity, "zóna hiba: %s", lastLines(out, 6))
		return
	}

	bZone := backupFile(zoneFile)
	bConf := backupFile(dnsZonesConf)
	bList := backupFile(dnsZoneListPath())
	_ = os.Chown(tmpFile, 0, lookupBindGID())
	_ = os.Chmod(tmpFile, 0644)
	if err := os.Rename(tmpFile, zoneFile); err != nil {
		_ = os.Remove(tmpFile)
		writeJSONError(w, http.StatusInternalServerError, "a zónafájl aktiválása sikertelen: %v", err)
		return
	}

	domains := readZoneList()
	found := false
	for _, d := range domains {
		if d == req.Domain {
			found = true
		}
	}
	if !found {
		domains = append(domains, req.Domain)
	}
	listData := strings.Join(domains, "\n") + "\n"
	restore := func() {
		bZone.restore()
		bConf.restore()
		bList.restore()
	}
	if err := writeFile(dnsZoneListPath(), []byte(listData), 0644); err != nil {
		restore()
		writeJSONError(w, http.StatusInternalServerError, "a zónalista írása sikertelen: %v", err)
		return
	}
	if err := writeZonesConf(domains); err != nil {
		restore()
		writeJSONError(w, http.StatusInternalServerError, "a BIND konfiguráció írása sikertelen: %v", err)
		return
	}
	if out, err := runCmd(20*time.Second, "named-checkconf"); err != nil {
		restore()
		writeJSONError(w, http.StatusUnprocessableEntity, "BIND konfiguráció hiba: %s", lastLines(out, 6))
		return
	}
	if out, err := runCmd(20*time.Second, "systemctl", "reload", "named"); err != nil {
		restore()
		_, _ = runCmd(20*time.Second, "systemctl", "reload", "named")
		writeJSONError(w, http.StatusInternalServerError, "BIND újratöltés sikertelen: %s", lastLines(out, 6))
		return
	}
	saveZoneSerial(req.Domain, serial)
	a.logger.Printf("dns apply: %s (%d records, serial %d)", req.Domain, len(req.Records), serial)

	writeJSON(w, http.StatusOK, map[string]any{"ok": true, "serial": serial})
}

func (a *Agent) handleDNSDelete(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		writeJSONError(w, http.StatusMethodNotAllowed, "method not allowed")
		return
	}
	var req struct {
		Domain string `json:"domain"`
	}
	if err := json.NewDecoder(r.Body).Decode(&req); err != nil || !validDomain(strings.ToLower(strings.TrimSpace(req.Domain))) {
		writeJSONError(w, http.StatusBadRequest, "érvénytelen zóna név")
		return
	}
	req.Domain = strings.ToLower(strings.TrimSpace(req.Domain))
	a.logger.Printf("dns delete: %s", req.Domain)

	bConf := backupFile(dnsZonesConf)
	bList := backupFile(dnsZoneListPath())
	var domains []string
	for _, d := range readZoneList() {
		if d != req.Domain {
			domains = append(domains, d)
		}
	}
	listData := ""
	if len(domains) > 0 {
		listData = strings.Join(domains, "\n") + "\n"
	}
	if err := writeFile(dnsZoneListPath(), []byte(listData), 0644); err != nil {
		writeJSONError(w, http.StatusInternalServerError, "a zónalista írása sikertelen: %v", err)
		return
	}
	if err := writeZonesConf(domains); err != nil {
		bConf.restore()
		bList.restore()
		writeJSONError(w, http.StatusInternalServerError, "a BIND konfiguráció írása sikertelen: %v", err)
		return
	}
	if out, err := runCmd(20*time.Second, "named-checkconf"); err != nil {
		bConf.restore()
		bList.restore()
		writeJSONError(w, http.StatusUnprocessableEntity, "BIND konfiguráció hiba: %s", lastLines(out, 6))
		return
	}
	_ = removeIfExists(filepath.Join(dnsBindDir, "db."+req.Domain))
	_ = removeIfExists(filepath.Join(dnsZonesDir, req.Domain+".serial"))
	if out, err := runCmd(20*time.Second, "systemctl", "reload", "named"); err != nil {
		writeJSONError(w, http.StatusInternalServerError, "BIND újratöltés sikertelen: %s", lastLines(out, 6))
		return
	}
	writeJSON(w, http.StatusOK, map[string]any{"ok": true})
}

func lookupBindGID() int {
	if g, err := lookupGroupGID("bind"); err == nil {
		return g
	}
	return 0
}
