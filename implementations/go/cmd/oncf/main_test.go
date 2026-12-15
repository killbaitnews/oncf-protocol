package main

import (
	"bytes"
	"context"
	"encoding/json"
	"io"
	"net/http"
	"path/filepath"
	"strings"
	"sync"
	"testing"
	"time"

	"oncf.local/go/oncf"
)

func TestKeyUtilities(t *testing.T) {
	var output, errors bytes.Buffer
	if err := run(context.Background(), []string{"keygen"}, &output, &errors); err != nil {
		t.Fatal(err)
	}
	var pair map[string]string
	if err := json.Unmarshal(output.Bytes(), &pair); err != nil {
		t.Fatal(err)
	}
	if _, err := oncf.LoadSecret(pair["secret_key"]); err != nil {
		t.Fatal(err)
	}
	t.Setenv("ONCF_SECRET_KEY", pair["secret_key"])
	output.Reset()
	if err := run(context.Background(), []string{"key-transition", "cli.example", "old-key", "new-key", pair["public_key"]}, &output, &errors); err != nil {
		t.Fatal(err)
	}
	if !json.Valid(output.Bytes()) {
		t.Fatal("key transition was not JSON")
	}
}

type startupWriter struct {
	mu      sync.Mutex
	buffer  bytes.Buffer
	address chan string
}

func (w *startupWriter) Write(raw []byte) (int, error) {
	w.mu.Lock()
	defer w.mu.Unlock()
	n, err := w.buffer.Write(raw)
	if strings.Contains(w.buffer.String(), "\n") {
		select {
		case w.address <- strings.TrimSpace(strings.TrimPrefix(w.buffer.String(), "ONCF listening on ")):
		default:
		}
	}
	return n, err
}
func TestServerMaintenanceAndRestart(t *testing.T) {
	database := filepath.Join(t.TempDir(), "state.sqlite")
	t.Setenv("ONCF_DOMAIN", "cli.example")
	t.Setenv("ONCF_DATABASE", database)
	t.Setenv("ONCF_ADMIN_TOKEN", "test-secret")
	t.Setenv("ONCF_SECRET_KEY", "")
	t.Setenv("ONCF_PUBLIC_KEY", "")
	t.Setenv("ONCF_ADDITIONAL_KEYS", "[]")
	if err := run(context.Background(), []string{"worker-once"}, io.Discard, io.Discard); err != nil {
		t.Fatal(err)
	}
	var public string
	for i := 0; i < 2; i++ {
		ctx, cancel := context.WithCancel(context.Background())
		output := &startupWriter{address: make(chan string, 1)}
		done := make(chan error, 1)
		go func() { done <- run(ctx, []string{"serve", "--host", "127.0.0.1", "--port", "0"}, output, io.Discard) }()
		var address string
		select {
		case address = <-output.address:
		case err := <-done:
			cancel()
			t.Fatal("CLI server failed", err)
		case <-time.After(10 * time.Second):
			cancel()
			t.Fatal("CLI server startup timed out")
		}
		client := &http.Client{Timeout: 5 * time.Second}
		response, err := client.Get(address + "/.well-known/oncf.json")
		if err != nil {
			cancel()
			<-done
			t.Fatal(err)
		}
		raw, err := io.ReadAll(response.Body)
		response.Body.Close()
		if err != nil {
			cancel()
			<-done
			t.Fatal(err)
		}
		var document struct {
			PublicKeys []struct {
				PublicKey string `json:"public_key"`
			} `json:"public_keys"`
		}
		if err = json.Unmarshal(raw, &document); err != nil {
			cancel()
			<-done
			t.Fatal(err)
		}
		if public != "" && public != document.PublicKeys[0].PublicKey {
			cancel()
			<-done
			t.Fatal("restart changed identity")
		}
		public = document.PublicKeys[0].PublicKey
		cancel()
		if err = <-done; err != nil {
			t.Fatal(err)
		}
	}
	if err := run(context.Background(), []string{"expire"}, io.Discard, io.Discard); err != nil {
		t.Fatal(err)
	}
}
func TestInvalidCommands(t *testing.T) {
	for _, args := range [][]string{nil, {"unknown"}, {"serve", "--port", "-1"}, {"serve", "--unknown"}, {"worker", "unexpected"}, {"keygen", "unexpected"}, {"key-transition"}} {
		if err := run(context.Background(), args, io.Discard, io.Discard); err == nil {
			t.Fatal("invalid command accepted", args)
		}
	}
}
