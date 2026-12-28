package main

import (
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func TestSendLocalMailUsesSendmailWithoutLoopbackSMTP(t *testing.T) {
	oldPath := localSendmailPath
	oldEnv := panelEnvFile
	t.Cleanup(func() {
		localSendmailPath = oldPath
		panelEnvFile = oldEnv
	})

	dir := t.TempDir()
	panelEnvFile = filepath.Join(dir, "panel.env")
	if err := os.WriteFile(panelEnvFile, []byte("DOKYPANEL_SERVER_HOSTNAME=example.com\n"), 0644); err != nil {
		t.Fatal(err)
	}
	outDir := filepath.Join(dir, "out")
	if err := os.Mkdir(outDir, 0755); err != nil {
		t.Fatal(err)
	}
	script := filepath.Join(dir, "sendmail")
	body := "#!/bin/sh\nprintf '%s\\n' \"$@\" >\"$OUT_DIR/args\"\ncat >\"$OUT_DIR/message\"\nexit 0\n"
	if err := os.WriteFile(script, []byte(body), 0755); err != nil {
		t.Fatal(err)
	}
	t.Setenv("OUT_DIR", outDir)
	localSendmailPath = script

	if err := sendLocalMail("admin@example.com", "DokyPanel teszt", "sima szöveg", "<p>HTML</p>"); err != nil {
		t.Fatalf("sendLocalMail: %v", err)
	}
	args, err := os.ReadFile(filepath.Join(outDir, "args"))
	if err != nil {
		t.Fatal(err)
	}
	argStr := string(args)
	if !strings.Contains(argStr, "-i") || !strings.Contains(argStr, "-f") || !strings.Contains(argStr, "dokypanel@example.com") || !strings.Contains(argStr, "-t") {
		t.Fatalf("sendmail args wrong: %q", argStr)
	}
	msg, err := os.ReadFile(filepath.Join(outDir, "message"))
	if err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(string(msg), "To: <admin@example.com>") || !strings.Contains(string(msg), "From: DokyPanel <dokypanel@example.com>") {
		t.Fatalf("message headers wrong:\n%s", msg)
	}
	if strings.Contains(argStr, "127.0.0.1") {
		t.Fatalf("sendLocalMail must not use loopback SMTP")
	}
}

func TestSendLocalMailReportsSendmailError(t *testing.T) {
	oldPath := localSendmailPath
	oldEnv := panelEnvFile
	t.Cleanup(func() {
		localSendmailPath = oldPath
		panelEnvFile = oldEnv
	})
	dir := t.TempDir()
	panelEnvFile = filepath.Join(dir, "panel.env")
	if err := os.WriteFile(panelEnvFile, []byte("DOKYPANEL_SERVER_HOSTNAME=example.com\n"), 0644); err != nil {
		t.Fatal(err)
	}
	script := filepath.Join(dir, "sendmail")
	if err := os.WriteFile(script, []byte("#!/bin/sh\necho 'sendmail: hiba' >&2\nexit 75\n"), 0755); err != nil {
		t.Fatal(err)
	}
	localSendmailPath = script
	err := sendLocalMail("admin@example.com", "teszt", "szöveg", "<p>x</p>")
	if err == nil || !strings.Contains(err.Error(), "sendmail: hiba") {
		t.Fatalf("expected sendmail error, got %v", err)
	}
}
