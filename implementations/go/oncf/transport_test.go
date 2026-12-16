package oncf

import (
	"bytes"
	"context"
	"crypto/ed25519"
	"crypto/rand"
	"crypto/tls"
	"crypto/x509"
	"crypto/x509/pkix"
	"errors"
	"io"
	"log"
	"math/big"
	"net"
	"net/http"
	"net/http/httptest"
	"net/netip"
	"strings"
	"sync/atomic"
	"testing"
	"time"
)

// Test-only routing replaces the numeric dial destination with a local server.
// The production URL, HTTP Host, TLS hostname verification and HTTP client run
// unchanged. PublicHTTPS exposes none of these dependency overrides to callers.
func publicHTTPSTestClient(t *testing.T, handler http.HandlerFunc) (publicHTTPSClient, chan string) {
	t.Helper()
	publicKey, privateKey, err := ed25519.GenerateKey(rand.Reader)
	if err != nil {
		t.Fatal(err)
	}
	certificate := &x509.Certificate{
		SerialNumber: big.NewInt(1), Subject: pkix.Name{CommonName: "peer.example"},
		DNSNames: []string{"peer.example"}, NotBefore: time.Now().Add(-time.Hour), NotAfter: time.Now().Add(time.Hour),
		KeyUsage: x509.KeyUsageDigitalSignature, ExtKeyUsage: []x509.ExtKeyUsage{x509.ExtKeyUsageServerAuth},
	}
	der, err := x509.CreateCertificate(rand.Reader, certificate, certificate, publicKey, privateKey)
	if err != nil {
		t.Fatal(err)
	}
	parsed, err := x509.ParseCertificate(der)
	if err != nil {
		t.Fatal(err)
	}
	server := httptest.NewUnstartedServer(handler)
	server.Config.ErrorLog = log.New(io.Discard, "", 0)
	server.TLS = &tls.Config{Certificates: []tls.Certificate{{Certificate: [][]byte{der}, PrivateKey: privateKey}}}
	server.StartTLS()
	t.Cleanup(server.Close)
	roots := x509.NewCertPool()
	roots.AddCert(parsed)
	dials := make(chan string, 10)
	client := newPublicHTTPSClient()
	client.rootCAs = roots
	client.lookupNetIP = func(context.Context, string, string) ([]netip.Addr, error) {
		return []netip.Addr{netip.MustParseAddr("8.8.8.8")}, nil
	}
	client.dialContext = func(ctx context.Context, network, address string) (net.Conn, error) {
		dials <- address
		return (&net.Dialer{}).DialContext(ctx, network, server.Listener.Addr().String())
	}
	return client, dials
}

func TestPublicAddressPolicy(t *testing.T) {
	for _, address := range []string{
		"0.0.0.0", "10.0.0.1", "100.64.0.1", "127.0.0.1", "169.254.169.254", "172.16.0.1", "192.168.1.1",
		"192.0.0.1", "192.0.2.1", "198.18.0.1", "198.51.100.1", "203.0.113.1", "224.0.0.1", "255.255.255.255",
		"::", "::1", "::ffff:8.8.8.8", "64:ff9b::808:808", "64:ff9b:1::1", "100::1", "2001::1", "2001:db8::1",
		"2002:808:808::1", "fc00::1", "fe80::1", "fe80::1%lo", "ff02::1", "not-an-address",
	} {
		t.Run(address, func(t *testing.T) {
			if publicAddress(address) {
				t.Fatalf("nonpublic or ambiguous address accepted: %s", address)
			}
		})
	}
	for _, address := range []string{"8.8.8.8", "1.1.1.1", "2606:4700:4700::1111"} {
		if !publicAddress(address) {
			t.Fatalf("public address rejected: %s", address)
		}
	}
}

