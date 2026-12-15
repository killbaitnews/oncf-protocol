package oncf

import (
	"context"
	"net/http"
	"regexp"
	"strconv"
	"strings"
)

func regexpCompile(value string) *regexp.Regexp { return regexp.MustCompile(value) }
func (a *Application) Handle(ctx context.Context, request Request) (response Response) {
	if strings.HasPrefix(request.path(), "/admin/oncf/") {
		return a.adminHandle(ctx, request)
	}
	sender := "unknown"
	var id any
	defer func() {
		if value := recover(); value != nil {
			result := rejected(500, "internal_error", id)
			if e, ok := value.(*ProtocolError); ok {
				result = rejected(e.HTTP, e.Code, id)
			}
			response = a.signed(request, sender, result)
		}
	}()
	if request.Method == "GET" && request.Target == "/.well-known/oncf.json" {
		document, err := a.LocalDiscovery()
		if err != nil {
			panic(err)
		}
		return Response{200, http.Header{"Content-Type": {"application/json"}}, encode(document)}
	}
	if request.Method != "POST" || strings.ContainsAny(request.Target, "?#%") {
		invalid()
	}
	contentType := func() (value string) {
		defer func() {
			if recover() != nil {
				invalid()
			}
		}()
		return header(request.Headers, "Content-Type")
	}()
	if !jsonContentType(contentType) || hasHeader(request.Headers, "Content-Encoding") {
		invalid()
	}
	if len(request.Body) > BodyLimit {
		fail(413, "payload_too_large")
	}
	body := obj(mustJSON(request.Body))
	if str(body, "protocol_version") != Version {
		fail(400, "unsupported_version")
	}
	sender = a.authenticate(ctx, request, body)
	id = body["operation_id"]
	var result Outcome
	a.update(func(s *State) { result = a.dispatch(s, sender, request, body) })
	return a.signed(request, sender, result)
}
func (a *Application) authenticate(ctx context.Context, request Request, body Object) string {
	origin, key, id := header(request.Headers, "ONCF-Domain"), header(request.Headers, "ONCF-Key-Id"), header(request.Headers, "ONCF-Request-Id")
	time, nonce, digest, signature := header(request.Headers, "ONCF-Timestamp"), header(request.Headers, "ONCF-Nonce"), header(request.Headers, "ONCF-Content-Hash"), header(request.Headers, "ONCF-Signature")
	func() {
		defer func() {
			if recover() != nil {
				fail(401, "invalid_signature")
			}
		}()
		domain(origin)
	}()
	if !validUUID(id) || len(unb64(nonce, 0)) < 16 || digest != sha(request.Body) {
		fail(401, "invalid_signature")
	}
	a.fresh(time)
	if !verify(requestInput(str(body, "protocol_version"), request.Method, request.path(), origin, a.Config.Domain, key, time, nonce, digest, id), signature, a.remoteKey(ctx, origin, key)) {
		fail(401, "invalid_signature")
	}
	reserved := false
	a.update(func(s *State) {
		for key, until := range s.Nonces {
			if until <= a.now() {
				delete(s.Nonces, key)
			}
		}
		name := origin + "|" + nonce
		if s.Nonces[name] > 0 {
			return
		}
		s.Nonces[name] = a.now() + 600
		reserved = true
	})
	if !reserved {
		fail(401, "replay_detected")
	}
	return origin
}
func (a *Application) dispatch(s *State, sender string, request Request, body Object) Outcome {
	parts := strings.Split(request.path(), "/")
	endpoint := parts[len(parts)-1]
	p := getPeer(s, sender)
	sourceAllowed(p, endpoint, request.Source)
	bucket := a.now() / 60
	rate := s.Rates[sender]
	if rate == nil || rate.Bucket != bucket {
		rate = &Rate{Bucket: bucket}
		s.Rates[sender] = rate
	}
	if rate.Count >= a.Config.RequestsPerMinute {
		result := rejected(429, "rate_limited", body["operation_id"])
		result.Body["retry_after"] = 60 - a.now()%60
		return result
	}
	rate.Count++
	if request.path() != "/oncf/v1/"+endpoint {
		fail(404, "not_found")
	}
	if endpoint == "health" {
		fields(body, "protocol_version", "requesting_domain")
		if str(body, "requesting_domain") != sender {
			invalid()
		}
		return Outcome{200, a.health(s, sender)}
	}
	if endpoint == "federation-requests" {
		return a.negotiate(s, sender, body)
	}
	if !a.authorized(p) {
		fail(403, "unauthorized")
	}
	if endpoint == "control" {
		return a.control(s, sender, body)
	}
	if endpoint == "batch" {
		return a.batch(s, sender, body)
	}
	expected, ok := map[string]string{"comments": "create", "updates": "update", "deletions": "delete", "skips": "skip"}[endpoint]
	if !ok {
		fail(404, "not_found")
	}
	if body["operation"] != expected {
		invalid()
	}
	return a.process(s, sender, body)
}
func (a *Application) batch(s *State, sender string, body Object) Outcome {
	fields(body, "protocol_version", "operations")
	operations := list(body["operations"])
	if len(operations) == 0 {
		invalid()
	}
	if len(operations) > 100 {
		fail(413, "payload_too_large")
	}
	ids := map[string]bool{}
	for _, item := range operations {
		op := obj(item)
		if value, ok := op["operation"].(string); ok && contains(strings.Fields("federation.pause federation.resume federation.request federation.confirm federation.cancel"), value) {
			invalid()
		}
		if validUUID(op["operation_id"]) {
			id := str(op, "operation_id")
			if ids[id] {
				invalid()
			}
			ids[id] = true
		}
	}
	outcomes := make([]Outcome, len(operations))
	for i, item := range operations {
		op := obj(item)
		if op["protocol_version"] != Version {
			outcomes[i] = rejected(400, "invalid_request", op["operation_id"])
		} else {
			outcomes[i] = a.process(s, sender, op)
		}
	}
	rows := []any{}
	for i, result := range outcomes {
		id, _ := result.Body["operation_id"].(string)
		if record := s.Operations[sender+"|"+id]; record != nil && result.HTTP == 202 && record.Result != nil {
			result = clone(*record.Result)
		}
		row := clone(result.Body)
		delete(row, "protocol_version")
		row["index"] = i
		row["http_status"] = result.HTTP
		rows = append(rows, row)
	}
	result := outcome(200, "processed", "batch_processed", nil)
	result.Body["results"] = rows
	return result
}
func (a *Application) signed(request Request, sender string, result Outcome) Response {
	id := "invalid"
	func() {
		defer func() { _ = recover() }()
		candidate := header(request.Headers, "ONCF-Request-Id")
		if validUUID(candidate) {
			id = candidate
		}
	}()
	raw, time := encode(result.Body), a.time()
	digest := sha(raw)
	headers := http.Header{"Content-Type": {"application/json"}, "Cache-Control": {"no-store"}, "ONCF-Domain": {a.Config.Domain}, "ONCF-Key-Id": {a.Config.KeyID}, "ONCF-Timestamp": {time}, "ONCF-Request-Id": {id}, "ONCF-Content-Hash": {digest}, "ONCF-Signature": {sign(responseInput(Version, result.HTTP, request.Method, request.path(), a.Config.Domain, sender, a.Config.KeyID, time, id, digest), a.Identity.Secret)}}
	if result.HTTP == 202 || result.HTTP == 429 {
		headers["Retry-After"] = []string{strconv.FormatInt(positive(result.Body, "retry_after"), 10)}
	}
	return Response{result.HTTP, headers, raw}
}
