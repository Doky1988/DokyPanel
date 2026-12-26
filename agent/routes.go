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
	mux.HandleFunc("/v1/services", a.handleServices)
	mux.HandleFunc("/v1/services/", a.handleServiceAction)
	mux.HandleFunc("/v1/certs", a.handleCerts)
	mux.HandleFunc("/", func(w http.ResponseWriter, r *http.Request) {
		writeJSON(w, http.StatusNotFound, map[string]any{"error": "not found"})
	})
}
