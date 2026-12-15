package oncf

import (
	"context"
	"crypto/subtle"
	"net/http"
	"strings"
)

func base(operation string) Object {
	return Object{"protocol_version": Version, "operation": operation, "operation_id": NewUUID()}
}
func operationEndpoint(kind string) string {
	endpoint, ok := map[string]string{"create": "federation", "update": "updates", "delete": "deletions", "skip": "skips"}[kind]
	if !ok {
		invalid()
	}
	return endpoint
}
func (a *Application) adminHandle(ctx context.Context, request Request) (response Response) {
	defer func() {
		if value := recover(); value != nil {
			result := rejected(500, "internal_error", nil)
			if e, ok := value.(*ProtocolError); ok {
				result = rejected(e.HTTP, e.Code, nil)
			}
			response = Response{result.HTTP, http.Header{"Content-Type": {"application/json"}, "Cache-Control": {"no-store"}}, encode(result.Body)}
		}
	}()
	if a.Config.AdminToken == "" {
		fail(404, "not_found")
	}
	token := func() (value string) {
		defer func() {
			if recover() != nil {
				fail(403, "unauthorized")
			}
		}()
		return header(request.Headers, "Authorization")
	}()
	if subtle.ConstantTimeCompare([]byte(token), []byte("Bearer "+a.Config.AdminToken)) != 1 {
		fail(403, "unauthorized")
	}
	if strings.ContainsAny(request.Target, "?#%") || len(request.Body) > BodyLimit {
		invalid()
	}
	route := strings.Split(strings.Trim(request.path(), "/"), "/")[2:]
	var body any
	if request.Method == "GET" && len(route) == 1 && contains(strings.Fields("peers rules negotiations outgoing_intents outbox operations comments"), route[0]) {
		a.update(func(s *State) {
			switch route[0] {
			case "peers":
				body = clone(s.Peers)
			case "rules":
				body = clone(s.Rules)
			case "negotiations":
				body = clone(s.Negotiations)
			case "outgoing_intents":
				body = clone(s.OutgoingIntents)
			case "outbox":
				body = clone(s.Outbox)
			case "operations":
				body = clone(s.Operations)
			case "comments":
				body = clone(s.Comments)
			}
		})
	} else if request.Method == "POST" {
		raw := request.Body
		if len(raw) == 0 {
			raw = []byte("{}")
		}
		body = a.adminPost(ctx, route, obj(mustJSON(raw)))
	} else {
		fail(404, "not_found")
	}
	return Response{200, http.Header{"Content-Type": {"application/json"}, "Cache-Control": {"no-store"}}, encode(body)}
}
func (a *Application) adminPost(ctx context.Context, route []string, value Object) Object {
	if len(route) == 1 && route[0] == "blocks" {
		origin, author := domain(str(value, "domain")), str(value, "author_id")
		blocked := boolValue(value["blocked"])
		a.update(func(s *State) { s.Blocks[origin+"|"+author] = blocked })
		return Object{"saved": true}
	}
	if len(route) < 2 {
		fail(404, "not_found")
	}
	origin := domain(route[1])
	var result Object
	if len(route) == 3 && route[0] == "peers" {
		action := route[2]
		var health Object
		if action == "enable-outgoing" {
			health = a.remoteHealth(ctx, origin, nil)
		}
		a.update(func(s *State) {
			p := getPeer(s, origin)
			switch action {
			case "rules":
				a.rules(s, origin, value)
			case "activate":
				if s.OutgoingIntents[origin] != nil {
					fail(409, "federation_request_conflict")
				}
				for _, request := range s.Negotiations {
					a.expireRequest(request)
					if request.RequestingDomain == origin && openRequest(request) {
						a.decide(s, origin, request.RequestID, false, "")
					}
				}
				a.activate(s, origin, uuid(value, "relationship_id"), uuid(value, "agreement_id"), false)
			case "revoke":
				a.revoke(s, origin)
			case "pause":
				p.Outgoing = false
				a.queueControl(s, origin, true)
			case "enable-outgoing":
				if !a.authorized(p) || p.PreparedUntil != "" || !matchingHealth(p, health) {
					fail(409, "agreement_mismatch")
				}
				p.Outgoing = true
				a.queueControl(s, origin, false)
				if intent := s.OutgoingIntents[origin]; intent != nil && intent.RequestState == "confirmed" {
					delete(s.OutgoingIntents, origin)
				}
			case "acceptance":
				p.Accepting = boolValue(value["accepting"])
			default:
				fail(404, "not_found")
			}
			result = a.health(s, origin)
		})
		return result
	}
	if len(route) == 4 && route[0] == "negotiations" && contains([]string{"accept", "reject"}, route[3]) {
		var decisionErr error
		a.update(func(s *State) {
			decisionErr = func() (err error) {
				defer recoverError(&err)
				agreement := ""
				if route[3] == "accept" {
					agreement = uuid(value, "agreement_id")
				}
				a.decide(s, origin, route[2], route[3] == "accept", agreement)
				return nil
			}()
		})
		if decisionErr != nil {
			panic(decisionErr)
		}
		return Object{"saved": true}
	}
	if len(route) == 3 && route[0] == "requests" {
		return a.outgoingRequest(ctx, origin, route[2])
	}
	if len(route) == 2 && route[0] == "outbox" {
		body := a.outgoingBody(value)
		a.update(func(s *State) {
			if !a.authorized(getPeer(s, origin)) {
				fail(403, "unauthorized")
			}
			result = Object{"operation_id": a.enqueue(s, origin, body, operationEndpoint(str(body, "operation")))}
		})
		return result
	}
	if len(route) == 4 && route[0] == "outbox" {
		a.update(func(s *State) {
			item := s.Outbox[origin+"|"+route[2]]
			if item == nil {
				fail(404, "not_found")
			}
			if route[3] == "recover" {
				if item.Body == nil || !unresolved(item.State) {
					fail(409, "federation_request_closed")
				}
				item.ExplicitRecovery = true
				item.State = "queued"
				item.NextAt = max(item.NextAt, a.now())
				result = Object{"saved": true}
				return
			}
			code := ""
			if item.Result != nil {
				code = optionalString(item.Result.Body, "code")
			}
			if route[3] != "replace" || value["pre_admission_rejection"] != true || item.State != "failed" || item.Sequence == 0 || !contains(strings.Fields("invalid_request payload_too_large unsupported_capability recovery_requires_create"), code) {
				fail(409, "sequence_conflict")
			}
			body := a.outgoingBody(obj(value["operation"]))
			if body["comment_id"] != item.CommentID {
				invalid()
			}
			body["operation_id"] = NewUUID()
			body["sequence"] = item.Sequence
			id := a.enqueue(s, origin, body, operationEndpoint(str(body, "operation")))
			item.State = "replaced"
			result = Object{"operation_id": id}
		})
		return result
	}
	fail(404, "not_found")
	return nil
}
func (a *Application) outgoingBody(value Object) Object {
	fields(value, "operation", "operation_id", "protocol_version", "comment_id", "comment", "update_type")
	body := clone(value)
	body["protocol_version"] = Version
	if !has(body, "operation_id") {
		body["operation_id"] = NewUUID()
	}
	uuid(body, "operation_id")
	kind := str(body, "operation")
	operationEndpoint(kind)
	commentID(str(body, "comment_id"), a.Config.Domain)
	if kind == "create" || kind == "update" {
		comment := obj(body["comment"])
		if str(comment, "id") != body["comment_id"] || (kind == "create" && has(body, "update_type")) || (kind == "update" && !contains([]string{"content", "votes"}, str(body, "update_type"))) {
			invalid()
		}
		validateComment(comment, kind == "create", optionalString(body, "update_type"), a.Config.Domain)
	} else if has(body, "comment") || has(body, "update_type") {
		invalid()
	}
	return body
}
func (a *Application) queueControl(s *State, origin string, pause bool) {
	p := getPeer(s, origin)
	if !a.authorized(p) {
		fail(403, "unauthorized")
	}
	if p.OutboundControlSequence >= MaxInteger {
		fail(409, "sequence_conflict")
	}
	p.OutboundControlSequence++
	kind := "federation.resume"
	if pause {
		kind = "federation.pause"
	}
	body := base(kind)
	body["control_sequence"] = p.OutboundControlSequence
	body["reason"] = "Administrator action"
	body["timestamp"] = a.time()
	a.enqueue(s, origin, body, "control")
}
func (a *Application) outgoingRequest(ctx context.Context, origin, action string) Object {
	if action == "start" && a.remote(ctx, origin, true)["supports_automatic_federation"] != true {
		fail(503, "federation_requests_disabled")
	}
	var result Object
	a.update(func(s *State) {
		intent, p := s.OutgoingIntents[origin], getPeer(s, origin)
		var body Object
		administrative := func(kind string) Object {
			body := base(kind)
			body["requesting_domain"] = a.Config.Domain
			body["target_domain"] = origin
			return body
		}
		if action == "start" {
			if intent != nil {
				fail(409, "federation_request_conflict")
			}
			if a.authorized(p) {
				fail(409, "federation_request_closed")
			}
			for _, request := range s.Negotiations {
				a.expireRequest(request)
				if request.RequestingDomain == origin && openRequest(request) {
					fail(409, "federation_request_conflict")
				}
			}
			body = administrative("federation.request")
			body["contact_emails"] = toArray(a.Config.ContactEmails)
			s.OutgoingIntents[origin] = &Intent{RequestID: str(body, "operation_id"), RequestState: "pending"}
		} else {
			if intent == nil {
				fail(404, "not_found")
			}
			switch action {
			case "resolve":
				if !contains(strings.Fields("confirmed rejected expired cancelled"), intent.RequestState) {
					fail(409, "federation_request_conflict")
				}
				delete(s.OutgoingIntents, origin)
				result = Object{"saved": true}
				return
			case "confirm":
				if intent.ConfirmationID != "" {
					result = Object{"operation_id": intent.ConfirmationID}
					return
				}
				if intent.RequestState != "accepted" || intent.Withdrawn {
					fail(409, "federation_not_accepted")
				}
				expires, _ := stamp(intent.ExpiresAt, true)
				if expires <= a.now() {
					fail(409, "federation_request_closed")
				}
				a.activate(s, origin, intent.RequestID, intent.AgreementID, false)
				p.PreparedUntil = intent.ExpiresAt
				body = administrative("federation.confirm")
				body["request_operation_id"] = intent.RequestID
				body["agreement_id"] = intent.AgreementID
				intent.ConfirmationID = str(body, "operation_id")
			case "cancel":
				if intent.ConfirmationID != "" {
					fail(409, "federation_request_conflict")
				}
				if intent.CancellationID != "" {
					result = Object{"operation_id": intent.CancellationID}
					return
				}
				body = administrative("federation.cancel")
				body["request_operation_id"] = intent.RequestID
				intent.CancellationID = str(body, "operation_id")
				intent.Withdrawn = true
				p.Outgoing = false
				if p.PreparedUntil != "" {
					p.Authorized = false
				}
				if initial := s.Outbox[origin+"|"+intent.RequestID]; initial != nil && initial.State != "complete" {
					initial.State = "withdrawn"
				}
			default:
				fail(404, "not_found")
			}
		}
		result = Object{"operation_id": a.enqueue(s, origin, body, "federation_requests")}
	})
	return result
}

// Expire performs maintenance without making network requests.
func (a *Application) Expire() (err error) {
	defer recoverError(&err)
	a.update(func(s *State) {
		a.expireOperations(s)
		for _, request := range s.Negotiations {
			a.expireRequest(request)
		}
	})
	return nil
}
