package oncf

import (
	"context"
	"net/http"
	"regexp"
)

func endpoint(document Object, name string) string {
	value := str(obj(document["endpoints"]), name)
	httpsURL(value, true)
	return value
}
func (a *Application) validateDiscovery(document Object, origin string) {
	if document["protocol"] != "ONCF" || document["domain"] != origin || len(stringArray(document["protocol_versions"])) == 0 {
		invalid()
	}
	automatic := boolValue(document["supports_automatic_federation"])
	keys := list(document["public_keys"])
	if len(keys) == 0 {
		invalid()
	}
	stamp(str(document, "updated_at"), false)
	emails := []any{}
	if has(document, "contact_emails") {
		emails = list(document["contact_emails"])
	}
	contacts(emails)
	caps := obj(document["capabilities"])
	for name := range DefaultCapabilities() {
		_ = boolValue(caps[name])
	}
	if !boolValue(caps["supports_new_comments"]) || !boolValue(caps["supports_deletions"]) {
		invalid()
	}
	ids := map[string]bool{}
	for _, item := range keys {
		key := obj(item)
		id := str(key, "key_id")
		if id == "" || ids[id] || key["algorithm"] != "Ed25519" || !contains([]string{"active", "rotating", "revoked"}, str(key, "status")) {
			invalid()
		}
		ids[id] = true
		unb64(str(key, "public_key"), 32)
		stamp(str(key, "created_at"), false)
	}
	for _, name := range []string{"federation", "health", "updates", "deletions", "skips", "control", "batch"} {
		endpoint(document, name)
	}
	if automatic {
		endpoint(document, "federation_requests")
	}
}
func (a *Application) LocalDiscovery() (document Object, err error) {
	defer recoverError(&err)
	endpoints := Object{}
	for name, path := range map[string]string{"federation": "comments", "health": "health", "updates": "updates", "deletions": "deletions", "skips": "skips", "control": "control", "batch": "batch", "federation_requests": "federation-requests"} {
		endpoints[name] = "https://" + a.Config.Domain + "/oncf/v1/" + path
	}
	keys := []any{Object{"key_id": a.Config.KeyID, "algorithm": "Ed25519", "public_key": a.Identity.Public, "status": "active", "created_at": a.Identity.CreatedAt}}
	for _, key := range a.Config.AdditionalKeys {
		keys = append(keys, clone(key))
	}
	caps := Object{}
	for name, value := range a.Config.Capabilities {
		caps[name] = value
	}
	document = Object{"protocol": "ONCF", "protocol_versions": []any{Version}, "domain": a.Config.Domain, "updated_at": a.time(), "supports_automatic_federation": a.Config.AutomaticFederation, "endpoints": endpoints, "public_keys": keys, "capabilities": caps, "contact_emails": toArray(a.Config.ContactEmails)}
	a.validateDiscovery(document, a.Config.Domain)
	return document, nil
}
func (a *Application) remote(ctx context.Context, origin string, refresh bool) Object {
	domain(origin)
	var cached *DiscoveryRecord
	a.update(func(s *State) { cached = clone(s.DiscoveryCache[origin]) })
	if !refresh && cached != nil && cached.FetchedAt+900 > a.now() {
		return cached.Document
	}
	response, err := a.Transport.Exchange(ctx, "GET", "https://"+origin+"/.well-known/oncf.json", http.Header{"Accept": {"application/json"}}, nil)
	if err != nil {
		panic(protocolError(err))
	}
	if response.Status != 200 || !regexp.MustCompile(`(?i)^application/json(\s*;|$)`).MatchString(header(response.Headers, "Content-Type")) || hasHeader(response.Headers, "Content-Encoding") {
		fail(503, "service_unavailable")
	}
	document := obj(mustJSON(response.Body))
	a.validateDiscovery(document, origin)
	a.update(func(s *State) {
		if s.KnownKeys[origin] == nil {
			s.KnownKeys[origin] = map[string]string{}
		}
		if s.RevokedKeys[origin] == nil {
			s.RevokedKeys[origin] = map[string]bool{}
		}
		for _, item := range list(document["public_keys"]) {
			key := obj(item)
			id, material := str(key, "key_id"), str(key, "public_key")
			if old := s.KnownKeys[origin][id]; old != "" && old != material {
				fail(401, "invalid_signature")
			}
			s.KnownKeys[origin][id] = material
			if key["status"] == "revoked" {
				s.RevokedKeys[origin][id] = true
			}
		}
		s.DiscoveryCache[origin] = &DiscoveryRecord{a.now(), clone(document)}
	})
	return document
}
func (a *Application) remoteKey(ctx context.Context, origin, id string) string {
	find := func(document Object) Object {
		for _, item := range list(document["public_keys"]) {
			key := obj(item)
			if key["key_id"] == id {
				return key
			}
		}
		return nil
	}
	key := find(a.remote(ctx, origin, false))
	if key == nil {
		key = find(a.remote(ctx, origin, true))
	}
	revoked := false
	a.update(func(s *State) { revoked = s.RevokedKeys[origin][id] })
	if key == nil || key["status"] == "revoked" || revoked {
		fail(401, "invalid_signature")
	}
	return str(key, "public_key")
}
