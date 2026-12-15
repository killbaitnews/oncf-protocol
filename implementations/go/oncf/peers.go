package oncf

import "strings"

func (a *Application) authorized(p *Peer) bool {
	if !p.Authorized {
		return false
	}
	if p.PreparedUntil != "" {
		until, _ := stamp(p.PreparedUntil, true)
		return until > a.now()
	}
	return true
}
func (a *Application) accepting(p *Peer) bool {
	if !a.authorized(p) || !p.Accepting {
		return false
	}
	for _, name := range linkNames {
		if p.Links[name] && !a.Config.Capabilities[name] {
			return false
		}
	}
	return true
}
func (a *Application) health(s *State, domain string) Object {
	p := getPeer(s, domain)
	authorized := a.authorized(p)
	caps := Object{}
	for name, value := range a.Config.Capabilities {
		caps[name] = value
	}
	for _, name := range linkNames {
		caps[name] = authorized && p.Links[name] && a.Config.Capabilities[name]
	}
	result := outcome(200, "processed", "success", nil).Body
	result["requesting_domain"] = domain
	result["responding_domain"] = a.Config.Domain
	result["authenticated"] = true
	result["authorized"] = authorized
	result["relationship_id"] = nil
	result["agreement_id"] = nil
	if authorized {
		result["relationship_id"] = p.RelationshipID
		result["agreement_id"] = p.AgreementID
	}
	result["federation_status"] = "paused"
	if authorized && p.Outgoing && p.PreparedUntil == "" {
		result["federation_status"] = "active"
	}
	result["accepting_operations"] = a.accepting(p)
	result["supported_comment_languages"] = toArray(a.Config.Languages)
	result["capabilities"] = caps
	return result
}
func (a *Application) rules(s *State, domain string, input Object) {
	agreement := uuid(input, "agreement_id")
	links := obj(input["links"])
	fields(links, linkNames...)
	values := map[string]bool{}
	for _, name := range linkNames {
		values[name] = boolValue(links[name])
		if values[name] && !a.Config.Capabilities[name] {
			invalid()
		}
	}
	addresses, scopes := []string{}, []string{}
	if has(input, "source_ips") {
		addresses = stringArray(input["source_ips"])
	}
	if has(input, "ip_scope") {
		scopes = stringArray(input["ip_scope"])
	}
	for _, ip := range addresses {
		validateCIDR(ip)
	}
	for _, scope := range scopes {
		if !contains([]string{"health", "control", "federation-requests"}, scope) {
			invalid()
		}
	}
	rules := &Rules{agreement, true, values, addresses, scopes}
	old := s.Rules[domain]
	p := getPeer(s, domain)
	if old != nil && old.AgreementID == agreement && (!old.Valid || sha(encode(old.Links)) != sha(encode(values)) || sha(encode(old.SourceIPs)) != sha(encode(addresses)) || sha(encode(old.IPScope)) != sha(encode(scopes))) {
		fail(409, "agreement_mismatch")
	}
	if old != nil && old.AgreementID != agreement {
		if a.authorized(p) {
			fail(409, "federation_request_closed")
		}
		for _, request := range s.Negotiations {
			if request.RequestingDomain == domain && request.State == "accepted" {
				a.closeProvisional(request)
			}
		}
	}
	s.Rules[domain] = rules
	if !a.authorized(p) {
		p.SourceIPs = clone(addresses)
		p.IPScope = clone(scopes)
	}
}
func (a *Application) activate(s *State, domain, relationship, agreement string, outgoing bool) {
	rules := s.Rules[domain]
	p := getPeer(s, domain)
	if rules == nil || !rules.Valid || rules.AgreementID != agreement {
		fail(409, "agreement_mismatch")
	}
	if (a.authorized(p) && p.RelationshipID != relationship) || (p.Revoked && p.RelationshipID == relationship) {
		fail(409, "federation_request_closed")
	}
	p.Authorized = true
	p.Revoked = false
	p.RelationshipID = relationship
	p.AgreementID = agreement
	p.Outgoing = outgoing
	p.Accepting = true
	p.Links = clone(rules.Links)
	p.SourceIPs = clone(rules.SourceIPs)
	p.IPScope = clone(rules.IPScope)
	p.PreparedUntil = ""
}
func (a *Application) closeProvisional(request *Negotiation) {
	expires, _ := stamp(request.ExpiresAt, true)
	state := "rejected"
	if expires <= a.now() {
		state = "expired"
	}
	a.terminalRequest(request, state)
}
func (a *Application) revoke(s *State, domain string) {
	p := getPeer(s, domain)
	p.Authorized = false
	p.Outgoing = false
	p.Revoked = true
	p.PreparedUntil = ""
	if rule := s.Rules[domain]; rule != nil {
		rule.Valid = false
	}
	for _, request := range s.Negotiations {
		if request.RequestingDomain == domain && openRequest(request) {
			a.closeProvisional(request)
		}
	}
	if intent := s.OutgoingIntents[domain]; intent != nil {
		intent.Withdrawn = true
		if item := s.Outbox[domain+"|"+intent.RequestID]; item != nil && item.State != "complete" {
			item.State = "withdrawn"
		}
		// A queued confirmation must not grant remote permission after local consent is withdrawn.
		if item := s.Outbox[domain+"|"+intent.ConfirmationID]; item != nil && item.FirstSent == 0 && active(item.State) {
			item.State = "withdrawn"
		}
	}
}
func sourceAllowed(p *Peer, endpoint, source string) {
	if (contains(strings.Fields("comments updates deletions skips batch"), endpoint) || contains(p.IPScope, endpoint)) && len(p.SourceIPs) > 0 {
		for _, ip := range p.SourceIPs {
			if inNetwork(source, ip) {
				return
			}
		}
		fail(403, "source_ip_not_allowed")
	}
}
