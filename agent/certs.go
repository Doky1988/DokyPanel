package main

import (
	"crypto/x509"
	"encoding/json"
	"encoding/pem"
	"net/http"
	"os"
	"path/filepath"
	"sort"
	"strings"
	"time"
)

// CertInfo describes a certificate managed by certbot (Let's Encrypt).
type CertInfo struct {
	Name      string   `json:"name"`
	Domains   []string `json:"domains"`
	Issuer    string   `json:"issuer"`
	NotBefore string   `json:"not_before"`
	NotAfter  string   `json:"not_after"`
	DaysLeft  int      `json:"days_left"`
	Valid     bool     `json:"valid"`
}

const letsEncryptLiveDir = "/etc/letsencrypt/live"

func (a *Agent) handleCerts(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodGet {
		writeJSON(w, http.StatusMethodNotAllowed, map[string]any{"error": "method not allowed"})
		return
	}
	out := make([]CertInfo, 0)
	entries, err := os.ReadDir(letsEncryptLiveDir)
	if err != nil {
		writeJSON(w, http.StatusOK, map[string]any{"certs": out})
		return
	}
	now := time.Now()
	for _, e := range entries {
		if !e.IsDir() || e.Name() == "README" {
			continue
		}
		pemPath := filepath.Join(letsEncryptLiveDir, e.Name(), "cert.pem")
		// filepath.Join cleans the path; the directory entry name is safe.
		raw, err := os.ReadFile(pemPath)
		if err != nil {
			continue
		}
		block, _ := pem.Decode(raw)
		if block == nil {
			continue
		}
		cert, err := x509.ParseCertificate(block.Bytes)
		if err != nil {
			continue
		}
		domains := append([]string{}, cert.DNSNames...)
		if len(domains) == 0 && cert.Subject.CommonName != "" {
			domains = []string{cert.Subject.CommonName}
		}
		days := int(cert.NotAfter.Sub(now).Hours() / 24)
		out = append(out, CertInfo{
			Name:      e.Name(),
			Domains:   domains,
			Issuer:    cert.Issuer.CommonName,
			NotBefore: cert.NotBefore.UTC().Format(time.RFC3339),
			NotAfter:  cert.NotAfter.UTC().Format(time.RFC3339),
			DaysLeft:  days,
			Valid:     now.After(cert.NotBefore) && now.Before(cert.NotAfter),
		})
	}
	sort.Slice(out, func(i, j int) bool { return out[i].Name < out[j].Name })
	writeJSON(w, http.StatusOK, map[string]any{"certs": out})
}

// handleCertIssue requests (or renews) a Let's Encrypt certificate using the
// HTTP-01 webroot challenge served from /var/lib/acme.
func (a *Agent) handleCertIssue(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		writeJSONError(w, http.StatusMethodNotAllowed, "method not allowed")
		return
	}
	var req struct {
		Domain   string   `json:"domain"`
		Aliases  []string `json:"aliases"`
		CertName string   `json:"cert_name"`
	}
	if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
		writeJSONError(w, http.StatusBadRequest, "hibás kérés")
		return
	}
	req.Domain = strings.ToLower(strings.TrimSpace(req.Domain))
	if !validDomain(req.Domain) {
		writeJSONError(w, http.StatusBadRequest, "érvénytelen domain")
		return
	}
	certName := strings.TrimSpace(req.CertName)
	if certName == "" {
		certName = req.Domain
	}
	if !validCertName(certName) {
		writeJSONError(w, http.StatusBadRequest, "érvénytelen tanúsítványnév")
		return
	}
	args := []string{"certonly", "--webroot", "-w", acmeWebroot,
		"-d", req.Domain, "--cert-name", certName}
	if certName == "dokypanel-ftp" {
		// A ProFTPD TLSRSACertificateFile beállításához RSA kulcs kell.
		args = append(args, "--key-type", "rsa")
	}
	args = append(args, "--non-interactive", "--agree-tos", "--register-unsafely-without-email", "--keep-until-expiring")
	seen := map[string]bool{req.Domain: true}
	for _, alias := range req.Aliases {
		alias = strings.ToLower(strings.TrimSpace(alias))
		if alias == "" || seen[alias] {
			continue
		}
		if !validDomain(alias) {
			writeJSONError(w, http.StatusBadRequest, "érvénytelen alias domain: %s", alias)
			return
		}
		seen[alias] = true
		args = append(args, "-d", alias)
	}
	a.logger.Printf("cert issue: %s (cert: %s, aliases: %d)", req.Domain, certName, len(seen)-1)
	// A certbot hosszan futhat: közben ne törjön ki egy korábban ütemezett
	// PHP-FPM reload a panelt kiszolgáló kérés alatt.
	a.pauseReloads()
	defer a.resumeReloads()
	out, err := runCmd(180*time.Second, "certbot", args...)
	resp := map[string]any{"ok": err == nil, "output": lastLines(out, 12)}
	if err != nil {
		resp["error"] = "A tanúsítvány igénylése sikertelen. Ellenőrizd, hogy a domain A rekordja erre a szerverre mutat-e, és hogy a 80-as port elérhető-e."
		writeJSON(w, http.StatusOK, resp)
		return
	}
	writeJSON(w, http.StatusOK, resp)
}
