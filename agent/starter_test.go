package main

import (
	"os"
	"path/filepath"
	"strings"
	"testing"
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
