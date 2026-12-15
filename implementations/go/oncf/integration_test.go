package oncf

import (
	"bytes"
	"context"
	"fmt"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

func send(t *testing.T, a *Application, origin, endpoint string, body Object) Outcome {
	t.Helper()
	result, err := a.Send(context.Background(), origin, endpoint, body)
	if err != nil {
		t.Fatal(err)
	}
	return result
}
func tick(t *testing.T, a *Application) {
	t.Helper()
	if err := a.Tick(context.Background()); err != nil {
		t.Fatal(err)
	}
}
func queue(t *testing.T, a *Application, body Object) string {
	t.Helper()
	delete(body, "sequence")
	return str(admin(t, a, "outbox/b.example", body), "operation_id")
}
func TestSignedDeliveryAndReplay(t *testing.T) {
	a, b, network, _ := connect(t)
	requireCode(t, send(t, a, "b.example", "federation", create("a.example", "c")), "success")
	var request Request
	for _, call := range network.calls {
		if call.request.path() == "/oncf/v1/comments" {
			request = call.request
		}
	}
	response := b.Handle(context.Background(), request)
	requireEqual(t, response.Status, 401)
	requireEqual(t, obj(mustJSON(response.Body))["code"], "replay_detected")
}
func TestUnaffiliatedHealth(t *testing.T) {
	network := newNetwork()
	a := makeApp(t, "a.example", nil, network)
	makeApp(t, "b.example", nil, network)
	health, err := a.Health(context.Background(), "b.example")
	if err != nil {
		t.Fatal(err)
	}
	requireEqual(t, health["authorized"], false)
	requireEqual(t, health["relationship_id"], nil)
	requireEqual(t, health["agreement_id"], nil)
	for _, name := range linkNames {
		requireEqual(t, obj(health["capabilities"])[name], false)
	}
	requireCode(t, send(t, a, "b.example", "federation", create("a.example", "c")), "unauthorized")
	requireCode(t, send(t, a, "b.example", "health", Object{"protocol_version": Version, "requesting_domain": "third.example"}), "invalid_request")
}
func TestBatchIsolationAndFinalSnapshots(t *testing.T) {
	a, b, _, _ := connect(t)
	large := create("a.example", "large")
	obj(large["comment"])["content"] = strings.Repeat("x", 20001)
	result := send(t, a, "b.example", "batch", Object{"protocol_version": Version, "operations": []any{large, create("a.example", "c"), Object{}}})
	rows := list(result.Body["results"])
	for i, expected := range []int64{413, 200, 400} {
		requireEqual(t, obj(rows[i])["http_status"], expected)
	}
	result = send(t, a, "b.example", "batch", Object{"protocol_version": Version, "operations": []any{update(3, "a.example"), update(2, "a.example")}})
	for _, row := range list(result.Body["results"]) {
		requireEqual(t, obj(row)["http_status"], 200)
	}
	requireEqual(t, inspect(b).Comments["c@a.example"]["content"], "edit-3")
}
func TestInvalidBatchWrappersAreAtomic(t *testing.T) {
	for _, mode := range []string{"administrative", "duplicate UUID", "count", "nonobject", "empty", "unknown wrapper"} {
		t.Run(mode, func(t *testing.T) {
			a, b, _, _ := connect(t)
			body := create("a.example", "c")
			batch := Object{"protocol_version": Version, "operations": []any{body}}
			switch mode {
			case "administrative":
				batch["operations"] = []any{body, Object{"operation": "federation.confirm"}}
			case "duplicate UUID":
				batch["operations"] = []any{body, body}
			case "count":
				values := []any{}
				for i := 0; i < 101; i++ {
					values = append(values, body)
				}
				batch["operations"] = values
			case "nonobject":
				batch["operations"] = []any{body, true}
			case "empty":
				batch["operations"] = []any{}
			case "unknown wrapper":
				batch["unknown"] = true
			}
			result := send(t, a, "b.example", "batch", batch)
			if result.HTTP != 400 && result.HTTP != 413 {
				t.Fatal(result)
			}
			if len(inspect(b).Operations) != 0 {
				t.Fatal("malformed wrapper admitted operations")
			}
		})
	}
}
func TestResponseHeaderTampering(t *testing.T) {
	for _, name := range []string{"ONCF-Domain", "ONCF-Request-Id", "ONCF-Content-Hash", "ONCF-Signature", "ONCF-Timestamp", "ONCF-Key-Id"} {
		t.Run(name, func(t *testing.T) {
			a, _, network, _ := connect(t)
			network.intercept = func(_ string, request Request, response Response) Response {
				if request.Method == "POST" {
					for key := range response.Headers {
						if strings.EqualFold(key, name) {
							delete(response.Headers, key)
						}
					}
					response.Headers[name] = []string{"invalid"}
				}
				return response
			}
			if _, err := a.Health(context.Background(), "b.example"); err == nil {
				t.Fatal("tampered response accepted")
			}
		})
	}
}
func TestOutboxRejectsTamperedBodies(t *testing.T) {
	a, _, network, _ := connect(t)
	id := queue(t, a, create("a.example", "c"))
	network.intercept = func(_ string, request Request, response Response) Response {
		if request.path() == "/oncf/v1/comments" {
			response.Body = []byte(`{}`)
		}
		return response
	}
	tick(t, a)
	item := inspect(a).Outbox["b.example|"+id]
	if item.State == "complete" || item.Body == nil || item.LastError != "invalid_signature" {
		t.Fatal(item)
	}
}
func TestPeerWideCooldownAndRecoveryDeadline(t *testing.T) {
	a, b, network, clock := connect(t)
	b.Config.RequestsPerMinute = 0
	result := send(t, a, "b.example", "federation", create("a.example", "c"))
	requireEqual(t, result.HTTP, 429)
	count := len(network.calls)
	if _, err := a.Health(context.Background(), "b.example"); err == nil {
		t.Fatal("health ignored peer cooldown")
	}
	requireEqual(t, len(network.calls), count)
	clock.advance(positive(result.Body, "retry_after"))
	b.Config.RequestsPerMinute = 600
	health, err := a.Health(context.Background(), "b.example")
	if err != nil || health["authorized"] != true {
		t.Fatal(err, health)
	}
	id := queue(t, a, create("a.example", "c"))
	a.update(func(s *State) {
		item := s.Outbox["b.example|"+id]
		item.State = "pending"
		item.NextAt = clock.Now().Unix() + 300
	})
	admin(t, a, "outbox/b.example/"+id+"/recover", nil)
	requireEqual(t, inspect(a).Outbox["b.example|"+id].NextAt, clock.Now().Unix()+300)
}
func TestLargestRetryIntervalDoesNotOverflowState(t *testing.T) {
	a, b, network, _ := connect(t)
	network.intercept = func(_ string, request Request, response Response) Response {
		if request.Method == "POST" {
			result := rejected(429, "rate_limited", nil)
			result.Body["retry_after"] = MaxInteger
			return b.signed(request, "a.example", result)
		}
		return response
	}
	id := queue(t, a, create("a.example", "c"))
	tick(t, a)
	s := inspect(a)
	requireEqual(t, s.PeerCooldowns["b.example"], MaxInteger)
	requireEqual(t, s.Outbox["b.example|"+id].NextAt, MaxInteger)
}
func TestOutboxAllocatesOnSendAndKeepsQueueOrder(t *testing.T) {
	a, b, _, _ := connect(t)
	firstID := queue(t, a, create("a.example", "c"))
	secondID := queue(t, a, update(2, "a.example"))
	if has(inspect(a).Outbox["b.example|"+firstID].Body, "sequence") {
		t.Fatal("unsent operation has a sequence")
	}
	tick(t, a)
	s := inspect(a)
	requireEqual(t, s.Outbox["b.example|"+firstID].Sequence, 1)
	requireEqual(t, s.Outbox["b.example|"+secondID].Sequence, 2)
	if s.Outbox["b.example|"+secondID].Body != nil {
		t.Fatal("completed payload retained")
	}
	requireEqual(t, inspect(b).Comments["c@a.example"]["content"], "edit-2")
}
func TestOutgoingAndIncomingPausesAreIndependent(t *testing.T) {
	a, b, _, _ := connect(t)
	admin(t, b, "peers/a.example/acceptance", Object{"accepting": false})
	id := queue(t, a, create("a.example", "c"))
	tick(t, a)
	if has(inspect(a).Outbox["b.example|"+id].Body, "sequence") {
		t.Fatal("paused send allocated a sequence")
	}
	queue(t, a, op("delete", 2, "c@a.example"))
	tick(t, a)
	if !inspect(b).Streams["c@a.example"].Deleted {
		t.Fatal("pause prevented deletion")
	}
	admin(t, a, "peers/b.example/pause", nil)
	tick(t, a)
	p := inspect(b).Peers["a.example"]
	if p.RemoteOutgoing || !p.Outgoing || p.Accepting {
		t.Fatal("control affected the wrong direction", p)
	}
}
func TestHealthMismatchPreventsSending(t *testing.T) {
	a, b, _, _ := connect(t)
	b.update(func(s *State) { s.Peers["a.example"].RelationshipID = NewUUID() })
	id := queue(t, a, create("a.example", "c"))
	tick(t, a)
	requireEqual(t, inspect(a).Outbox["b.example|"+id].LastError, "federation_paused")
	requireEqual(t, len(inspect(b).Operations), 0)
}
func TestSevenDayExplicitRecoveryRetainsOriginalOperation(t *testing.T) {
	a, _, network, clock := connect(t)
	id := queue(t, a, create("a.example", "c"))
	network.intercept = func(_ string, request Request, response Response) Response {
		if request.path() == "/oncf/v1/comments" {
			response.Body = []byte(`{}`)
		}
		return response
	}
	tick(t, a)
	body := inspect(a).Outbox["b.example|"+id].Body
	clock.advance(604800)
	tick(t, a)
	requireEqual(t, inspect(a).Outbox["b.example|"+id].State, "recovery_required")
	admin(t, a, "outbox/b.example/"+id+"/recover", nil)
	requireEqual(t, inspect(a).Outbox["b.example|"+id].Body, body)
	network.intercept = nil
	tick(t, a)
	requireEqual(t, inspect(a).Outbox["b.example|"+id].State, "complete")
}
func TestUnresolvedDeletionCannotBeSkipped(t *testing.T) {
	a, _, _, clock := connect(t)
	a.update(func(s *State) { s.OutboundSequences["b.example|c@a.example"] = 1 })
	deleteID := queue(t, a, op("delete", 2, "c@a.example"))
	a.update(func(s *State) {
		item := s.Outbox["b.example|"+deleteID]
		item.FirstSent = clock.Now().Unix()
		item.NextAt = clock.Now().Unix() + 300
	})
	skipID := queue(t, a, op("skip", 3, "c@a.example"))
	tick(t, a)
	requireEqual(t, inspect(a).Outbox["b.example|"+skipID].LastError, "delete_requires_recovery")
}
func TestPreAdmissionReplacementUsesNewIDAtSameSequence(t *testing.T) {
	a, b, _, _ := connect(t)
	id := queue(t, a, create("a.example", "c"))
	a.update(func(s *State) {
		item := s.Outbox["b.example|"+id]
		item.State = "failed"
		item.Sequence = 1
		item.CommentID = "c@a.example"
		item.Result = &Outcome{400, Object{"code": "invalid_request"}}
		item.Body = nil
	})
	corrected := create("a.example", "c")
	delete(corrected, "sequence")
	result := admin(t, a, "outbox/b.example/"+id+"/replace", Object{"pre_admission_rejection": true, "operation": corrected})
	if result["operation_id"] == id {
		t.Fatal("replacement reused rejected identity")
	}
	replacement := inspect(a).Outbox["b.example|"+str(result, "operation_id")]
	requireEqual(t, replacement.Body["sequence"], 1)
	tick(t, a)
	requireEqual(t, inspect(b).Streams["c@a.example"].Watermark, 1)
}
func TestAutomaticNegotiationEndToEnd(t *testing.T) {
	network, clock := newNetwork(), newClock()
	a, b := makeApp(t, "a.example", clock, network), makeApp(t, "b.example", clock, network)
	agreement := NewUUID()
	admin(t, a, "peers/b.example/rules", manualRules(agreement))
	admin(t, b, "peers/a.example/rules", manualRules(agreement))
	id := str(admin(t, a, "requests/b.example/start", nil), "operation_id")
	tick(t, a)
	requireEqual(t, inspect(a).OutgoingIntents["b.example"].RequestState, "pending")
	admin(t, b, "negotiations/a.example/"+id+"/accept", Object{"agreement_id": agreement})
	if inspect(b).Peers["a.example"].Authorized {
		t.Fatal("approval granted premature authorization")
	}
	clock.advance(60)
	tick(t, a)
	requireEqual(t, inspect(a).OutgoingIntents["b.example"].RequestState, "accepted")
	admin(t, a, "requests/b.example/confirm", nil)
	if inspect(a).Peers["b.example"].PreparedUntil == "" {
		t.Fatal("confirmation not durably prepared")
	}
	tick(t, a)
	p := inspect(a).Peers["b.example"]
	if !p.ConfirmationVerified || p.PreparedUntil != "" || p.Outgoing || !inspect(b).Peers["a.example"].Authorized {
		t.Fatal("confirmation or health reconciliation failed")
	}
	admin(t, a, "peers/b.example/enable-outgoing", nil)
	queue(t, a, create("a.example", "c"))
	tick(t, a)
	requireEqual(t, inspect(b).Comments["c@a.example"]["content"], "Hello\nworld")
}
func TestCancelledOutgoingIntentAndFeatureWithdrawal(t *testing.T) {
	network := newNetwork()
	a, b := makeApp(t, "a.example", nil, network), makeApp(t, "b.example", nil, network)
	admin(t, a, "requests/b.example/start", nil)
	tick(t, a)
	b.Config.AutomaticFederation = false
	admin(t, a, "requests/b.example/cancel", nil)
	tick(t, a)
	if inspect(a).OutgoingIntents["b.example"] != nil {
		t.Fatal("cancelled intent retained")
	}
	for _, request := range inspect(b).Negotiations {
		requireEqual(t, request.State, "cancelled")
	}
}
func TestRevocationWithdrawsUnsentConfirmation(t *testing.T) {
	network, clock := newNetwork(), newClock()
	a, b := makeApp(t, "a.example", clock, network), makeApp(t, "b.example", clock, network)
	agreement := NewUUID()
	admin(t, a, "peers/b.example/rules", manualRules(agreement))
	admin(t, b, "peers/a.example/rules", manualRules(agreement))
	id := str(admin(t, a, "requests/b.example/start", nil), "operation_id")
	tick(t, a)
	admin(t, b, "negotiations/a.example/"+id+"/accept", Object{"agreement_id": agreement})
	clock.advance(60)
	tick(t, a)
	confirmation := str(admin(t, a, "requests/b.example/confirm", nil), "operation_id")
	admin(t, a, "peers/b.example/revoke", nil)
	tick(t, a)
	requireEqual(t, inspect(a).Outbox["b.example|"+confirmation].State, "withdrawn")
	requireEqual(t, inspect(b).Negotiations["a.example|"+id].State, "accepted")
	if inspect(b).Peers["a.example"].Authorized {
		t.Fatal("withdrawn confirmation granted remote permission")
	}
}
func TestRevocationDoesNotTrustHistoricalActivation(t *testing.T) {
	a, b, _, _ := connect(t)
	admin(t, a, "peers/b.example/revoke", nil)
	if inspect(a).Rules["b.example"].Valid {
		t.Fatal("revoked rule remained valid")
	}
	requireCode(t, send(t, b, "a.example", "federation", create("b.example", "c")), "unauthorized")
}
func TestDiscoveryContinuityAndIrreversibleRevocation(t *testing.T) {
	a, b, network, _ := connect(t)
	a.remote(context.Background(), "b.example", false)
	network.intercept = func(domain string, request Request, response Response) Response {
		if domain == "b.example" && request.Method == "GET" {
			document := obj(mustJSON(response.Body))
			obj(list(document["public_keys"])[0])["public_key"] = a.Identity.Public
			response.Body = encode(document)
		}
		return response
	}
	if err := func() (err error) {
		defer recoverError(&err)
		a.remote(context.Background(), "b.example", true)
		return nil
	}(); err == nil {
		t.Fatal("key material change accepted")
	}
	network.intercept = func(domain string, request Request, response Response) Response {
		if domain == "b.example" && request.Method == "GET" {
			document := obj(mustJSON(response.Body))
			obj(list(document["public_keys"])[0])["status"] = "revoked"
			response.Body = encode(document)
		}
		return response
	}
	a.remote(context.Background(), "b.example", true)
	network.intercept = nil
	a.remote(context.Background(), "b.example", true)
	if err := func() (err error) {
		defer recoverError(&err)
		a.remoteKey(context.Background(), "b.example", b.Config.KeyID)
		return nil
	}(); err == nil {
		t.Fatal("revoked key resurrected")
	}
}
func TestSourcePolicyAndTrustedProxyChain(t *testing.T) {
	a, b, _, _ := connect(t)
	b.update(func(s *State) { s.Peers["a.example"].SourceIPs = []string{"203.0.113.0/24"} })
	requireCode(t, send(t, a, "b.example", "federation", create("a.example", "c")), "source_ip_not_allowed")
	if _, err := a.Health(context.Background(), "b.example"); err != nil {
		t.Fatal(err)
	}
	b.Config.TrustedProxies = []string{"127.0.0.0/8", "10.0.0.0/8"}
	requireEqual(t, b.source("127.0.0.1", "198.51.100.1, 10.1.2.3"), "198.51.100.1")
	requireEqual(t, b.source("203.0.113.1", "198.51.100.1"), "203.0.113.1")
	if !inNetwork("::ffff:192.0.2.1", "192.0.2.0/24") {
		t.Fatal("mapped IPv4 source was not normalized")
	}
}
func TestSecurityHeaderDuplicatesAndCommas(t *testing.T) {
	for _, values := range [][]string{{"one", "two"}, {"one,two"}, {" leading"}, {"trailing "}, {"bad\r\nvalue"}} {
		t.Run(fmt.Sprint(values), func(t *testing.T) {
			err := func() (err error) {
				defer recoverError(&err)
				header(http.Header{"ONCF-Domain": values}, "oncf-domain")
				return nil
			}()
			if err == nil {
				t.Fatal("malformed header accepted")
			}
		})
	}
}
func TestFreshnessWindow(t *testing.T) {
	a := makeApp(t, "receiver.example", nil, nil)
	for _, offset := range []int64{-300, 60} {
		a.fresh(timestamp(a.now() + offset))
	}
	for _, offset := range []int64{-301, 61} {
		if err := func() (err error) { defer recoverError(&err); a.fresh(timestamp(a.now() + offset)); return nil }(); err == nil {
			t.Fatal("stale timestamp accepted")
		}
	}
}
func TestSpecialIPRejection(t *testing.T) {
	for _, address := range []string{"127.0.0.1", "10.0.0.1", "172.16.0.1", "192.168.0.1", "169.254.169.254", "100.64.0.1", "198.51.100.1", "192.0.2.1", "::1", "fc00::1", "fe80::1", "2001:db8::1", "::ffff:8.8.8.8", "127.1", "2130706433", "224.0.0.1"} {
		t.Run(address, func(t *testing.T) {
			if publicAddress(address) {
				t.Fatal("special-use destination accepted")
			}
		})
	}
	for _, address := range []string{"8.8.8.8", "2606:4700:4700::1111"} {
		if !publicAddress(address) {
			t.Fatal("public destination rejected", address)
		}
	}
	for _, address := range []string{"https://127.0.0.1/", "http://example.com/", "https://example.com/?callback=1"} {
		if _, err := (PublicHTTPS{}).Exchange(context.Background(), "GET", address, nil, nil); err == nil {
			t.Fatal("unsafe production destination accepted")
		}
	}
}
func TestWorkerLeaseExclusionAndAsyncFence(t *testing.T) {
	a, _, network, clock := connect(t)
	lease, err := a.acquireLease()
	if err != nil {
		t.Fatal(err)
	}
	if _, err = a.acquireLease(); err == nil {
		t.Fatal("competing worker acquired lease")
	}
	lease.Release()
	id := queue(t, a, create("a.example", "c"))
	network.intercept = func(_ string, request Request, response Response) Response {
		if request.path() == "/oncf/v1/health" {
			clock.advance(180)
		}
		return response
	}
	if err = a.Tick(context.Background()); err == nil || !strings.Contains(err.Error(), "lease was lost") {
		t.Fatal("expired worker was not fenced", err)
	}
	requireEqual(t, inspect(a).Outbox["b.example|"+id].Attempts, 0)
	if inspect(a).WorkerLease != nil {
		t.Fatal("worker lease retained after failure")
	}
}
func TestNativeHTTPAdapter(t *testing.T) {
	app := makeApp(t, "receiver.example", nil, nil)
	server := httptest.NewServer(app)
	defer server.Close()
	client := server.Client()
	for _, tc := range []struct {
		method, path string
		body         []byte
		headers      http.Header
		status       int
	}{{"GET", "/.well-known/oncf.json", nil, nil, 200}, {"GET", "/admin/oncf/peers", nil, nil, 403}, {"GET", "/admin/oncf/peers", nil, http.Header{"Authorization": {"Bearer test-secret"}}, 200}, {"POST", "/oncf/v1/health?x=1", []byte(`{}`), http.Header{"Content-Type": {"application/json"}}, 400}, {"POST", "/oncf/v1/health", bytes.Repeat([]byte(" "), BodyLimit+1), http.Header{"Content-Type": {"application/json"}}, 413}, {"POST", "/oncf/v1/health", []byte(`{}`), http.Header{"Content-Type": {"application/json", "application/json"}}, 400}} {
		t.Run(tc.path+fmt.Sprint(tc.status), func(t *testing.T) {
			request, err := http.NewRequest(tc.method, server.URL+tc.path, bytes.NewReader(tc.body))
			if err != nil {
				t.Fatal(err)
			}
			request.Header = tc.headers
			response, err := client.Do(request)
			if err != nil {
				t.Fatal(err)
			}
			raw, err := io.ReadAll(response.Body)
			response.Body.Close()
			if err != nil {
				t.Fatal(err)
			}
			requireEqual(t, response.StatusCode, tc.status)
			if tc.method == "POST" {
				h := func(name string) string { return header(response.Header, name) }
				if !verify(responseInput(Version, response.StatusCode, tc.method, strings.SplitN(tc.path, "?", 2)[0], app.Config.Domain, "unknown", h("ONCF-Key-Id"), h("ONCF-Timestamp"), h("ONCF-Request-Id"), sha(raw)), h("ONCF-Signature"), app.Identity.Public) {
					t.Fatal("HTTP error signature mismatch")
				}
			}
		})
	}
}
