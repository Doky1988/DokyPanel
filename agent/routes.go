package main

import (
	"net/http"
)

func (a *Agent) routes(mux *http.ServeMux) {
	mux.HandleFunc("/v1/health", func(w http.ResponseWriter, r *http.Request) {
		writeJSON(w, http.StatusOK, map[string]any{
			"ok": true, "service": "dokypanel-agent", "version": Version, "time": nowRFC3339(),
		})
	})
	mux.HandleFunc("/v1/status", a.handleStatus)
	mux.HandleFunc("/v1/app-info", a.handleAppInfo)
	mux.HandleFunc("/v1/services", a.handleServices)
	mux.HandleFunc("/v1/services/", a.handleServiceAction)

	// Certificates
	mux.HandleFunc("/v1/certs", a.handleCerts)
	mux.HandleFunc("/v1/certs/issue", a.handleCertIssue)

	// Websites (M1)
	mux.HandleFunc("/v1/sites/apply", a.handleSiteApply)
	mux.HandleFunc("/v1/sites/delete", a.handleSiteDelete)

	// DNS zones (M1)
	mux.HandleFunc("/v1/dns/apply", a.handleDNSApply)
	mux.HandleFunc("/v1/dns/delete", a.handleDNSDelete)

	// Databases (M1)
	mux.HandleFunc("/v1/db/apply", a.handleDBApply)
	mux.HandleFunc("/v1/db/password", a.handleDBPassword)
	mux.HandleFunc("/v1/db/delete", a.handleDBDelete)
	mux.HandleFunc("/v1/db/dump", a.handleDBDump)

	// Mail (M2)
	mux.HandleFunc("/v1/mail/domain/apply", a.handleMailDomainApply)
	mux.HandleFunc("/v1/mail/domain/delete", a.handleMailDomainDelete)
	mux.HandleFunc("/v1/mail/sieve/apply", a.handleMailSieveApply)
	mux.HandleFunc("/v1/mail/mailbox/delete", a.handleMailboxDelete)
	mux.HandleFunc("/v1/mail/status", a.handleMailStatus)

	// phpMyAdmin signon session ownership handover
	mux.HandleFunc("/v1/pma/session-owner", a.handlePmaSessionOwner)

	// Operations (M3)
	mux.HandleFunc("/v1/backup/run", a.handleBackupRun)
	mux.HandleFunc("/v1/backup/list", a.handleBackupList)
	mux.HandleFunc("/v1/backup/delete", a.handleBackupDelete)
	mux.HandleFunc("/v1/backup/restore", a.handleBackupRestore)
	mux.HandleFunc("/v1/firewall", a.handleFirewallList)
	mux.HandleFunc("/v1/firewall/add", a.handleFirewallAdd)
	mux.HandleFunc("/v1/firewall/update", a.handleFirewallUpdate)
	mux.HandleFunc("/v1/firewall/delete", a.handleFirewallDelete)
	mux.HandleFunc("/v1/system/check", a.handleSystemCheck)
	mux.HandleFunc("/v1/system/job", a.handleJobStatus)
	mux.HandleFunc("/v1/system/updates/apply", a.handleUpdatesApply)
	mux.HandleFunc("/v1/system/reboot", a.handleReboot)
	mux.HandleFunc("/v1/system/phpmyadmin", a.handlePmaInfo)
	mux.HandleFunc("/v1/system/phpmyadmin/update", a.handlePmaUpdate)
	mux.HandleFunc("/v1/system/roundcube", a.handleRoundcubeInfo)
	mux.HandleFunc("/v1/system/roundcube/update", a.handleRoundcubeUpdate)
	mux.HandleFunc("/v1/system/panel", a.handlePanelInfo)
	mux.HandleFunc("/v1/system/panel/update", a.handlePanelUpdate)
	mux.HandleFunc("/v1/system/laravel", a.handleLaravelInfo)
	mux.HandleFunc("/v1/system/go", a.handleGoInfo)
	mux.HandleFunc("/v1/system/maintenance", a.handleMaintenanceInfo)
	mux.HandleFunc("/v1/system/maintenance/config", a.handleMaintenanceConfig)
	mux.HandleFunc("/v1/system/maintenance/run", a.handleMaintenanceRun)
	mux.HandleFunc("/v1/system/maintenance/test-email", a.handleMaintenanceTestEmail)
	mux.HandleFunc("/v1/logs", a.handleLogs)

	// Temporary support access
	mux.HandleFunc("/v1/support/status", a.handleSupportStatus)
	mux.HandleFunc("/v1/support/start", a.handleSupportStart)
	mux.HandleFunc("/v1/support/stop", a.handleSupportStop)

	mux.HandleFunc("/", func(w http.ResponseWriter, r *http.Request) {
		writeJSON(w, http.StatusNotFound, map[string]any{"error": "not found"})
	})
}
