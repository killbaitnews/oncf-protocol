package oncf

import (
	"context"
	"crypto/rand"
	"net/http"
	"strconv"
	"strings"
)

func validateOutcome(http int, body Object, operation string) {
	groups := map[int][]string{200: {"success", "stale_operation", "comment_deleted", "reply_target_unknown", "sequence_skipped", "batch_processed", "federation_confirmed", "federation_rejected", "federation_expired", "federation_cancelled"}, 202: {"sequence_gap", "federation_pending", "federation_accepted"}, 400: {"invalid_request", "unsupported_version", "unsupported_capability"}, 401: {"invalid_signature", "replay_detected"}, 403: {"unauthorized", "source_ip_not_allowed"}, 404: {"not_found"}, 409: {"duplicate_operation_conflict", "sequence_conflict", "recovery_requires_create", "federation_not_accepted", "agreement_mismatch", "federation_request_closed", "federation_request_conflict"}, 413: {"payload_too_large"}, 429: {"rate_limited"}, 500: {"internal_error"}, 503: {"federation_paused", "service_unavailable", "pending_expired", "federation_requests_disabled"}}
	code := str(body, "code")
	if !contains(groups[http], code) {
		invalid()
	}
	expected := "rejected"
	switch code {
	case "success":
		expected = "processed"
		if operation == "create" || operation == "update" {
			expected = "accepted"
		}
	case "stale_operation", "comment_deleted", "reply_target_unknown", "sequence_skipped":
		expected = "ignored"
	case "sequence_gap", "pending_expired", "federation_pending", "federation_accepted":
		expected = "pending"
	case "batch_processed", "federation_confirmed":
		expected = "processed"
	case "federation_cancelled":
		if operation == "federation.cancel" {
			expected = "processed"
		}
	}
	if body["status"] != expected {
		invalid()
	}
}

var contentTypePattern = regexpCompile(`(?i)^application/json(\s*;\s*charset\s*=\s*(utf-8|"utf-8"))?$`)

func jsonContentType(value string) bool { return contentTypePattern.MatchString(value) }

