package main

import (
	"os"
	"path/filepath"
	"testing"
)

func TestNormalizeAppVersion(t *testing.T) {
	cases := map[string]string{
		"2.4.72-1~deb13u1":          "2.4.72",
		"1:9.20.30-1~deb13u1":       "9.20.30",
		"1:11.8.9+ds-0+deb13u1":     "11.8.9",
		"1.3.8.c+dfsg-4+deb13u5":    "1.3.8c",
		"1:2.4.1+dfsg1-6+deb13u7":   "2.4.1",
		"5:8.0.2-3+deb13u3":         "8.0.2",
		"4.3.4-1~861c9d4~trixie":    "4.3.4",
		"3.5.10-1~deb13u1":          "3.5.10",
		"8.14.1-2+deb13u7":          "8.14.1",
		"8.4.29-1+debsuryorg13.1+1": "8.4.29",
		"4.0.0-2+deb13u1":           "4.0.0",
		"":                          "",
	}
	for raw, want := range cases {
		if got := normalizeAppVersion(raw); got != want {
			t.Errorf("normalizeAppVersion(%q) = %q, want %q", raw, got, want)
		}
	}
}

func TestCleanKernelVersion(t *testing.T) {
	if got := cleanKernelVersion("6.12.122+deb13-amd64"); got != "6.12.122" {
		t.Errorf("kernel = %q", got)
	}
	if got := cleanKernelVersion("6.1.0-custom"); got != "6.1.0-custom" {
		t.Errorf("custom kernel changed: %q", got)
	}
}

func TestRoundcubeVersionFrom(t *testing.T) {
	dir := t.TempDir()
	file := filepath.Join(dir, "bootstrap.php")
	content := "<?php\n\ndefine('RCUBE_VERSION', '1.7.7');\n"
	if err := os.WriteFile(file, []byte(content), 0644); err != nil {
		t.Fatal(err)
	}
	if got := roundcubeVersionFrom(file); got != "1.7.7" {
		t.Errorf("roundcube version = %q, want 1.7.7", got)
	}
	if got := roundcubeVersionFrom(filepath.Join(dir, "missing.php")); got != "" {
		t.Errorf("missing file should return empty, got %q", got)
	}
	if err := os.WriteFile(file, []byte("no version here"), 0644); err != nil {
		t.Fatal(err)
	}
	if got := roundcubeVersionFrom(file); got != "" {
		t.Errorf("invalid file should return empty, got %q", got)
	}
}

func TestDefaultPHPFromTarget(t *testing.T) {
	versions := map[string]string{"8.4": "8.4.29", "8.5": "8.5.14"}
	if got := defaultPHPFromTarget("/usr/bin/php8.4", versions); got != "8.4.29" {
		t.Errorf("default PHP = %q, want 8.4.29", got)
	}
	if got := defaultPHPFromTarget("/usr/bin/php8.5", versions); got != "8.5.14" {
		t.Errorf("default PHP = %q, want 8.5.14", got)
	}
	if got := defaultPHPFromTarget("/usr/bin/php-fpm", versions); got != "" {
		t.Errorf("unexpected target should be empty, got %q", got)
	}
}
