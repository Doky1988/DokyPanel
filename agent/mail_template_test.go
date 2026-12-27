package main

import (
	"encoding/base64"
	"io"
	"mime"
	"mime/multipart"
	"net/mail"
	"os"
	"regexp"
	"strings"
	"testing"
	"time"
)

func decodeBase64Part(t *testing.T, r io.Reader) string {
	t.Helper()
	b, err := io.ReadAll(base64.NewDecoder(base64.StdEncoding, r))
	if err != nil {
		t.Fatalf("base64 decode: %v", err)
	}
	return string(b)
}

func TestBuildMimeMessageMultipart(t *testing.T) {
	now := time.Date(2026, 12, 28, 0, 13, 34, 0, time.FixedZone("CET", 3600))
	msg := buildMimeMessage(
		"dokypanel@example.com",
		"admin@example.com",
		"DokyPanel teszt e-mail – árvíztűrő",
		"Plain teszt üzenet\nmásodik sor",
		"<!doctype html><html><body><p>HTML teszt</p></body></html>",
		now,
	)

	if strings.Contains(msg, "Auto-Submitted") {
		t.Fatalf("Auto-Submitted must not be present:\n%s", msg)
	}
	if strings.Count(msg, "\n") != strings.Count(msg, "\r\n") {
		t.Fatalf("message must use CRLF line endings")
	}
	parsed, err := mail.ReadMessage(strings.NewReader(msg))
	if err != nil {
		t.Fatalf("ReadMessage: %v", err)
	}
	if got := parsed.Header.Get("From"); got != "DokyPanel <dokypanel@example.com>" {
		t.Fatalf("From = %q", got)
	}
	if got := parsed.Header.Get("To"); got != "<admin@example.com>" {
		t.Fatalf("To = %q", got)
	}
	dec := new(mime.WordDecoder)
	subj, err := dec.DecodeHeader(parsed.Header.Get("Subject"))
	if err != nil {
		t.Fatalf("decode subject: %v", err)
	}
	if subj != "DokyPanel teszt e-mail – árvíztűrő" {
		t.Fatalf("Subject = %q", subj)
	}
	if parsed.Header.Get("Date") == "" {
		t.Fatalf("Date missing")
	}
	mid := parsed.Header.Get("Message-Id")
	if !regexp.MustCompile(`^<\d+\.[0-9a-f]+@example\.com>$`).MatchString(mid) {
		t.Fatalf("Message-Id = %q", mid)
	}
	if parsed.Header.Get("MIME-Version") != "1.0" {
		t.Fatalf("MIME-Version = %q", parsed.Header.Get("MIME-Version"))
	}
	if parsed.Header.Get("X-Auto-Response-Suppress") != "All" {
		t.Fatalf("X-Auto-Response-Suppress = %q", parsed.Header.Get("X-Auto-Response-Suppress"))
	}
	mediaType, params, err := mime.ParseMediaType(parsed.Header.Get("Content-Type"))
	if err != nil || mediaType != "multipart/alternative" || params["boundary"] == "" {
		t.Fatalf("Content-Type = %q (%v)", parsed.Header.Get("Content-Type"), err)
	}

	mr := multipart.NewReader(parsed.Body, params["boundary"])
	part, err := mr.NextPart()
	if err != nil {
		t.Fatalf("first part: %v", err)
	}
	if part.Header.Get("Content-Type") != "text/plain; charset=UTF-8" || part.Header.Get("Content-Transfer-Encoding") != "base64" {
		t.Fatalf("text part headers: %v", part.Header)
	}
	if got := decodeBase64Part(t, part); got != "Plain teszt üzenet\r\nmásodik sor" {
		t.Fatalf("text part = %q", got)
	}
	part, err = mr.NextPart()
	if err != nil {
		t.Fatalf("second part: %v", err)
	}
	if part.Header.Get("Content-Type") != "text/html; charset=UTF-8" || part.Header.Get("Content-Transfer-Encoding") != "base64" {
		t.Fatalf("html part headers: %v", part.Header)
	}
	if got := decodeBase64Part(t, part); got != "<!doctype html><html><body><p>HTML teszt</p></body></html>" {
		t.Fatalf("html part = %q", got)
	}
	if _, err := mr.NextPart(); err != io.EOF {
		t.Fatalf("expected EOF after two parts, got %v", err)
	}
}

