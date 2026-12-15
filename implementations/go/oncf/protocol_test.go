package oncf

import (
	"bytes"
	"crypto/ed25519"
	"crypto/rand"
	"crypto/x509"
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"sync"
	"testing"
)

func jsonNumber(value int64) string { return strconv.FormatInt(value, 10) }
func fixture(t *testing.T, name string) Object {
	t.Helper()
	raw, err := os.ReadFile(filepath.Join("..", "..", "..", name))
	if err != nil {
		t.Fatal(err)
	}
	return obj(mustJSON(raw))
}
func TestOfficialFingerprints(t *testing.T) {
	for i, item := range list(fixture(t, "TEST_VECTORS.json")["fingerprints"]) {
		f := obj(item)
		t.Run(fmt.Sprint(i), func(t *testing.T) {
			for _, raw := range stringArray(f["bodies_utf8"]) {
				value, err := StrictJSON([]byte(raw))
				if err != nil {
					t.Fatal(err)
				}
				actual, err := Canonical(value)
				if err != nil {
					t.Fatal(err)
				}
				requireEqual(t, actual, f["canonical_utf8"])
				digest, err := Fingerprint(value)
				if err != nil {
					t.Fatal(err)
				}
				requireEqual(t, digest, f["sha256"])
			}
		})
	}
}
func TestOfficialSignedExchanges(t *testing.T) {
	vectors := fixture(t, "TEST_VECTORS.json")
	keys := map[string]string{}
	for _, item := range list(vectors["keys"]) {
		key := obj(item)
		keys[str(key, "domain")] = str(key, "public_key")
	}
	exchanges := append([]any{Object{"request": vectors["request"], "response": vectors["response"]}}, list(vectors["federation_exchanges"])...)
	for i, item := range exchanges {
		exchange := obj(item)
		t.Run(fmt.Sprint(i), func(t *testing.T) {
			request, response := obj(exchange["request"]), obj(exchange["response"])
			r, s := obj(request["headers"]), obj(response["headers"])
			inputs := []string{requestInput(Version, str(request, "method"), str(request, "path"), str(r, "ONCF-Domain"), str(request, "receiver_domain"), str(r, "ONCF-Key-Id"), str(r, "ONCF-Timestamp"), str(r, "ONCF-Nonce"), str(r, "ONCF-Content-Hash"), str(r, "ONCF-Request-Id")), responseInput(Version, int(integer(response["http_status"])), str(request, "method"), str(request, "path"), str(s, "ONCF-Domain"), str(r, "ONCF-Domain"), str(s, "ONCF-Key-Id"), str(s, "ONCF-Timestamp"), str(s, "ONCF-Request-Id"), str(s, "ONCF-Content-Hash"))}
			for index, message := range []Object{request, response} {
				headers := obj(message["headers"])
				requireEqual(t, sha([]byte(str(message, "body_utf8"))), headers["ONCF-Content-Hash"])
				requireEqual(t, inputs[index], message["canonical_utf8"])
				requireEqual(t, fmt.Sprintf("%x", inputs[index]), message["canonical_hex"])
				if !verify(inputs[index], str(headers, "ONCF-Signature"), keys[str(headers, "ONCF-Domain")]) || verify(inputs[index]+"x", str(headers, "ONCF-Signature"), keys[str(headers, "ONCF-Domain")]) {
					t.Fatal("signature fixture failed")
				}
			}
		})
	}
}
func TestStrictJSON(t *testing.T) {
	for _, raw := range []string{`{"a":1,"a":2}`, `{"a":1,"\u0061":2}`, `{"x":-1}`, `{"x":1.0}`, `{"x":1e3}`, `{"x":9007199254740992}`, `{"x":"\ud800"}`, `{"x":"\udc00"}`, `{"x":"\ud800\u0000"}`, `{} {}`, `[1,]`, `{"a":}`, `{"x":01}`, `{"x":NaN}`, `{"x":Infinity}`, "\xef\xbb\xbf{}", "\"\xff\"", strings.Repeat("[", 98) + strings.Repeat("]", 98)} {
		t.Run(fmt.Sprintf("%q", raw), func(t *testing.T) {
			if _, err := StrictJSON([]byte(raw)); err == nil {
				t.Fatal("invalid JSON was accepted")
			}
		})
	}
	value, err := StrictJSON([]byte(`{"\ud800\udc00":1,"\ue000":2,"x":"\n\t","zero":-0,"array":[],"object":{}}`))
	if err != nil {
		t.Fatal(err)
	}
	requireEqual(t, canonical(value), "{\"array\":[],\"object\":{},\"x\":\"\\u000a\\u0009\",\"zero\":0,\"\ue000\":2,\"\U00010000\":1}")
	if fingerprint(Object{"x": "é"}) == fingerprint(Object{"x": "e\u0301"}) {
		t.Fatal("Unicode normalization is forbidden")
	}
}
func TestArticleURLs(t *testing.T) {
	for input, expected := range map[string]string{"HTTPS://NEWS.example/a/?#fragment": "https://news.example/a/?", "https://news.example/a/?utm_source=x": "https://news.example/a/", "https://BÜCHER.example:443/a?x=1&utm_source=x": "https://xn--bcher-kva.example:443/a?x=1", "https://[2606:4700:4700::1111]/a?utm_source=x&x=1#f": "https://[2606:4700:4700::1111]/a?x=1"} {
		t.Run(input, func(t *testing.T) {
			value, err := NormalizeNewsURL(input)
			if err != nil {
				t.Fatal(err)
			}
			requireEqual(t, value, expected)
		})
	}
}
func TestOrderedDrainAndReservations(t *testing.T) {
	a := makeApp(t, "receiver.example", nil, nil)
	authorize(a, "origin.example", "", "")
	first, third := create("origin.example", "c"), update(3, "origin.example")
	requireCode(t, process(a, first), "success")
	requireCode(t, process(a, third), "sequence_gap")
	requireEqual(t, obj(process(a, third).Body["details"])["expected_sequence"], int64(2))
	process(a, update(2, "origin.example"))
	requireCode(t, process(a, third), "success")
	requireEqual(t, inspect(a).Comments["c@origin.example"]["content"], "edit-3")
	requireCode(t, process(a, update(3, "origin.example")), "sequence_conflict")
	requireCode(t, process(a, first), "success")
	changed := clone(first)
	obj(changed["comment"])["content"] = "changed"
	requireCode(t, process(a, changed), "duplicate_operation_conflict")
}
func TestDeletePrecedence(t *testing.T) {
	a := makeApp(t, "receiver.example", nil, nil)
	authorize(a, "origin.example", "", "")
	first, pending := create("origin.example", "c"), update(9, "origin.example")
	process(a, first)
	process(a, pending)
	requireCode(t, process(a, op("delete", 5, "c@origin.example")), "success")
	state := inspect(a)
	if len(state.Comments)+len(state.Payloads) != 0 {
		t.Fatal("deletion retained payloads")
	}
	requireCode(t, process(a, pending), "comment_deleted")
	requireCode(t, process(a, first), "success")
	malformed := update(10, "origin.example")
	malformed["comment"] = nil
	requireCode(t, process(a, malformed), "comment_deleted")
	changed := clone(first)
	obj(changed["comment"])["content"] = "changed"
	requireCode(t, process(a, changed), "duplicate_operation_conflict")
}
func TestUnknownDeleteInstallsPermanentTombstone(t *testing.T) {
	a := makeApp(t, "receiver.example", nil, nil)
	authorize(a, "origin.example", "", "")
	process(a, op("delete", 4, "c@origin.example"))
	requireCode(t, process(a, create("origin.example", "c")), "comment_deleted")
}
func TestSkipAndExpiry(t *testing.T) {
	clock := newClock()
	a := makeApp(t, "receiver.example", clock, nil)
	authorize(a, "origin.example", "", "")
	requireCode(t, process(a, op("skip", 2, "c@origin.example")), "recovery_requires_create")
	process(a, create("origin.example", "c"))
	third := update(3, "origin.example")
	process(a, third)
	clock.advance(604800)
	a.Expire()
	if len(inspect(a).Payloads) != 0 {
		t.Fatal("expired payload retained")
	}
	requireCode(t, process(a, update(3, "origin.example")), "sequence_conflict")
	process(a, update(2, "origin.example"))
	requireCode(t, process(a, third), "success")
	pending := update(5, "origin.example")
	process(a, pending)
	process(a, update(7, "origin.example"))
	process(a, op("skip", 6, "c@origin.example"))
	requireCode(t, process(a, pending), "sequence_skipped")
	requireEqual(t, inspect(a).Comments["c@origin.example"]["content"], "edit-7")
	requireCode(t, process(a, update(4, "origin.example")), "stale_operation")
}
func TestPauseRetryAndDeletion(t *testing.T) {
	a := makeApp(t, "receiver.example", nil, nil)
	authorize(a, "origin.example", "", "")
	first := create("origin.example", "c")
	process(a, first)
	a.update(func(s *State) { getPeer(s, "origin.example").Accepting = false })
	requireCode(t, process(a, first), "success")
	second := update(2, "origin.example")
	requireCode(t, process(a, second), "federation_paused")
	if inspect(a).Operations["origin.example|"+str(second, "operation_id")] != nil {
		t.Fatal("pause retained rejected identity")
	}
	requireCode(t, process(a, op("delete", 5, "c@origin.example")), "success")
}
func TestModerationAndReplies(t *testing.T) {
	a := makeApp(t, "receiver.example", nil, nil)
	authorize(a, "origin.example", "", "")
	a.update(func(s *State) { s.Blocks["origin.example|opaque"] = true })
	requireCode(t, process(a, create("origin.example", "c")), "success")
	requireCode(t, process(a, update(2, "origin.example")), "success")
	if len(inspect(a).Comments) != 0 {
		t.Fatal("blocked content stored")
	}
	a.update(func(s *State) { s.Blocks["origin.example|opaque"] = false })
	reply := create("origin.example", "reply")
	obj(reply["comment"])["in_reply_to"] = "missing@origin.example"
	requireCode(t, process(a, reply), "reply_target_unknown")
	process(a, op("delete", 4, "missing@origin.example"))
	reply = create("origin.example", "reply2")
	obj(reply["comment"])["in_reply_to"] = "missing@origin.example"
	requireCode(t, process(a, reply), "success")
}
func TestCommentValidation(t *testing.T) {
	cases := []struct {
		name, code string
		mutate     func(Object)
	}{
		{"boolean sequence", "invalid_request", func(b Object) { b["sequence"] = true }}, {"wrong origin", "invalid_request", func(b Object) { obj(b["comment"])["original_domain"] = "third.example" }}, {"large content", "payload_too_large", func(b Object) { obj(b["comment"])["content"] = strings.Repeat("😀", 20001) }}, {"large author", "invalid_request", func(b Object) { obj(b["comment"])["author_name"] = strings.Repeat("😀", 201) }}, {"email author", "invalid_request", func(b Object) { obj(b["comment"])["author_id"] = "author@example.com" }}, {"unknown field", "invalid_request", func(b Object) { obj(b["comment"])["unknown"] = true }}, {"foreign reply", "invalid_request", func(b Object) { obj(b["comment"])["in_reply_to"] = "c@third.example" }}, {"bad language", "invalid_request", func(b Object) { obj(b["comment"])["language"] = "invalid_tag" }}, {"insecure URL", "invalid_request", func(b Object) { obj(b["comment"])["news_url"] = "http://news.example/a" }}, {"invalid date", "invalid_request", func(b Object) { obj(b["comment"])["published_at"] = "2026-02-30T00:00:00Z" }}, {"large image count", "payload_too_large", func(b Object) {
			images := []any{}
			for i := 0; i < 11; i++ {
				images = append(images, Object{"url": "https://media.example/a", "mime_type": "image/png"})
			}
			obj(b["comment"])["images"] = images
		}},
	}
	for _, c := range cases {
		t.Run(c.name, func(t *testing.T) {
			a := makeApp(t, "receiver.example", nil, nil)
			authorize(a, "origin.example", "", "")
			body := create("origin.example", "c")
			c.mutate(body)
			requireCode(t, process(a, body), c.code)
			if len(inspect(a).Reservations["c@origin.example"]) != 0 {
				t.Fatal("pre-admission rejection reserved sequence")
			}
		})
	}
}
func TestUpdatesPreserveFieldsAndConsumeStateErrors(t *testing.T) {
	a := makeApp(t, "receiver.example", nil, nil)
	authorize(a, "origin.example", "", "")
	body := create("origin.example", "c")
	obj(body["comment"])["comment_url"] = "https://origin.example/c"
	process(a, body)
	if has(inspect(a).Comments["c@origin.example"], "upvotes") {
		t.Fatal("unknown votes became zero")
	}
	bad := update(2, "origin.example")
	obj(bad["comment"])["author_name"] = "Author"
	requireCode(t, process(a, bad), "invalid_request")
	bad = update(2, "origin.example")
	obj(bad["comment"])["updated_at"] = "2026-12-14T10:00:00Z"
	requireCode(t, process(a, bad), "invalid_request")
	third := update(3, "origin.example")
	obj(third["comment"])["comment_url"] = nil
	requireCode(t, process(a, third), "success")
	if has(inspect(a).Comments["c@origin.example"], "comment_url") {
		t.Fatal("null did not remove URL")
	}
	votes := op("update", 4, "c@origin.example")
	votes["update_type"] = "votes"
	votes["comment"] = Object{"id": "c@origin.example", "upvotes": int64(0)}
	requireCode(t, process(a, votes), "success")
	requireEqual(t, inspect(a).Comments["c@origin.example"]["upvotes"], 0)
}
func TestCapabilityDecisionSurvivesBuffering(t *testing.T) {
	a := makeApp(t, "receiver.example", nil, nil)
	authorize(a, "origin.example", "", "")
	process(a, create("origin.example", "c"))
	third := update(3, "origin.example")
	process(a, third)
	a.Config.Capabilities["supports_edits"] = false
	requireCode(t, process(a, update(2, "origin.example")), "unsupported_capability")
	requireCode(t, process(a, op("skip", 2, "c@origin.example")), "success")
	requireCode(t, process(a, third), "success")
}
func TestPersistenceRollbackAndConcurrentClaims(t *testing.T) {
	config := DefaultConfig()
	config.Domain = "receiver.example"
	config.Database = filepath.Join(t.TempDir(), "state.sqlite")
	a, err := New(config, newClock(), nil)
	if err != nil {
		t.Fatal(err)
	}
	authorize(a, "origin.example", "", "")
	first := create("origin.example", "c")
	process(a, first)
	key := a.Identity.Public
	err = a.Store.Update(func(s *State) error { s.Blocks["rollback"] = true; return fmt.Errorf("rollback") })
	if err == nil || inspect(a).Blocks["rollback"] {
		t.Fatal("transaction failed to roll back")
	}
	a.Close()
	a, err = New(config, newClock(), nil)
	if err != nil {
		t.Fatal(err)
	}
	defer a.Close()
	requireEqual(t, a.Identity.Public, key)
	requireCode(t, process(a, first), "success")
	other, err := New(config, newClock(), nil)
	if err != nil {
		t.Fatal(err)
	}
	defer other.Close()
	var wg sync.WaitGroup
	results := make(chan Outcome, 2)
	for _, app := range []*Application{a, other} {
		wg.Add(1)
		go func() { defer wg.Done(); results <- process(app, update(2, "origin.example")) }()
	}
	wg.Wait()
	close(results)
	codes := map[string]int{}
	for result := range results {
		codes[str(result.Body, "code")]++
	}
	if codes["success"] != 1 || codes["sequence_conflict"] != 1 {
		t.Fatal(codes)
	}
	records := encode(inspect(a).Operations)
	if bytes.Contains(records, []byte("Hello")) || bytes.Contains(records, []byte("Author")) {
		t.Fatal("permanent technical records leaked content")
	}
}
func TestKeyEncodings(t *testing.T) {
	public, key, err := ed25519.GenerateKey(rand.Reader)
	if err != nil {
		t.Fatal(err)
	}
	der, _ := x509.MarshalPKCS8PrivateKey(key)
	for _, raw := range [][]byte{key.Seed(), key, der} {
		loaded, err := LoadSecret(b64(raw))
		if err != nil || !bytes.Equal(loaded, key) {
			t.Fatal("key encoding mismatch", err)
		}
	}
	bad := append(clone(key.Seed()), make([]byte, 32)...)
	if _, err := LoadSecret(b64(bad)); err == nil {
		t.Fatal("inconsistent Sodium key accepted")
	}
	declaration, err := KeyTransition("origin.example", "old", "new", b64(public), b64(key.Seed()))
	if err != nil {
		t.Fatal(err)
	}
	signature := str(declaration, "signature")
	delete(declaration, "signature")
	if !verify("ONCF-KEY-TRANSITION-V1\n"+canonical(declaration), signature, b64(public)) {
		t.Fatal("transition signature mismatch")
	}
	_, _ = json.Marshal(declaration)
}
func TestOfficialNegotiationScenarios(t *testing.T) {
	for _, item := range list(fixture(t, "FEDERATION_SCENARIOS.json")["cases"]) {
		scenario := obj(item)
		t.Run(str(scenario, "name"), func(t *testing.T) {
			clock := newClock()
			a := makeApp(t, "receiver.example", clock, nil)
			agreement := NewUUID()
			admin(t, a, "peers/origin.example/rules", manualRules(agreement))
			original := administrative("federation.request")
			requireCode(t, negotiate(a, original), "federation_pending")
			var lastConfirm Object
			for i, event := range stringArray(scenario["events"]) {
				var response *Outcome
				set := func(result Outcome) { response = &result }
				switch event {
				case "manual_accept", "manual_reject":
					a.update(func(s *State) {
						a.decide(s, "origin.example", str(original, "operation_id"), event == "manual_accept", agreement)
					})
					set(negotiate(a, original))
				case "deadline":
					clock.advance(2592000)
					set(negotiate(a, original))
				case "poll":
					set(negotiate(a, original))
				case "revoke_local":
					a.update(func(s *State) { a.revoke(s, "origin.example") })
				case "retry_confirm":
					set(negotiate(a, lastConfirm))
				case "confirm", "confirm_wrong_agreement", "confirm_at_deadline":
					if event == "confirm_at_deadline" {
						clock.advance(2592000)
					}
					lastConfirm = administrative("federation.confirm")
					lastConfirm["request_operation_id"] = original["operation_id"]
					lastConfirm["agreement_id"] = agreement
					if event == "confirm_wrong_agreement" {
						lastConfirm["agreement_id"] = NewUUID()
					}
					set(negotiate(a, lastConfirm))
				case "cancel", "cancel_at_deadline":
					if event == "cancel_at_deadline" {
						clock.advance(2592000)
					}
					body := administrative("federation.cancel")
					body["request_operation_id"] = original["operation_id"]
					set(negotiate(a, body))
				default:
					t.Fatal(event)
				}
				if response != nil {
					requireEqual(t, response.Body["code"], list(scenario["codes"])[i])
					requireEqual(t, response.HTTP, list(scenario["http"])[i])
				}
				state := inspect(a)
				requireEqual(t, state.Negotiations["origin.example|"+str(original, "operation_id")].State, list(scenario["states"])[i])
				grant := false
				if p := state.Peers["origin.example"]; p != nil {
					grant = p.Authorized
				}
				requireEqual(t, grant, list(scenario["grants"])[i])
			}
		})
	}
}
