package main

import (
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"
)

func TestStarterPageHTMLIsBrandedAndSelfContained(t *testing.T) {
	oldEnv := panelEnvFile
	t.Cleanup(func() { panelEnvFile = oldEnv })
	panelEnvFile = filepath.Join(t.TempDir(), "panel.env")
	_ = os.WriteFile(panelEnvFile, []byte("DOKYPANEL_PANEL_HOST=panel.example.com\n"), 0644)

	page := starterPageHTML("pelda.hu")

	for _, want := range []string{
		"<!doctype html>", `<html lang="hu">`, `<meta name="viewport"`,
		`<title>pelda.hu – DokyPanel</title>`, "DokyPanel", "Webtárhely",
		"A weboldal elkészült", `<h1>pelda.hu</h1>`, "public/",
		"FTP/FTPS", "HTTPS", "Let’s Encrypt", "Kezelés",
		`<svg class="mark"`, `<svg class="mini"`, "prefers-color-scheme:dark",
		`href="https://panel.example.com"`, "DokyPanel megnyitása",
		"A weboldal elkészítve",
	} {
		if !strings.Contains(page, want) {
			t.Errorf("starter page missing %q", want)
		}
	}
	if strings.Contains(page, "SFTP") {
		t.Errorf("starter page must not mention unsupported SFTP")
	}
	if strings.Contains(page, "<script") {
		t.Errorf("starter page must be self-contained without scripts")
	}
	if strings.Contains(page, "cdn.") || strings.Contains(page, "fonts.googleapis") {
		t.Errorf("starter page must not load external assets")
	}
}

func TestStarterPageBrandIsCenteredAndStatusIsOnItsOwnRow(t *testing.T) {
	oldEnv := panelEnvFile
	t.Cleanup(func() { panelEnvFile = oldEnv })
	panelEnvFile = filepath.Join(t.TempDir(), "panel.env")
	_ = os.WriteFile(panelEnvFile, []byte("DOKYPANEL_PANEL_HOST=panel.example.com\n"), 0644)

	page := starterPageHTML("pelda.hu")
	if !strings.Contains(page, `.brand{display:flex;align-items:center;justify-content:center;gap:.875rem;text-align:left;margin-bottom:1rem}`) {
		t.Errorf("starter brand must be a centered block-level flex row")
	}
	if strings.Contains(page, `.brand{display:inline-flex`) {
		t.Errorf("starter brand must not be inline-flex (status pill would stay beside it)")
	}
	if !strings.Contains(page, `<header class="brand">`) || !strings.Contains(page, `<div class="status">`) {
		t.Errorf("starter brand and status markup missing")
	}
}

func TestUpgradeStarterPagesReplacesOnlyLegacyStarter(t *testing.T) {
	oldEnv := panelEnvFile
	t.Cleanup(func() { panelEnvFile = oldEnv })
	panelEnvFile = filepath.Join(t.TempDir(), "panel.env")
	_ = os.WriteFile(panelEnvFile, []byte("DOKYPANEL_PANEL_HOST=panel.example.com\n"), 0644)

	base := t.TempDir()
	writePage := func(domain, content string) string {
		t.Helper()
		dir := filepath.Join(base, domain, "public")
		if err := os.MkdirAll(dir, 0755); err != nil {
			t.Fatal(err)
		}
		p := filepath.Join(dir, "index.html")
		if err := os.WriteFile(p, []byte(content), 0644); err != nil {
			t.Fatal(err)
		}
		return p
	}
	legacy := "<!doctype html><style>" + legacyStarterBrandCSS + "</style><div>A weboldal elkészült</div><footer>" + legacyStarterFooter + "2026</footer>"
	legacyPath := writePage("pelda.hu", legacy)
	customPath := writePage("sajat.hu", "<html><body>Saját tartalom</body></html>")

	linkDir := filepath.Join(base, "link.hu", "public")
	if err := os.MkdirAll(linkDir, 0755); err != nil {
		t.Fatal(err)
	}
	target := filepath.Join(t.TempDir(), "target.html")
	if err := os.WriteFile(target, []byte(legacy), 0644); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink(target, filepath.Join(linkDir, "index.html")); err != nil {
		t.Fatal(err)
	}

	if got := upgradeStarterPages(base); got != 1 {
		t.Fatalf("upgraded = %d, want 1", got)
	}
	got, err := os.ReadFile(legacyPath)
	if err != nil {
		t.Fatal(err)
	}
	if string(got) != starterPageHTML("pelda.hu") {
		t.Errorf("legacy starter page was not upgraded to the new template")
	}
	custom, _ := os.ReadFile(customPath)
	if string(custom) != "<html><body>Saját tartalom</body></html>" {
		t.Errorf("custom index.html must not be overwritten")
	}
	targetData, _ := os.ReadFile(target)
	if string(targetData) != legacy {
		t.Errorf("symlink target must not be overwritten")
	}
	if fi, err := os.Lstat(filepath.Join(linkDir, "index.html")); err != nil || fi.Mode()&os.ModeSymlink == 0 {
		t.Errorf("symlink index.html must be left untouched")
	}
}

func TestUpgradeStarterPagesSkipsOversizedIndex(t *testing.T) {
	base := t.TempDir()
	dir := filepath.Join(base, "nagy.hu", "public")
	if err := os.MkdirAll(dir, 0755); err != nil {
		t.Fatal(err)
	}
	legacy := "<!doctype html><style>" + legacyStarterBrandCSS + "</style><div>A weboldal elkészült</div><footer>" + legacyStarterFooter + "2026</footer>"
	big := legacy + strings.Repeat(" ", starterPageMaxBytes)
	p := filepath.Join(dir, "index.html")
	if err := os.WriteFile(p, []byte(big), 0644); err != nil {
		t.Fatal(err)
	}
	if got := upgradeStarterPages(base); got != 0 {
		t.Fatalf("oversized index.html must not be upgraded, got %d", got)
	}
	content, err := os.ReadFile(p)
	if err != nil || string(content) != big {
		t.Fatalf("oversized file was modified: %v", err)
	}
}

func TestRunCmdLimitedCapsOutputWhileCommandRuns(t *testing.T) {
	out, err := runCmdLimited(5*time.Second, 16, "sh", "-c", "printf 'abcdefghijklmnopqrstuvwxyz0123456789'")
	if err != nil {
		t.Fatalf("runCmdLimited: %v", err)
	}
	if len(out) != 16 || out != "abcdefghijklmnop" {
		t.Fatalf("limited output = %q (len %d)", out, len(out))
	}
}

func TestStarterPageHTMLEscapesDomainAndOmitsPanelLinkWhenUnknown(t *testing.T) {
	oldEnv := panelEnvFile
	t.Cleanup(func() { panelEnvFile = oldEnv })
	panelEnvFile = filepath.Join(t.TempDir(), "empty.env")
	_ = os.WriteFile(panelEnvFile, nil, 0644)

	page := starterPageHTML(`<script>alert(1)</script>`)
	if strings.Contains(page, "<script>alert(1)</script>") {
		t.Fatalf("domain was not HTML escaped")
	}
	if !strings.Contains(page, "&lt;script&gt;alert(1)&lt;/script&gt;") {
		t.Errorf("escaped domain missing")
	}
	if strings.Contains(page, `class="panel-link"`) {
		t.Errorf("panel link must not be rendered without a panel host")
	}
}