func TestPublicHTTPSRejectsMalformedURLsBeforeDNS(t *testing.T) {
	for _, address := range []string{
		"http://peer.example/oncf/v1/comments", "https:///path", "https://user:secret@peer.example/path", "https://peer.example/path?next=http://127.0.0.1",
		"https://peer.example/path#fragment", "https://peer.example\\@127.0.0.1/path", "https://peer.example/\r\nInjected: yes",
		"https://peer.example:", "https://peer.example:0/path", "https://peer.example:65536/path", "https://peer.example:service/path",
		"https://[fe80::1%25lo]/path", "https://peer.example/%zz", "https://peer.example /path",
	} {
		t.Run(address, func(t *testing.T) {
			client := newPublicHTTPSClient()
			client.lookupNetIP = func(context.Context, string, string) ([]netip.Addr, error) {
				t.Error("invalid URL reached DNS resolution")
				return nil, errors.New("unexpected lookup")
			}
			if _, err := client.exchange(context.Background(), "POST", address, nil, nil); err == nil {
				t.Fatal("invalid URL was accepted")
			}
		})
	}
}

func TestPublicHTTPSRejectsUnsafeDNSBeforeConnecting(t *testing.T) {
	for _, addresses := range [][]string{{}, {"127.0.0.1"}, {"10.0.0.1"}, {"169.254.169.254"}, {"::1"}, {"::ffff:8.8.8.8"}, {"8.8.8.8", "192.168.0.1"}, {"2606:4700:4700::1111", "fc00::1"}} {
		t.Run(strings.Join(addresses, ","), func(t *testing.T) {
			client := newPublicHTTPSClient()
			client.lookupNetIP = func(context.Context, string, string) ([]netip.Addr, error) {
				var records []netip.Addr
				for _, address := range addresses {
					records = append(records, netip.MustParseAddr(address))
				}
				return records, nil
			}
			client.dialContext = func(context.Context, string, string) (net.Conn, error) {
				t.Error("unsafe DNS result reached the dialer")
				return nil, errors.New("unexpected dial")
			}
			_, err := client.exchange(context.Background(), "GET", "https://peer.example/.well-known/oncf.json", nil, nil)
			if err == nil || protocolError(err).Code != "service_unavailable" {
				t.Fatalf("unsafe DNS result was not rejected: %v", err)
			}
		})
	}
}

func TestPublicHTTPSPinsDNSAndPreservesSignedRequestBytes(t *testing.T) {
	body := []byte("{\"content\":\"Apostrophe ' and Unicode é\"}\n")
	captured := make(chan *http.Request, 1)
	client, dials := publicHTTPSTestClient(t, func(w http.ResponseWriter, r *http.Request) {
		raw, err := io.ReadAll(r.Body)
		if err != nil || !bytes.Equal(raw, body) {
			t.Error("signed request body bytes changed")
		}
		captured <- r
		w.Header().Set("Content-Type", "application/json")
		_, _ = w.Write([]byte(`{"ok":true}`))
	})
	var lookups atomic.Int32
	client.lookupNetIP = func(_ context.Context, network, host string) ([]netip.Addr, error) {
		if network != "ip" || host != "peer.example" {
			t.Errorf("unexpected resolver destination: %s %s", network, host)
		}
		if lookups.Add(1) > 1 {
			return []netip.Addr{netip.MustParseAddr("127.0.0.1")}, nil
		}
		return []netip.Addr{netip.MustParseAddr("8.8.8.8")}, nil
	}
	response, err := client.exchange(context.Background(), "POST", "https://peer.example:8443/oncf/%63omments", http.Header{"Oncf-Signature": {"test-signature"}}, body)
	if err != nil {
		t.Fatal(err)
	}
	request := <-captured
	requireEqual(t, request.Host, "peer.example:8443")
	requireEqual(t, request.RequestURI, "/oncf/%63omments")
	requireEqual(t, request.TLS.ServerName, "peer.example")
	requireEqual(t, request.Header.Get("ONCF-Signature"), "test-signature")
	requireEqual(t, <-dials, "8.8.8.8:8443")
	requireEqual(t, lookups.Load(), int32(1))
	requireEqual(t, string(response.Body), `{"ok":true}`)
}

