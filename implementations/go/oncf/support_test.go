package oncf

import (
	"context"
	"net/http"
	"net/url"
	"sync"
	"testing"
	"time"
)

type testClock struct {
	mu      sync.Mutex
	seconds int64
}

func newClock() *testClock { return &testClock{seconds: 1797328801} }
func (c *testClock) Now() time.Time {
	c.mu.Lock()
	defer c.mu.Unlock()
	return time.Unix(c.seconds, 0).UTC()
}
func (c *testClock) advance(seconds int64) { c.mu.Lock(); defer c.mu.Unlock(); c.seconds += seconds }

type networkCall struct {
	domain  string
	request Request
}
type testNetwork struct {
	apps      map[string]*Application
	calls     []networkCall
	intercept func(string, Request, Response) Response
	mu        sync.Mutex
}

func newNetwork() *testNetwork { return &testNetwork{apps: map[string]*Application{}} }
func (n *testNetwork) Exchange(ctx context.Context, method, address string, headers http.Header, body []byte) (Response, error) {
	u, err := url.Parse(address)
	if err != nil {
		return Response{}, err
	}
	n.mu.Lock()
	app := n.apps[u.Hostname()]
	request := Request{method, u.RequestURI(), headers.Clone(), append([]byte{}, body...), "198.51.100.10"}
	n.calls = append(n.calls, networkCall{u.Hostname(), request})
	n.mu.Unlock()
	if app == nil {
		return Response{}, &ProtocolError{HTTP: 503, Code: "service_unavailable"}
	}
	response := app.Handle(ctx, request)
	if n.intercept != nil {
		response = n.intercept(u.Hostname(), request, response)
	}
	return response, nil
}
func makeApp(t *testing.T, origin string, clock *testClock, transport Transport) *Application {
	t.Helper()
	if clock == nil {
		clock = newClock()
	}
	if transport == nil {
		transport = newNetwork()
	}
	config := DefaultConfig()
	config.Domain = origin
	config.Database = ":memory:"
	config.AdminToken = "test-secret"
	app, err := New(config, clock, transport)
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { app.Close() })
	if network, ok := transport.(*testNetwork); ok {
		network.apps[origin] = app
	}
	return app
}
func manualRules(agreement string) Object {
	links := Object{}
	for _, name := range linkNames {
		links[name] = false
	}
	return Object{"agreement_id": agreement, "links": links, "source_ips": []any{}, "ip_scope": []any{}}
}
func authorize(app *Application, origin, agreement, relationship string) {
	if agreement == "" {
		agreement = NewUUID()
	}
	if relationship == "" {
		relationship = NewUUID()
	}
	app.update(func(s *State) {
		app.rules(s, origin, manualRules(agreement))
		app.activate(s, origin, relationship, agreement, true)
	})
}
func op(kind string, sequence int64, id string) Object {
	value := base(kind)
	value["sequence"] = sequence
	value["comment_id"] = id
	return value
}
func create(origin, local string) Object {
	id := local + "@" + origin
	body := op("create", 1, id)
	body["comment"] = Object{"id": id, "original_domain": origin, "news_url": "https://NEWS.example/a/?utm_source=test&x=1#fragment", "author_id": "opaque", "author_name": "Author", "content": "Hello\nworld", "published_at": "2026-12-15T09:00:00Z", "language": "en"}
	return body
}
func update(sequence int64, origin string) Object {
	id := "c@" + origin
	body := op("update", sequence, id)
	body["update_type"] = "content"
	body["comment"] = Object{"id": id, "content": "edit-" + formatNumber(sequence), "updated_at": "2026-12-15T10:00:00Z"}
	return body
}
func formatNumber(value int64) string { return jsonNumber(value) }
func process(app *Application, body Object) (result Outcome) {
	app.update(func(s *State) { result = app.process(s, "origin.example", body) })
	return result
}
func inspect(app *Application) *State {
	var result *State
	app.update(func(s *State) { result = clone(s) })
	return result
}
func administrative(kind string) Object {
	body := base(kind)
	body["requesting_domain"] = "origin.example"
	body["target_domain"] = "receiver.example"
	return body
}
func negotiate(app *Application, body Object) (result Outcome) {
	app.update(func(s *State) { result = app.negotiate(s, "origin.example", body) })
	return result
}
func admin(t *testing.T, app *Application, route string, body Object) Object {
	t.Helper()
	if body == nil {
		body = Object{}
	}
	response := app.Handle(context.Background(), Request{"POST", "/admin/oncf/" + route, http.Header{"Authorization": {"Bearer test-secret"}, "Content-Type": {"application/json"}}, encode(body), "127.0.0.1"})
	if response.Status != 200 {
		t.Fatalf("admin %s: %d %s", route, response.Status, response.Body)
	}
	return obj(mustJSON(response.Body))
}
func connect(t *testing.T) (*Application, *Application, *testNetwork, *testClock) {
	clock, network := newClock(), newNetwork()
	a, b := makeApp(t, "a.example", clock, network), makeApp(t, "b.example", clock, network)
	agreement, relationship := NewUUID(), NewUUID()
	authorize(a, "b.example", agreement, relationship)
	authorize(b, "a.example", agreement, relationship)
	return a, b, network, clock
}
func requireCode(t *testing.T, result Outcome, code string) {
	t.Helper()
	if result.Body["code"] != code {
		t.Fatalf("expected %s, got %d %v", code, result.HTTP, result.Body)
	}
}
func requireEqual(t *testing.T, actual, expected any) {
	t.Helper()
	if string(encode(actual)) != string(encode(expected)) {
		t.Fatalf("got %s; expected %s", encode(actual), encode(expected))
	}
}
