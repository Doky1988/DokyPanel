package main

import (
	"bufio"
	"net"
	"net/http"
	"os"
	"os/user"
	"strconv"
	"strings"
	"sync"
	"syscall"
	"time"
)

// ---------- version cache ----------

type VersionCache struct {
	mu      sync.Mutex
	expires time.Time
	svc     map[string]string
	php     map[string]string
}

func newVersionCache() *VersionCache {
	return &VersionCache{svc: map[string]string{}, php: map[string]string{}}
}

func (c *VersionCache) refresh() {
	c.mu.Lock()
	defer c.mu.Unlock()
	if time.Now().Before(c.expires) {
		return
	}
	svc := map[string]string{}
	for _, s := range managedServices() {
		svc[s.Pkg] = dpkgVersion(s.Pkg)
	}
	c.svc = svc
	php := map[string]string{}
	for _, v := range []string{"8.4", "8.5"} {
		php[v] = dpkgVersion("php" + v + "-fpm")
	}
	c.php = php
	c.expires = time.Now().Add(10 * time.Minute)
}

func (c *VersionCache) packageVersion(pkg string) string {
	c.refresh()
	c.mu.Lock()
	defer c.mu.Unlock()
	if v, ok := c.svc[pkg]; ok {
		return v
	}
	return c.php[strings.TrimSuffix(strings.TrimPrefix(pkg, "php"), "-fpm")]
}

func (c *VersionCache) phpVersions() map[string]string {
	c.refresh()
	c.mu.Lock()
	defer c.mu.Unlock()
	out := map[string]string{}
	for k, v := range c.php {
		out[k] = v
	}
	return out
}

func dpkgVersion(pkg string) string {
	out, err := runCmd(5*time.Second, "dpkg-query", "-W", "-f=${Version}", pkg)
	if err != nil {
		return ""
	}
	// Strip epoch and Debian revision: 1:9.20.30-1~deb13u1 -> 9.20.30
	v := out
	if i := strings.Index(v, ":"); i >= 0 {
		v = v[i+1:]
	}
	if i := strings.Index(v, "-"); i >= 0 {
		v = v[:i]
	}
	return v
}

// ---------- system status ----------

type HostInfo struct {
	Hostname   string   `json:"hostname"`
	OS         string   `json:"os"`
	Kernel     string   `json:"kernel"`
	CPUs       int      `json:"cpus"`
	Uptime     int64    `json:"uptime"`
	Load       []string `json:"load"`
	Time       string   `json:"time"`
	PublicIPv4 string   `json:"public_ipv4"`
}

type MemInfo struct {
	Total     uint64  `json:"total"`
	Used      uint64  `json:"used"`
	Available uint64  `json:"available"`
	Percent   float64 `json:"percent"`
}

type SwapInfo struct {
	Total uint64 `json:"total"`
	Used  uint64 `json:"used"`
}

type DiskInfo struct {
	Mount   string  `json:"mount"`
	Total   uint64  `json:"total"`
	Used    uint64  `json:"used"`
	Avail   uint64  `json:"avail"`
	Percent float64 `json:"percent"`
}

type NetInfo struct {
	RxBytes uint64 `json:"rx_bytes"`
	TxBytes uint64 `json:"tx_bytes"`
}

type SystemStatus struct {
	Host     HostInfo          `json:"host"`
	CPU      float64           `json:"cpu_percent"`
	Memory   MemInfo           `json:"memory"`
	Swap     SwapInfo          `json:"swap"`
	Disk     DiskInfo          `json:"disk"`
	Net      NetInfo           `json:"net"`
	Services []ServiceState    `json:"services"`
	PHP      map[string]string `json:"php_versions"`
}

func readOSRelease() string {
	f, err := os.Open("/etc/os-release")
	if err != nil {
		return ""
	}
	defer f.Close()
	sc := bufio.NewScanner(f)
	for sc.Scan() {
		if strings.HasPrefix(sc.Text(), "PRETTY_NAME=") {
			return strings.Trim(strings.TrimPrefix(sc.Text(), "PRETTY_NAME="), `"`)
		}
	}
	return ""
}

func readUptime() int64 {
	b, err := os.ReadFile("/proc/uptime")
	if err != nil {
		return 0
	}
	fields := strings.Fields(string(b))
	if len(fields) == 0 {
		return 0
	}
	f, _ := strconv.ParseFloat(fields[0], 64)
	return int64(f)
}

func readLoad() []string {
	b, err := os.ReadFile("/proc/loadavg")
	if err != nil {
		return []string{"0", "0", "0"}
	}
	fields := strings.Fields(string(b))
	if len(fields) < 3 {
		return []string{"0", "0", "0"}
	}
	return fields[:3]
}

func readKernel() string {
	b, err := os.ReadFile("/proc/sys/kernel/osrelease")
	if err != nil {
		return ""
	}
	return strings.TrimSpace(string(b))
}

func cpuTimes() (idle, total uint64, ok bool) {
	b, err := os.ReadFile("/proc/stat")
	if err != nil {
		return 0, 0, false
	}
	for _, line := range strings.Split(string(b), "\n") {
		if !strings.HasPrefix(line, "cpu ") {
			continue
		}
		fields := strings.Fields(line)[1:]
		if len(fields) < 4 {
			return 0, 0, false
		}
		for i, f := range fields {
			v, _ := strconv.ParseUint(f, 10, 64)
			if i == 3 {
				idle = v
			}
			if i == 4 || i == 5 { // iowait, irq are not idle
				// still counted in total
			}
			total += v
		}
		return idle, total, true
	}
	return 0, 0, false
}

