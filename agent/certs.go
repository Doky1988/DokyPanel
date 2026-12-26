package main

import (
	"crypto/x509"
	"encoding/pem"
	"net/http"
	"os"
	"path/filepath"
	"sort"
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
