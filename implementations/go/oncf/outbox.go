package oncf

import (
	"context"
	"strings"
)

func active(state string) bool     { return state == "queued" || state == "pending" }
func unresolved(state string) bool { return active(state) || state == "recovery_required" }
func matchingHealth(p *Peer, health Object) bool {
	return health != nil && health["authorized"] == true && health["relationship_id"] == p.RelationshipID && health["agreement_id"] == p.AgreementID
}
func (a *Application) enqueue(s *State, domain string, body Object, endpoint string) string {
	id := uuid(body, "operation_id")
	key := domain + "|" + id
	if s.Outbox[key] != nil {
		fail(409, "duplicate_operation_conflict")
	}
	s.Outbox[key] = &QueueItem{Domain: domain, Endpoint: endpoint, Body: clone(body), State: "queued", CreatedAt: a.time()}
	s.QueueOrder = append(s.QueueOrder, key)
	return id
}
func backoff(item *QueueItem) int64 { return min(3600, int64(60)<<min(6, item.Attempts)) }
func (a *Application) deferItem(item *QueueItem, code string, delay int64) {
	item.LastError = code
	item.NextAt = retryAt(a.now(), delay)
}
func (a *Application) rememberHealth(domain string, health Object) {
	a.update(func(s *State) {
		p := getPeer(s, domain)
		p.LastHealthAt = a.now()
		p.HealthOK = matchingHealth(p, health)
	})
}