func cpuPercent() float64 {
	i1, t1, ok1 := cpuTimes()
	if !ok1 {
		return 0
	}
	time.Sleep(200 * time.Millisecond)
	i2, t2, ok2 := cpuTimes()
	if !ok2 || t2 <= t1 {
		return 0
	}
	dt := float64(t2 - t1)
	di := float64(i2 - i1)
	p := (1 - di/dt) * 100
	if p < 0 {
		p = 0
	}
	if p > 100 {
		p = 100
	}
	return round1(p)
}

func round1(v float64) float64 {
	return float64(int64(v*10+0.5)) / 10
}

func readMeminfo() map[string]uint64 {
	out := map[string]uint64{}
	f, err := os.Open("/proc/meminfo")
	if err != nil {
		return out
	}
	defer f.Close()
	sc := bufio.NewScanner(f)
	for sc.Scan() {
		parts := strings.SplitN(sc.Text(), ":", 2)
		if len(parts) != 2 {
			continue
		}
		fields := strings.Fields(parts[1])
		if len(fields) == 0 {
			continue
		}
		v, _ := strconv.ParseUint(fields[0], 10, 64)
		out[parts[0]] = v * 1024
	}
	return out
}

func readDisk(mount string) DiskInfo {
	var st syscall.Statfs_t
	if err := syscall.Statfs(mount, &st); err != nil {
		return DiskInfo{Mount: mount}
	}
	total := st.Blocks * uint64(st.Bsize)
	avail := st.Bavail * uint64(st.Bsize)
	used := total - st.Bfree*uint64(st.Bsize)
	di := DiskInfo{Mount: mount, Total: total, Used: used, Avail: avail}
	if total > 0 {
		di.Percent = round1(float64(used) / float64(total) * 100)
	}
	return di
}

func readNet() NetInfo {
	f, err := os.Open("/proc/net/dev")
	if err != nil {
		return NetInfo{}
	}
	defer f.Close()
	var n NetInfo
	sc := bufio.NewScanner(f)
	for sc.Scan() {
		line := strings.TrimSpace(sc.Text())
		idx := strings.Index(line, ":")
		if idx < 0 {
			continue
		}
		iface := strings.TrimSpace(line[:idx])
		if iface == "lo" {
			continue
		}
		fields := strings.Fields(line[idx+1:])
		if len(fields) < 9 {
			continue
		}
		rx, _ := strconv.ParseUint(fields[0], 10, 64)
		tx, _ := strconv.ParseUint(fields[8], 10, 64)
		n.RxBytes += rx
		n.TxBytes += tx
	}
	return n
}

func (a *Agent) collectStatus() SystemStatus {
	hostname, _ := os.Hostname()
	cpus := 0
	if b, err := os.ReadFile("/proc/cpuinfo"); err == nil {
		cpus = strings.Count(string(b), "processor\t")
	}
	if cpus == 0 {
		cpus = 1
	}

	mem := readMeminfo()
	mi := MemInfo{Total: mem["MemTotal"], Available: mem["MemAvailable"]}
	if mi.Available == 0 && mi.Total > mem["MemFree"]+mem["Buffers"]+mem["Cached"] {
		mi.Available = mem["MemFree"] + mem["Buffers"] + mem["Cached"]
	}
	if mi.Total > mi.Available {
		mi.Used = mi.Total - mi.Available
		mi.Percent = round1(float64(mi.Used) / float64(mi.Total) * 100)
	}
	si := SwapInfo{Total: mem["SwapTotal"]}
	if si.Total > mem["SwapFree"] {
		si.Used = si.Total - mem["SwapFree"]
	}

	svcs := make([]ServiceState, 0, len(a.svcs))
	for _, s := range a.svcs {
		st := serviceState(s)
		st.Version = a.cache.packageVersion(s.Pkg)
		svcs = append(svcs, st)
	}

	return SystemStatus{
		Host: HostInfo{
			Hostname:   hostname,
			OS:         readOSRelease(),
			Kernel:     readKernel(),
			CPUs:       cpus,
			Uptime:     readUptime(),
			Load:       readLoad(),
			Time:       time.Now().Format(time.RFC3339),
			PublicIPv4: publicIPv4(),
		},
		CPU:      cpuPercent(),
		Memory:   mi,
		Swap:     si,
		Disk:     readDisk("/"),
		Net:      readNet(),
		Services: svcs,
		PHP:      a.cache.phpVersions(),
	}
}

func (a *Agent) handleStatus(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodGet {
		writeJSON(w, http.StatusMethodNotAllowed, map[string]any{"error": "method not allowed"})
		return
	}
	writeJSON(w, http.StatusOK, a.collectStatus())
}

// currentUser is a small helper used for diagnostics.
func currentUser() string {
	u, err := user.Current()
	if err != nil {
		return ""
	}
	return u.Username
}

// publicIPv4 returns the first global IPv4 address of the server.
func publicIPv4() string {
	addrs, err := net.InterfaceAddrs()
	if err != nil {
		return ""
	}
	for _, addr := range addrs {
		ipNet, ok := addr.(*net.IPNet)
		if !ok || ipNet.IP.IsLoopback() || ipNet.IP.IsLinkLocalUnicast() {
			continue
		}
		if ip4 := ipNet.IP.To4(); ip4 != nil {
			return ip4.String()
		}
	}
	return ""
}
