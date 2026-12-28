package main

import (
	"bytes"
	"errors"
	"io"
	"net/http"
	"os"
	"strconv"
	"strings"
	"syscall"
	"time"
)

type logSource struct {
	kind   string // "file" or "journal"
	target string
}

const (
	logTailMaxBytes  = 512 * 1024
	logTailChunkSize = 64 * 1024
)

var (
	errLogSymlink    = errors.New("a naplófájl szimlink, olvasása megtagadva")
	errLogNotRegular = errors.New("a napló nem szabályos fájl")
)

var logSources = map[string]logSource{
	"apache":       {"file", "/var/log/apache2/error.log"},
	"apache_panel": {"file", "/var/log/apache2/dokypanel.error.log"},
	"apache_mail":  {"file", "/var/log/apache2/dokypanel-mail.error.log"},
	"postfix":      {"journal", "postfix"},
	"dovecot":      {"journal", "dovecot"},
	"rspamd":       {"file", "/var/log/rspamd/rspamd.log"},
	"clamav":       {"journal", "clamav-daemon"},
	"bind":         {"journal", "named"},
	"mariadb":      {"journal", "mariadb"},
	"proftpd":      {"file", "/var/log/proftpd/proftpd.log"},
	"fail2ban":     {"journal", "fail2ban"},
	"agent":        {"journal", "dokypanel-agent"},
	"panel":        {"file", "/opt/dokypanel/panel/storage/logs/laravel.log"},
	"installer":    {"file", "/var/log/dokypanel/install.log"},
}

// readLogFileTail reads the last maxLines lines of a regular file without ever
// following a symbolic link. The panel user owns some of the log directories,
// so resolving paths with root privileges must be anchored to a verified
// regular file descriptor opened with O_NOFOLLOW.
func readLogFileTail(path string, maxLines, maxBytes int) (string, error) {
	if maxLines <= 0 {
		maxLines = 200
	}
	if maxBytes <= 0 {
		maxBytes = logTailMaxBytes
	}

	fd, err := syscall.Open(path, syscall.O_RDONLY|syscall.O_NOFOLLOW|syscall.O_CLOEXEC, 0)
	if err != nil {
		if errors.Is(err, syscall.ELOOP) {
			return "", errLogSymlink
		}
		return "", err
	}
	var st syscall.Stat_t
	if err := syscall.Fstat(fd, &st); err != nil {
		_ = syscall.Close(fd)
		return "", err
	}
	if st.Mode&syscall.S_IFMT != syscall.S_IFREG {
		_ = syscall.Close(fd)
		return "", errLogNotRegular
	}
	f := os.NewFile(uintptr(fd), path)
	defer f.Close()

	if st.Size <= 0 {
		return "", nil
	}

	pos := st.Size
	total := 0
	newlines := 0
	neededNewlines := maxLines + 1
	chunks := make([][]byte, 0, 8)
	for pos > 0 && newlines < neededNewlines && total < maxBytes {
		size := int64(logTailChunkSize)
		if pos < size {
			size = pos
		}
		pos -= size
		chunk := make([]byte, int(size))
		n, rerr := f.ReadAt(chunk, pos)
		if rerr != nil && !errors.Is(rerr, io.EOF) {
			return "", rerr
		}
		if n == 0 {
			break
		}
		chunk = chunk[:n]
		chunks = append(chunks, chunk)
		total += n
		newlines += bytes.Count(chunk, []byte{'\n'})
	}

	joined := make([]byte, 0, total)
	for i := len(chunks) - 1; i >= 0; i-- {
		joined = append(joined, chunks[i]...)
	}
	if len(joined) > maxBytes {
		joined = joined[len(joined)-maxBytes:]
		if i := bytes.IndexByte(joined, '\n'); i >= 0 && i+1 < len(joined) {
			joined = joined[i+1:]
		}
	}

	text := strings.TrimRight(string(joined), "\r\n")
	lines := strings.Split(text, "\n")
	if len(lines) > maxLines {
		lines = lines[len(lines)-maxLines:]
	}
	return strings.TrimSpace(strings.Join(lines, "\n")), nil
}

func (a *Agent) handleLogs(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodGet {
		writeJSONError(w, http.StatusMethodNotAllowed, "method not allowed")
		return
	}
	name := strings.TrimSpace(r.URL.Query().Get("name"))
	src, ok := logSources[name]
	if !ok {
		writeJSONError(w, http.StatusBadRequest, "ismeretlen napló")
		return
	}
	lines, _ := strconv.Atoi(r.URL.Query().Get("lines"))
	if lines <= 0 {
		lines = 200
	}
	if lines > 500 {
		lines = 500
	}
	n := strconv.Itoa(lines)

	var content string
	var err error
	if src.kind == "file" {
		content, err = readLogFileTail(src.target, lines, logTailMaxBytes)
		if errors.Is(err, syscall.ENOENT) {
			writeJSON(w, http.StatusOK, map[string]any{"ok": true, "name": name, "content": "(a naplófájl még nem létezik: " + src.target + ")", "time": time.Now().Format(time.RFC3339)})
			return
		}
		if err != nil {
			writeJSONError(w, http.StatusInternalServerError, "a napló olvasása sikertelen: %s", err.Error())
			return
		}
	} else {
		content, err = runCmdLimited(20*time.Second, 512*1024, "journalctl", "-u", src.target, "-n", n, "--no-pager", "-o", "short-iso")
		if err != nil {
			writeJSONError(w, http.StatusInternalServerError, "a napló olvasása sikertelen: %s", lastLines(content, 3))
			return
		}
	}
	writeJSON(w, http.StatusOK, map[string]any{"ok": true, "name": name, "content": content, "time": time.Now().Format(time.RFC3339)})
}