// Send signs a fresh request and accepts only a verified correlated response.
func (a *Application) Send(ctx context.Context, origin, name string, body Object) (result Outcome, err error) {
	defer recoverError(&err)
	return a.send(ctx, origin, name, body, nil), nil
}
func (a *Application) send(ctx context.Context, origin, name string, body Object, guard func()) Outcome {
	var resume int64
	a.update(func(s *State) { resume = s.PeerCooldowns[origin] })
	if resume > a.now() {
		panic(&ProtocolError{429, "rate_limited", resume - a.now()})
	}
	document := a.remote(ctx, origin, false)
	if !contains(stringArray(document["protocol_versions"]), Version) {
		fail(400, "unsupported_version")
	}
	address := endpoint(document, name)
	u := httpsURL(address, true)
	path := u.EscapedPath()
	if path == "" {
		path = "/"
	}
	raw := encode(body)
	id := NewUUID()
	nonceRaw := make([]byte, 24)
	if _, err := rand.Read(nonceRaw); err != nil {
		panic(err)
	}
	nonce, stamp, digest := b64(nonceRaw), a.time(), sha(raw)
	headers := http.Header{"Content-Type": {"application/json"}, "Accept": {"application/json"}, "ONCF-Domain": {a.Config.Domain}, "ONCF-Key-Id": {a.Config.KeyID}, "ONCF-Request-Id": {id}, "ONCF-Timestamp": {stamp}, "ONCF-Nonce": {nonce}, "ONCF-Content-Hash": {digest}, "ONCF-Signature": {sign(requestInput(Version, "POST", path, a.Config.Domain, origin, a.Config.KeyID, stamp, nonce, digest, id), a.Identity.Secret)}}
	if guard != nil {
		guard()
	}
	response, err := a.Transport.Exchange(ctx, "POST", address, headers, raw)
	if err != nil {
		panic(protocolError(err))
	}
	result := a.verifyResponse(ctx, response, origin, path, id, body)
	if result.HTTP == 429 {
		a.update(func(s *State) {
			s.PeerCooldowns[origin] = max(s.PeerCooldowns[origin], retryAt(a.now(), positive(result.Body, "retry_after")))
		})
	}
	return result
}
func (a *Application) verifyResponse(ctx context.Context, response Response, origin, path, id string, request Object) Outcome {
	key, stamp, digest := header(response.Headers, "ONCF-Key-Id"), header(response.Headers, "ONCF-Timestamp"), header(response.Headers, "ONCF-Content-Hash")
	if len(response.Body) > BodyLimit || header(response.Headers, "ONCF-Domain") != origin || header(response.Headers, "ONCF-Request-Id") != id || digest != sha(response.Body) {
		fail(401, "invalid_signature")
	}
	a.fresh(stamp)
	body := obj(mustJSON(response.Body))
	if body["protocol_version"] != Version {
		fail(400, "unsupported_version")
	}
	if !verify(responseInput(Version, response.Status, "POST", path, origin, a.Config.Domain, key, stamp, id, digest), header(response.Headers, "ONCF-Signature"), a.remoteKey(ctx, origin, key)) {
		fail(401, "invalid_signature")
	}
	if !jsonContentType(header(response.Headers, "Content-Type")) || hasHeader(response.Headers, "Content-Encoding") || (has(request, "operation_id") && body["operation_id"] != request["operation_id"]) {
		invalid()
	}
	operation := optionalString(request, "operation")
	validateOutcome(response.Status, body, operation)
	if response.Status == 202 || response.Status == 429 {
		retry := positive(body, "retry_after")
		if (response.Status == 202 && retry < 60) || header(response.Headers, "Retry-After") != strconv.FormatInt(retry, 10) {
			invalid()
		}
	}
	if contains([]string{"federation.request", "federation.confirm", "federation.cancel"}, operation) && has(body, "request_state") {
		state := str(body, "request_state")
		if body["requesting_domain"] != a.Config.Domain || body["responding_domain"] != origin || !contains(strings.Fields("pending accepted confirmed rejected expired cancelled"), state) || body["code"] != "federation_"+state {
			invalid()
		}
		// Use the common timestamp validator; transport timestamps are already checked.
		validateWorkflowTime(body, "expires_at")
		if state == "accepted" || state == "confirmed" {
			uuid(body, "agreement_id")
			validateWorkflowTime(body, "approved_at")
		}
		if contains(strings.Fields("confirmed rejected expired cancelled"), state) {
			validateWorkflowTime(body, "decided_at")
		}
		reference := request["operation_id"]
		if has(request, "request_operation_id") {
			reference = request["request_operation_id"]
			if body["request_operation_id"] != reference {
				invalid()
			}
		}
		if state == "confirmed" && body["relationship_id"] != reference {
			invalid()
		}
		if has(request, "agreement_id") && has(body, "agreement_id") && request["agreement_id"] != body["agreement_id"] {
			invalid()
		}
	}
	return Outcome{response.Status, body}
}
func validateWorkflowTime(body Object, name string) { stamp(str(body, name), true) }
func (a *Application) Health(ctx context.Context, origin string) (result Object, err error) {
	defer recoverError(&err)
	return a.remoteHealth(ctx, origin, nil), nil
}
func (a *Application) remoteHealth(ctx context.Context, origin string, guard func()) Object {
	result := a.send(ctx, origin, "health", Object{"protocol_version": Version, "requesting_domain": a.Config.Domain}, guard)
	body := result.Body
	if result.HTTP != 200 {
		retry := int64(0)
		if has(body, "retry_after") {
			retry = positive(body, "retry_after")
		}
		panic(&ProtocolError{result.HTTP, str(body, "code"), retry})
	}
	if body["authenticated"] != true || body["requesting_domain"] != a.Config.Domain || body["responding_domain"] != origin || !contains([]string{"active", "paused"}, str(body, "federation_status")) {
		invalid()
	}
	authorized := boolValue(body["authorized"])
	accepting := boolValue(body["accepting_operations"])
	caps := obj(body["capabilities"])
	for name := range DefaultCapabilities() {
		boolValue(caps[name])
	}
	if !boolValue(caps["supports_new_comments"]) || !boolValue(caps["supports_deletions"]) {
		invalid()
	}
	stringArray(body["supported_comment_languages"])
	if authorized {
		uuid(body, "relationship_id")
		uuid(body, "agreement_id")
	} else {
		if !has(body, "relationship_id") || !has(body, "agreement_id") || body["relationship_id"] != nil || body["agreement_id"] != nil || accepting || body["federation_status"] != "paused" {
			invalid()
		}
		for _, name := range linkNames {
			if boolValue(caps[name]) {
				invalid()
			}
		}
	}
	return body
}
