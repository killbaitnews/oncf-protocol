package oncf

func openRequest(r *Negotiation) bool { return r.State == "pending" || r.State == "accepted" }
func (a *Application) terminalRequest(r *Negotiation, state string) {
	r.State = state
	r.DecidedAt = a.time()
}
func (a *Application) expireRequest(r *Negotiation) {
	if openRequest(r) {
		deadline, _ := stamp(r.ExpiresAt, true)
		if deadline <= a.now() {
			a.terminalRequest(r, "expired")
		}
	}
}
func (a *Application) requestResponse(r *Negotiation, id, reference string, command bool) Outcome {
	pending := openRequest(r)
	http, status := 200, "rejected"
	if pending {
		http, status = 202, "pending"
	} else if command || r.State == "confirmed" {
		status = "processed"
	}
	result := outcome(http, status, "federation_"+r.State, id)
	for key, value := range map[string]string{"requesting_domain": r.RequestingDomain, "responding_domain": a.Config.Domain, "expires_at": r.ExpiresAt, "agreement_id": r.AgreementID, "approved_at": r.ApprovedAt, "decided_at": r.DecidedAt, "request_state": r.State} {
		if value != "" {
			result.Body[key] = value
		}
	}
	if reference != "" {
		result.Body["request_operation_id"] = reference
	}
	if pending {
		result.Body["retry_after"] = int64(60)
	}
	if r.State == "confirmed" {
		result.Body["relationship_id"] = r.RequestID
	}
	return result
}
func (a *Application) negotiate(s *State, sender string, op Object) (result Outcome) {
	id := uuid(op, "operation_id")
	if str(op, "requesting_domain") != sender || str(op, "target_domain") != a.Config.Domain {
		invalid()
	}
	key := sender + "|" + id
	digest := fingerprint(op)
	if old := s.Operations[key]; old != nil {
		if old.Fingerprint != digest {
			return rejected(409, "duplicate_operation_conflict", id)
		}
		if old.Kind == "request" {
			request := s.Negotiations[key]
			a.expireRequest(request)
			return a.requestResponse(request, id, "", false)
		}
		return clone(*old.Result)
	}
	defer func() {
		if value := recover(); value != nil {
			if e, ok := value.(*ProtocolError); ok {
				result = rejected(e.HTTP, e.Code, id)
				if validUUID(op["request_operation_id"]) {
					result.Body["request_operation_id"] = op["request_operation_id"]
				}
			} else {
				panic(value)
			}
		}
		if result.Terminal() {
			stored := result.Record()
			s.Operations[key] = &OperationRecord{Fingerprint: digest, Final: true, ProcessedAt: a.time(), Result: &stored}
		}
	}()
	kind := str(op, "operation")
	extra := map[string][]string{"federation.request": {"contact_emails"}, "federation.confirm": {"request_operation_id", "agreement_id"}, "federation.cancel": {"request_operation_id"}}
	allowed, ok := extra[kind]
	if !ok {
		invalid()
	}
	fields(op, append([]string{"protocol_version", "operation", "operation_id", "requesting_domain", "target_domain"}, allowed...)...)
	if kind == "federation.request" {
		emails := []any{}
		if has(op, "contact_emails") {
			emails = list(op["contact_emails"])
		}
		contacts(emails)
		if !a.Config.AutomaticFederation {
			return rejected(503, "federation_requests_disabled", id)
		}
		if a.authorized(getPeer(s, sender)) {
			fail(409, "federation_request_closed")
		}
		for _, request := range s.Negotiations {
			a.expireRequest(request)
			if request.RequestingDomain == sender && openRequest(request) {
				fail(409, "federation_request_conflict")
			}
		}
		if s.OutgoingIntents[sender] != nil {
			fail(409, "federation_request_conflict")
		}
		request := &Negotiation{RequestingDomain: sender, RequestID: id, State: "pending", ExpiresAt: timestamp(a.now() + 2592000)}
		s.Negotiations[key] = request
		s.Operations[key] = &OperationRecord{Kind: "request", Fingerprint: digest, ProcessedAt: a.time()}
		if has(op, "contact_emails") {
			s.NegotiationContacts[key] = stringArray(op["contact_emails"])
		}
		return a.requestResponse(request, id, "", false)
	}
	reference := uuid(op, "request_operation_id")
	agreement := ""
	if kind == "federation.confirm" {
		agreement = uuid(op, "agreement_id")
	}
	request := s.Negotiations[sender+"|"+reference]
	if request == nil {
		for _, other := range s.Negotiations {
			if other.RequestID == reference {
				fail(403, "unauthorized")
			}
		}
		fail(404, "not_found")
	}
	a.expireRequest(request)
	if !openRequest(request) {
		fail(409, "federation_request_closed")
	}
	if kind == "federation.confirm" {
		if request.State != "accepted" {
			fail(409, "federation_not_accepted")
		}
		if request.AgreementID != agreement {
			fail(409, "agreement_mismatch")
		}
		rules := s.Rules[sender]
		if rules == nil || !rules.Valid || rules.AgreementID != agreement {
			a.terminalRequest(request, "rejected")
			fail(409, "federation_request_closed")
		}
		a.activate(s, sender, reference, agreement, true)
		a.terminalRequest(request, "confirmed")
	} else {
		a.terminalRequest(request, "cancelled")
	}
	return a.requestResponse(request, id, reference, true)
}
func (a *Application) decide(s *State, sender, reference string, approve bool, agreement string) {
	r := s.Negotiations[sender+"|"+reference]
	if r == nil {
		fail(404, "not_found")
	}
	a.expireRequest(r)
	if !openRequest(r) {
		fail(409, "federation_request_closed")
	}
	if !approve {
		a.terminalRequest(r, "rejected")
		return
	}
	rules := s.Rules[sender]
	if rules == nil || !rules.Valid || rules.AgreementID != agreement || (r.AgreementID != "" && r.AgreementID != agreement) {
		fail(409, "agreement_mismatch")
	}
	if r.State == "accepted" {
		return
	}
	if a.authorized(getPeer(s, sender)) {
		fail(409, "federation_request_closed")
	}
	r.State = "accepted"
	r.AgreementID = agreement
	r.ApprovedAt = a.time()
}