func TestBuildMimeMessagePlainFallbackAndHeaderSanitizing(t *testing.T) {
	now := time.Date(2026, 12, 28, 0, 13, 34, 0, time.UTC)
	msg := buildMimeMessage("a@example.com", "to@example.com\r\nBcc: evil@example.com", "Subj\r\nX-Evil: 1", "Csak szöveg\n", "", now)
	if strings.Contains(msg, "\r\nBcc:") || strings.Contains(msg, "\r\nX-Evil:") || strings.Contains(msg, "\r\nCc:") {
		t.Fatalf("header injection allowed:\n%s", msg)
	}
	parsed, err := mail.ReadMessage(strings.NewReader(msg))
	if err != nil {
		t.Fatalf("ReadMessage: %v", err)
	}
	if parsed.Header.Get("Bcc") != "" || parsed.Header.Get("X-Evil") != "" {
		t.Fatalf("unexpected injected headers: %v", parsed.Header)
	}
	mediaType, params, err := mime.ParseMediaType(parsed.Header.Get("Content-Type"))
	if err != nil || mediaType != "text/plain" {
		t.Fatalf("Content-Type = %q (%v)", parsed.Header.Get("Content-Type"), err)
	}
	if !strings.HasPrefix(parsed.Header.Get("Content-Type"), "text/plain; charset=UTF-8") || len(params) == 0 {
		t.Fatalf("text content type = %q", parsed.Header.Get("Content-Type"))
	}
	if got := decodeBase64Part(t, parsed.Body); got != "Csak szöveg\r\n" {
		t.Fatalf("body = %q", got)
	}
}

