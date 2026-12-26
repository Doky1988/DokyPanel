package main

import (
	"fmt"
	"sync"
	"time"
)

// JobState is the visible state of the current/last background maintenance job.
type JobState struct {
	ID       string         `json:"id"`
	Kind     string         `json:"kind"`
	Running  bool           `json:"running"`
	Started  string         `json:"started"`
	Finished string         `json:"finished,omitempty"`
	OK       bool           `json:"ok"`
	Error    string         `json:"error,omitempty"`
	Details  map[string]any `json:"details,omitempty"`
}

// JobRunner runs at most one background maintenance job at a time (package
// updates or a phpMyAdmin update) and keeps the last result in memory so the
// panel can poll it without holding a long HTTP request open.
type JobRunner struct {
	mu     sync.Mutex
	active bool
	state  *JobState
}

func newJobRunner() *JobRunner { return &JobRunner{} }

// jobRunner returns the agent's job runner, creating it lazily (also safe for tests).
func (a *Agent) jobRunner() *JobRunner {
	if a.jobs == nil {
		a.jobs = newJobRunner()
	}
	return a.jobs
}

// start launches run in a goroutine unless another job is still running.
func (r *JobRunner) start(kind string, run func() (map[string]any, error)) (*JobState, bool) {
	r.mu.Lock()
	if r.active {
		r.mu.Unlock()
		return nil, false
	}
	st := &JobState{
		ID:      time.Now().Format("20060102-150405") + "-" + kind,
		Kind:    kind,
		Running: true,
		Started: nowRFC3339(),
	}
	r.active = true
	r.state = st
	r.mu.Unlock()

	go func() {
		var (
			details map[string]any
			err     error
		)
		func() {
			// A pánik se hagyja örökre "folyamatban" állapotban a feladatot.
			defer func() {
				if rec := recover(); rec != nil {
					err = fmt.Errorf("váratlan hiba: %v", rec)
				}
			}()
			details, err = run()
		}()
		r.mu.Lock()
		defer r.mu.Unlock()
		st.Running = false
		st.Finished = nowRFC3339()
		st.OK = err == nil
		if err != nil {
			st.Error = err.Error()
		}
		st.Details = details
		r.active = false
	}()
	cp := *st
	return &cp, true
}

func (r *JobRunner) status() *JobState {
	r.mu.Lock()
	defer r.mu.Unlock()
	if r.state == nil {
		return nil
	}
	cp := *r.state
	return &cp
}