func TestPublicHTTPSNeverFollowsRedirects(t *testing.T) {
	var requests atomic.Int32
	client, dials := publicHTTPSTestClient(t, func(w http.ResponseWriter, _ *http.Request) {
		requests.Add(1)
		w.Header().Set("Location", "https://127.0.0.1/private")
		w.WriteHeader(http.StatusFound)
	})
	_, err := client.exchange(context.Background(), "POST", "https://peer.example/oncf/v1/comments", nil, []byte("private request"))
	if err == nil || protocolError(err).Code != "service_unavailable" {
		t.Fatalf("redirect was accepted: %v", err)
	}
	requireEqual(t, requests.Load(), int32(1))
	requireEqual(t, len(dials), 1)
}

func TestPublicHTTPSRequiresTrustedMatchingTLSCertificate(t *testing.T) {
	for _, mismatch := range []bool{false, true} {
		t.Run(map[bool]string{false: "untrusted-root", true: "wrong-hostname"}[mismatch], func(t *testing.T) {
			var requests atomic.Int32
			client, _ := publicHTTPSTestClient(t, func(w http.ResponseWriter, _ *http.Request) { requests.Add(1) })
			address := "https://peer.example/path"
			if mismatch {
				address = "https://other.example/path"
			} else {
				client.rootCAs = nil
			}
			if _, err := client.exchange(context.Background(), "GET", address, nil, nil); err == nil {
				t.Fatal("invalid TLS identity was accepted")
			}
			requireEqual(t, requests.Load(), int32(0))
		})
	}
}

func TestPublicHTTPSIgnoresProxyEnvironment(t *testing.T) {
	t.Setenv("HTTPS_PROXY", "http://127.0.0.1:1")
	t.Setenv("HTTP_PROXY", "http://127.0.0.1:1")
	t.Setenv("ALL_PROXY", "http://127.0.0.1:1")
	t.Setenv("NO_PROXY", "")
	client, dials := publicHTTPSTestClient(t, func(w http.ResponseWriter, _ *http.Request) { w.WriteHeader(http.StatusOK) })
	if _, err := client.exchange(context.Background(), "GET", "https://peer.example/path", nil, nil); err != nil {
		t.Fatal(err)
	}
	requireEqual(t, <-dials, "8.8.8.8:443")
}

func TestPublicHTTPSBoundsResponseBody(t *testing.T) {
	client, _ := publicHTTPSTestClient(t, func(w http.ResponseWriter, _ *http.Request) {
		_, _ = io.WriteString(w, strings.Repeat("x", BodyLimit+1))
	})
	if _, err := client.exchange(context.Background(), "GET", "https://peer.example/path", nil, nil); err == nil || protocolError(err).Code != "service_unavailable" {
		t.Fatalf("oversized response was accepted: %v", err)
	}
}

func TestPublicHTTPSFailsOverOnlyAcrossValidatedRecords(t *testing.T) {
	client, dials := publicHTTPSTestClient(t, func(w http.ResponseWriter, _ *http.Request) { w.WriteHeader(http.StatusOK) })
	client.lookupNetIP = func(context.Context, string, string) ([]netip.Addr, error) {
		return []netip.Addr{netip.MustParseAddr("8.8.8.8"), netip.MustParseAddr("1.1.1.1")}, nil
	}
	dial := client.dialContext
	client.dialContext = func(ctx context.Context, network, address string) (net.Conn, error) {
		if address == "8.8.8.8:443" {
			return nil, errors.New("simulated connection failure")
		}
		return dial(ctx, network, address)
	}
	if _, err := client.exchange(context.Background(), "GET", "https://peer.example/path", nil, nil); err != nil {
		t.Fatal(err)
	}
	requireEqual(t, <-dials, "1.1.1.1:443")
}