func TestMaintenanceEmailHTML(t *testing.T) {
	preserveMaintenanceVars(t)
	_ = os.WriteFile(panelEnvFile, []byte("DOKYPANEL_SERVER_HOSTNAME=example.com\nDOKYPANEL_PANEL_HOST=server.example.com\n"), 0644)

	base := MaintenanceResult{
		ID: "20261227-033000", Started: "2026-12-27T03:30:00+01:00", Finished: "2026-12-27T03:30:25+01:00",
		Trigger: "automatic", OK: true, DurationSec: 25, BackupID: "20261227-033000",
		Upgraded: []string{"php8.4-fpm 8.4.29-1 → 8.4.30-1", "<b>fontos</b> & <script>x</script>"}, UpgradedCount: 2,
		PMA:     &MaintenancePMA{Previous: "5.2.3", Installed: "5.2.4", Changed: true},
		Health:  &HealthReport{OK: true, ServicesActive: 9, ServicesTotal: 9},
		LogPath: "/var/log/dokypanel/updates/run.log",
	}
	subj, textBody, htmlBody := buildMaintenanceEmailParts(&base, "https://server.example.com/karbantartas")
	if !strings.Contains(subj, "kész") {
		t.Fatalf("subject = %q", subj)
	}
	if !strings.Contains(textBody, "DokyPanel automatikus karbantartás") {
		t.Fatalf("plain fallback missing content: %q", textBody)
	}
	for _, want := range []string{
		"<!doctype html>", `<html lang="hu">`, "DokyPanel", "Server Control",
		"Rendben", "A karbantartás elkészült", "9/9", "szolgáltatás aktív",
		"php8.4-fpm 8.4.29-1 → 8.4.30-1", "phpMyAdmin", "5.2.3 → 5.2.4",
		"https://server.example.com/karbantartas", "Karbantartás megnyitása",
		"Rendszerértesítés", "20261227-033000", "/var/log/dokypanel/updates/run.log",
	} {
		if !strings.Contains(htmlBody, want) {
			t.Errorf("HTML missing %q", want)
		}
	}
	if strings.Contains(htmlBody, "<script>x</script>") || strings.Contains(htmlBody, "<b>fontos</b>") {
		t.Fatalf("HTML must escape dynamic content")
	}
	if !strings.Contains(htmlBody, "&lt;script&gt;x&lt;/script&gt;") {
		t.Fatalf("escaped package content missing")
	}
	for _, forbidden := range []string{"<script", "<img", "<link", "url(http", "http://"} {
		if strings.Contains(strings.ToLower(htmlBody), forbidden) {
			t.Errorf("HTML contains forbidden external/active content %q", forbidden)
		}
	}

	// Hiba állapot
	failed := MaintenanceResult{ID: "y", OK: false, Error: "az apt-get upgrade sikertelen", Trigger: "manual", Health: &HealthReport{OK: true}}
	_, _, html := buildMaintenanceEmailParts(&failed, "")
	for _, want := range []string{"HIBA", "A karbantartás hibával fejeződött be", "az apt-get upgrade sikertelen", "Kézi indítás"} {
		if !strings.Contains(html, want) {
			t.Errorf("failure HTML missing %q", want)
		}
	}
	if strings.Contains(html, "Karbantartás megnyitása") {
		t.Errorf("button should be hidden without panel URL")
	}

	// Figyelmeztetés (egészségügyi probléma)
	bad := MaintenanceResult{ID: "z", OK: true, Health: &HealthReport{OK: false, Problems: []string{"nem aktív szolgáltatás: Apache (apache2)"}}, Problems: []string{"nem aktív szolgáltatás: Apache (apache2)"}}
	_, _, html = buildMaintenanceEmailParts(&bad, "")
	for _, want := range []string{"Figyelmeztetés", "A karbantartás figyelmeztetéssel zárult", "Probléma az ellenőrzés során", "nem aktív szolgáltatás: Apache (apache2)"} {
		if !strings.Contains(html, want) {
			t.Errorf("warning HTML missing %q", want)
		}
	}

	// Újraindítás szükséges
	reboot := base
	reboot.RebootRequired = true
	_, _, html = buildMaintenanceEmailParts(&reboot, "")
	for _, want := range []string{"Újraindítás szükséges", "A szerver nem indul újra magától"} {
		if !strings.Contains(html, want) {
			t.Errorf("reboot HTML missing %q", want)
		}
	}
}

func TestTestEmailParts(t *testing.T) {
	preserveMaintenanceVars(t)
	_ = os.WriteFile(panelEnvFile, []byte("DOKYPANEL_SERVER_HOSTNAME=example.com\nDOKYPANEL_PANEL_HOST=server.example.com\n"), 0644)

	subject, textBody, htmlBody := buildTestEmailParts("https://server.example.com/karbantartas")
	if subject != "DokyPanel teszt e-mail" {
		t.Fatalf("subject = %q", subject)
	}
	for _, want := range []string{"teszt üzenet", "dokypanel@example.com", "https://server.example.com/karbantartas"} {
		if !strings.Contains(textBody, want) {
			t.Errorf("test text missing %q", want)
		}
	}
	for _, want := range []string{
		"<!doctype html>", "A levelezés beállítása működik", "Működik",
		"dokypanel@example.com", "DokyPanel", "Mi történik ezután?",
		"Karbantartás megnyitása", "Rendszerértesítés",
	} {
		if !strings.Contains(htmlBody, want) {
			t.Errorf("test HTML missing %q", want)
		}
	}
	for _, forbidden := range []string{"<script", "<img", "<link", "http://"} {
		if strings.Contains(strings.ToLower(htmlBody), forbidden) {
			t.Errorf("test HTML contains forbidden content %q", forbidden)
		}
	}
}