// Tick executes one delivery pass. A worker lease prevents competing processes.
func (a *Application) Tick(ctx context.Context) (err error) {
	defer recoverError(&err)
	if !a.tickMu.TryLock() {
		return nil
	}
	defer a.tickMu.Unlock()
	lease, e := a.acquireLease()
	if e != nil {
		return e
	}
	defer lease.Release()
	ctx, cancel := context.WithCancel(ctx)
	defer cancel()
	go lease.heartbeat(ctx, cancel)
	guard := func() {
		checkContext(ctx)
		if e := lease.Check(); e != nil {
			panic(e)
		}
	}
	guard()
	a.update(func(s *State) { a.expireOperations(s) })
	keys := []string{}
	a.update(func(s *State) {
		for _, key := range s.QueueOrder {
			item := s.Outbox[key]
			if item != nil && active(item.State) && item.NextAt <= a.now() {
				keys = append(keys, key)
			}
		}
	})
	for _, key := range keys {
		guard()
		a.attempt(ctx, key, guard)
	}
	domains := []string{}
	a.update(func(s *State) {
		for domain, p := range s.Peers {
			if a.authorized(p) && p.Outgoing && p.LastHealthAt+900 <= a.now() {
				domains = append(domains, domain)
			}
		}
	})
	for _, domain := range domains {
		func() {
			defer func() {
				if value := recover(); value != nil {
					guard()
					a.rememberHealth(domain, nil)
				}
			}()
			health := a.remoteHealth(ctx, domain, guard)
			guard()
			a.rememberHealth(domain, health)
		}()
	}
	return nil
}
func (a *Application) attempt(ctx context.Context, key string, guard func()) {
	var item *QueueItem
	a.update(func(s *State) { item = clone(s.Outbox[key]) })
	if item == nil || item.Body == nil {
		return
	}
	domain := item.Domain
	ordinary := item.Endpoint != "control" && item.Endpoint != "federation_requests"
	defer func() {
		if value := recover(); value != nil {
			guard()
			code, delay := "service_unavailable", int64(60)
			if e, ok := value.(*ProtocolError); ok {
				code = e.Code
				if e.RetryAfter > 0 {
					delay = e.RetryAfter
				} else if item != nil {
					delay = backoff(item)
				}
			} else if item != nil {
				delay = backoff(item)
			}
			a.update(func(s *State) {
				if current := s.Outbox[key]; current != nil && active(current.State) {
					a.deferItem(current, code, delay)
				}
			})
		}
	}()
	var health Object
	if ordinary {
		health = a.remoteHealth(ctx, domain, guard)
	}
	guard()
	if ordinary {
		a.rememberHealth(domain, health)
	}
	var prepared *QueueItem
	a.update(func(s *State) {
		current := s.Outbox[key]
		if current == nil || current.Body == nil || !active(current.State) || current.NextAt > a.now() {
			return
		}
		body, p := current.Body, getPeer(s, domain)
		if ordinary && body["operation"] == "skip" {
			for _, other := range s.Outbox {
				if other.Domain == domain && other.Body != nil && other.Body["comment_id"] == body["comment_id"] && other.Body["operation"] == "delete" && other.FirstSent > 0 && unresolved(other.State) {
					a.deferItem(current, "delete_requires_recovery", 60)
					return
				}
			}
		}
		if ordinary {
			if !a.authorized(p) || !matchingHealth(p, health) || (body["operation"] != "delete" && (!p.Outgoing || health["accepting_operations"] != true)) {
				a.deferItem(current, "federation_paused", 60)
				return
			}
			if !has(body, "sequence") && body["operation"] != "delete" && body["operation"] != "skip" {
				for otherKey, other := range s.Outbox {
					if otherKey != key && other.Domain == domain && other.Body != nil && other.Body["comment_id"] == body["comment_id"] && other.FirstSent > 0 && unresolved(other.State) {
						a.deferItem(current, "sequence_gap", 60)
						return
					}
				}
			}
			if body["operation"] == "update" && current.FirstSent == 0 {
				capability := "supports_edits"
				if body["update_type"] == "votes" {
					capability = "supports_vote_updates"
				}
				if obj(health["capabilities"])[capability] != true {
					a.deferItem(current, "unsupported_capability", 900)
					return
				}
			}
		} else if current.Endpoint == "control" && !a.authorized(p) {
			a.deferItem(current, "unauthorized", 60)
			return
		}
		if current.Endpoint != "federation_requests" && current.FirstSent > 0 && current.FirstSent+604800 <= a.now() && !current.ExplicitRecovery {
			current.State = "recovery_required"
			return
		}
		if ordinary && !has(body, "sequence") {
			stream := domain + "|" + str(body, "comment_id")
			next := s.OutboundSequences[stream] + 1
			if next > MaxInteger {
				fail(409, "sequence_conflict")
			}
			if (body["operation"] == "create" && next != 1) || ((body["operation"] == "update" || body["operation"] == "skip") && next == 1) {
				fail(409, "recovery_requires_create")
			}
			body["sequence"] = next
			s.OutboundSequences[stream] = next
		}
		if ordinary {
			current.CommentID = str(body, "comment_id")
			current.Sequence = positive(body, "sequence")
		}
		if current.FirstSent == 0 {
			current.FirstSent = a.now()
		}
		current.Attempts++
		prepared = clone(current)
	})
	if prepared == nil {
		return
	}
	item = prepared
	response := a.send(ctx, domain, item.Endpoint, item.Body, guard)
	var confirmationHealth Object
	if item.Endpoint == "federation_requests" && response.HTTP == 200 && response.Body["code"] == "federation_confirmed" {
		confirmationHealth = a.remoteHealth(ctx, domain, guard)
	}
	guard()
	a.update(func(s *State) {
		current := s.Outbox[key]
		if !active(current.State) {
			return
		}
		switch {
		case response.HTTP == 202:
			current.State = "pending"
			current.NextAt = retryAt(a.now(), positive(response.Body, "retry_after"))
		case response.HTTP >= 500 || response.HTTP == 401 || response.HTTP == 403 || response.HTTP == 429:
			current.State = "pending"
			delay := backoff(current)
			if response.HTTP == 429 {
				delay = positive(response.Body, "retry_after")
			}
			current.NextAt = retryAt(a.now(), delay)
		default:
			current.State = "failed"
			if response.HTTP < 300 {
				current.State = "complete"
			}
			current.Body = nil
		}
		stored := response.Record()
		current.Result = &stored
		if item.Endpoint == "federation_requests" {
			a.administrativeResult(s, domain, item.Body, response, confirmationHealth)
		}
		if ordinary && response.HTTP == 200 && contains([]string{"success", "comment_deleted"}, str(response.Body, "code")) && contains([]string{"delete", "skip"}, str(item.Body, "operation")) {
			for _, other := range s.Outbox {
				body := other.Body
				if other.Domain == domain && body != nil && body["comment_id"] == item.Body["comment_id"] && (item.Body["operation"] == "delete" || (has(body, "sequence") && positive(body, "sequence") < positive(item.Body, "sequence"))) {
					other.Body = nil
					other.State = "superseded"
				}
			}
		}
	})
}
func (a *Application) administrativeResult(s *State, domain string, request Object, response Outcome, health Object) {
	intent := s.OutgoingIntents[domain]
	reference := str(request, "operation_id")
	if request["operation"] != "federation.request" {
		reference = str(request, "request_operation_id")
	}
	if intent == nil || intent.RequestID != reference {
		return
	}
	body := response.Body
	if response.HTTP == 202 {
		intent.RequestState = str(body, "request_state")
		if has(body, "agreement_id") {
			intent.AgreementID = str(body, "agreement_id")
		}
		if has(body, "approved_at") {
			intent.ApprovedAt = str(body, "approved_at")
		}
		if has(body, "expires_at") {
			intent.ExpiresAt = str(body, "expires_at")
		}
	} else if response.HTTP == 200 {
		intent.RequestState = str(body, "request_state")
		p, rules := getPeer(s, domain), s.Rules[domain]
		if intent.RequestState == "confirmed" {
			if p.Authorized && !intent.Withdrawn && p.RelationshipID == reference && body["agreement_id"] == p.AgreementID && rules != nil && rules.Valid && rules.AgreementID == p.AgreementID && matchingHealth(p, health) {
				p.PreparedUntil = ""
				p.ConfirmationVerified = true
			}
		} else if contains(strings.Fields("rejected expired cancelled"), intent.RequestState) {
			if p.RelationshipID == reference && p.PreparedUntil != "" {
				p.Authorized = false
				p.Outgoing = false
			}
			delete(s.OutgoingIntents, domain)
		}
	}
}
