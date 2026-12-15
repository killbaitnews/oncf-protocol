package oncf

import (
	"context"
	"fmt"
	"sync"
	"time"
)

// Each Tick owns a renewable SQLite lease; a crashed process releases it by expiry.
type workerLease struct {
	app      *Application
	owner    string
	mu       sync.Mutex
	released bool
}

func (a *Application) acquireLease() (*workerLease, error) {
	owner := NewUUID()
	ok := false
	a.update(func(s *State) {
		if s.WorkerLease != nil && s.WorkerLease.ExpiresAt > a.now() {
			return
		}
		s.WorkerLease = &LeaseRecord{owner, a.now() + 180}
		ok = true
	})
	if !ok {
		return nil, fmt.Errorf("another ONCF worker is already running for this database")
	}
	return &workerLease{app: a, owner: owner}, nil
}
func (l *workerLease) Check() error {
	owned := false
	l.app.update(func(s *State) {
		owned = s.WorkerLease != nil && s.WorkerLease.Owner == l.owner && s.WorkerLease.ExpiresAt > l.app.now()
	})
	if !owned {
		return fmt.Errorf("the ONCF worker lease was lost")
	}
	return nil
}
func (l *workerLease) heartbeat(ctx context.Context, cancel context.CancelFunc) {
	ticker := time.NewTicker(30 * time.Second)
	defer ticker.Stop()
	defer func() {
		if recover() != nil {
			cancel()
		}
	}()
	for {
		select {
		case <-ctx.Done():
			return
		case <-ticker.C:
			if !l.renew() {
				cancel()
				return
			}
		}
	}
}
func (l *workerLease) renew() bool {
	l.mu.Lock()
	defer l.mu.Unlock()
	if l.released {
		return false
	}
	ok := false
	l.app.update(func(s *State) {
		if s.WorkerLease != nil && s.WorkerLease.Owner == l.owner && s.WorkerLease.ExpiresAt > l.app.now() {
			s.WorkerLease.ExpiresAt = l.app.now() + 180
			ok = true
		}
	})
	return ok
}
func (l *workerLease) Release() {
	l.mu.Lock()
	defer l.mu.Unlock()
	l.released = true
	l.app.update(func(s *State) {
		if s.WorkerLease != nil && s.WorkerLease.Owner == l.owner {
			s.WorkerLease = nil
		}
	})
}
