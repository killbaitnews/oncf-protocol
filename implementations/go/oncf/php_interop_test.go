package oncf

import (
	"bytes"
	"context"
	"encoding/base64"
	"fmt"
	"net/http"
	"net/url"
	"os"
	"os/exec"
	"path/filepath"
	"testing"
	"time"
)

type phpPeer struct {
	executable, database string
	clock                *testClock
	app                  *Application
}

func (p *phpPeer) call(ctx context.Context, packet Object) (Object, error) {
	document, err := p.app.LocalDiscovery()
	if err != nil {
		return nil, err
	}
	packet["database"] = p.database
	packet["time"] = p.clock.Now().Unix()
	packet["discovery"] = document
	ctx, cancel := context.WithTimeout(ctx, 20*time.Second)
	defer cancel()
	command := exec.CommandContext(ctx, p.executable, filepath.Join("testdata", "php_peer.php"))
	command.Stdin = bytes.NewReader(encode(packet))
	var errors bytes.Buffer
	command.Stderr = &errors
	raw, err := command.Output()
	if err != nil {
		return nil, fmt.Errorf("PHP bridge failed: %w: %s", err, errors.String())
	}
	value, err := StrictJSON(raw)
	if err != nil {
		return nil, err
	}
	return obj(value), nil
}
func packetHeaders(value any) http.Header {
	result := http.Header{}
	for name, item := range obj(value) {
		if s, ok := item.(string); ok {
			result[name] = []string{s}
		} else {
			result[name] = stringArray(item)
		}
	}
	return result
}
func (p *phpPeer) Exchange(ctx context.Context, method, address string, headers http.Header, body []byte) (Response, error) {
	u, err := url.Parse(address)
	if err != nil || u.Hostname() != "php.example" {
		return Response{}, fmt.Errorf("unexpected test destination")
	}
	result, err := p.call(ctx, Object{"action": "receive", "method": method, "path": u.EscapedPath(), "headers": headers, "body": base64.StdEncoding.EncodeToString(body)})
	if err != nil {
		return Response{}, err
	}
	raw, err := base64.StdEncoding.DecodeString(str(result, "body"))
	if err != nil {
		return Response{}, err
	}
	return Response{int(integer(result["status"])), packetHeaders(result["headers"]), raw}, nil
}
func TestPHPInteroperability(t *testing.T) {
	php := os.Getenv("ONCF_TEST_PHP")
	if php == "" {
		t.Skip("Set ONCF_TEST_PHP to a PHP 8.6 executable to enable interoperability checks.")
	}
	clock := newClock()
	peer := &phpPeer{executable: php, database: filepath.Join(t.TempDir(), "php.sqlite"), clock: clock}
	a := makeApp(t, "go.example", clock, peer)
	peer.app = a
	agreement, relationship := NewUUID(), NewUUID()
	if _, err := peer.call(context.Background(), Object{"action": "configure", "rules": manualRules(agreement), "relationship": relationship}); err != nil {
		t.Fatal(err)
	}
	authorize(a, "php.example", agreement, relationship)
	first, third := create("go.example", "c"), update(3, "go.example")
	requireCode(t, send(t, a, "php.example", "federation", first), "success")
	requireCode(t, send(t, a, "php.example", "updates", third), "sequence_gap")
	requireCode(t, send(t, a, "php.example", "skips", op("skip", 2, "c@go.example")), "success")
	requireCode(t, send(t, a, "php.example", "updates", third), "success")
	requireCode(t, send(t, a, "php.example", "deletions", op("delete", 8, "c@go.example")), "success")
	requireCode(t, send(t, a, "php.example", "federation", first), "success")
	requireCode(t, send(t, a, "php.example", "updates", update(9, "go.example")), "comment_deleted")
	packet, err := peer.call(context.Background(), Object{"action": "sign", "operation": create("php.example", "c"), "path": "/oncf/v1/comments"})
	if err != nil {
		t.Fatal(err)
	}
	raw, err := base64.StdEncoding.DecodeString(str(packet, "body"))
	if err != nil {
		t.Fatal(err)
	}
	response := a.Handle(context.Background(), Request{"POST", "/oncf/v1/comments", packetHeaders(packet["headers"]), raw, "198.51.100.10"})
	requireEqual(t, response.Status, 200)
	requireEqual(t, obj(mustJSON(response.Body))["code"], "success")
}
