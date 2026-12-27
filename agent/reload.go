package main

import (
	"sort"
	"time"
)

// A weboldal-műveletek (site apply/delete) által igényelt PHP-FPM reloadokat
// késleltetve, a panel válaszának elküldése után futtatjuk, hogy a panelt
// kiszolgáló PHP-FPM worker ne szakadjon meg a reload miatt (Apache 503).
var (
	reloadDelay = 2 * time.Second
	reloadExec  = func(service string) (string, error) {
		return reloadService(service, "reload")
	}
)

// scheduleReloads hozzáadja a szolgáltatásokat a függő reloadokhoz, és
// elindítja (vagy újraindítja) a késleltetett időzítőt.
func (a *Agent) scheduleReloads(services ...string) {
	a.reloadMu.Lock()
	defer a.reloadMu.Unlock()
	if a.pendingReloads == nil {
		a.pendingReloads = map[string]bool{}
	}
	for _, svc := range services {
		if svc != "" {
			a.pendingReloads[svc] = true
		}
	}
	a.armReloadTimerLocked()
}

func (a *Agent) armReloadTimerLocked() {
	if len(a.pendingReloads) == 0 {
		return
	}
	if a.reloadTimer != nil {
		a.reloadTimer.Stop()
	}
	a.reloadTimer = time.AfterFunc(reloadDelay, a.flushReloads)
}

// pauseReloads leállítja az időzítőt, de a függő szolgáltatásokat megtartja.
// Hosszabb agent-művelet (pl. certbot) alatt így nem fut reload.
func (a *Agent) pauseReloads() {
	a.reloadMu.Lock()
	defer a.reloadMu.Unlock()
	if a.reloadTimer != nil {
		a.reloadTimer.Stop()
		a.reloadTimer = nil
	}
}

func (a *Agent) resumeReloads() {
	a.reloadMu.Lock()
	defer a.reloadMu.Unlock()
	a.armReloadTimerLocked()
}

func (a *Agent) hasPendingReload(service string) bool {
	a.reloadMu.Lock()
	defer a.reloadMu.Unlock()
	return a.pendingReloads[service]
}

func (a *Agent) flushReloads() {
	a.reloadMu.Lock()
	if len(a.pendingReloads) == 0 {
		a.reloadTimer = nil
		a.reloadMu.Unlock()
		return
	}
	services := make([]string, 0, len(a.pendingReloads))
	for svc := range a.pendingReloads {
		services = append(services, svc)
	}
	a.pendingReloads = map[string]bool{}
	a.reloadTimer = nil
	a.reloadMu.Unlock()

	sort.Strings(services)
	for _, svc := range services {
		out, err := reloadExec(svc)
		if err != nil {
			if a.logger != nil {
				a.logger.Printf("deferred reload %s failed: %v %s", svc, err, lastLines(out, 3))
			}
		} else if a.logger != nil {
			a.logger.Printf("deferred reload %s ok", svc)
		}
	}
}
