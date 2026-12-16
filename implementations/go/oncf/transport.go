package oncf

import (
	"bytes"
	"context"
	"crypto/tls"
	"crypto/x509"
	"io"
	"net"
	"net/http"
	"net/netip"
	"regexp"
	"strings"
	"time"

	"golang.org/x/net/idna"
)

type Request struct {
	Method  string
	Target  string
	Headers http.Header
	Body    []byte
	Source  string
}

func (r Request) path() string { return strings.SplitN(r.Target, "?", 2)[0] }

type Response struct {
	Status  int
	Headers http.Header
	Body    []byte
}

func headerValues(headers http.Header, name string) []string {
	values := []string{}
	for key, items := range headers {
		if strings.EqualFold(key, name) {
			values = append(values, items...)
		}
	}
	return values
}
func header(headers http.Header, name string) string {
	values := headerValues(headers, name)
	if len(values) != 1 || values[0] == "" || strings.TrimSpace(values[0]) != values[0] || strings.ContainsAny(values[0], "\r\n") || (strings.HasPrefix(strings.ToLower(name), "oncf-") && strings.Contains(values[0], ",")) {
		fail(401, "invalid_signature")
	}
	return values[0]
}
func hasHeader(headers http.Header, name string) bool { return len(headerValues(headers, name)) > 0 }

type Transport interface {
	Exchange(context.Context, string, string, http.Header, []byte) (Response, error)
}
type PublicHTTPS struct{}

// Keep the full input guarded before it can reach net/http. This syntax gate
// complements httpsURL's semantic checks and the public-address DNS policy; a
// syntactically valid URL alone is never permission to connect to its host.
var publicEndpointPattern = regexp.MustCompile(`(?i)^https://(?:[^\x00-\x20\x7f:/\\?#@\[\]]+|\[[0-9a-f:.]+\])(?::[0-9]{1,5})?(?:/[^\x00-\x20\x7f\\?#]*)?$`)

// Dependencies stay private so callers cannot bypass the production resolver,
// dialer or trust store. Tests can exercise the real HTTP/TLS client offline.
type publicHTTPSClient struct {
	lookupNetIP func(context.Context, string, string) ([]netip.Addr, error)
	dialContext func(context.Context, string, string) (net.Conn, error)
	rootCAs     *x509.CertPool
}

func newPublicHTTPSClient() publicHTTPSClient {
	return publicHTTPSClient{
		lookupNetIP: net.DefaultResolver.LookupNetIP,
		dialContext: (&net.Dialer{Timeout: 10 * time.Second}).DialContext,
	}
}

func validateCIDR(value string) {
	if strings.Contains(value, "/") {
		if _, err := netip.ParsePrefix(value); err != nil {
			invalid()
		}
	} else if _, err := netip.ParseAddr(value); err != nil {
		invalid()
	}
}
func inNetwork(address, value string) bool {
	ip, err := netip.ParseAddr(address)
	if err != nil || ip.Zone() != "" {
		return false
	}
	ip = ip.Unmap()
	if !strings.Contains(value, "/") {
		other, e := netip.ParseAddr(value)
		return e == nil && ip == other.Unmap()
	}
	prefix, e := netip.ParsePrefix(value)
	return e == nil && prefix.Contains(ip)
}

var specialNetworks = []string{"0.0.0.0/8", "10.0.0.0/8", "100.64.0.0/10", "127.0.0.0/8", "169.254.0.0/16", "172.16.0.0/12", "192.0.0.0/24", "192.0.2.0/24", "192.88.99.0/24", "192.168.0.0/16", "198.18.0.0/15", "198.51.100.0/24", "203.0.113.0/24", "224.0.0.0/4", "240.0.0.0/4", "::/96", "::ffff:0:0/96", "64:ff9b::/96", "64:ff9b:1::/48", "100::/64", "2001::/23", "2001:db8::/32", "2002::/16", "fc00::/7", "fe80::/10", "ff00::/8"}

func publicAddress(value string) bool {
	ip, e := netip.ParseAddr(value)
	if e != nil || ip.Zone() != "" || ip.Is4In6() || !ip.IsGlobalUnicast() {
		return false
	}
	for _, rangeValue := range specialNetworks {
		prefix := netip.MustParsePrefix(rangeValue)
		if prefix.Contains(ip) {
			return false
		}
	}
	return ip.Is4() || netip.MustParsePrefix("2000::/3").Contains(ip)
}

// Exchange pins checked addresses while TLS authenticates the original hostname.
func (PublicHTTPS) Exchange(ctx context.Context, method, address string, headers http.Header, body []byte) (response Response, err error) {
	return newPublicHTTPSClient().exchange(ctx, method, address, headers, body)
}

func (clientConfig publicHTTPSClient) exchange(ctx context.Context, method, address string, headers http.Header, body []byte) (response Response, err error) {
	defer recoverError(&err)
	if !publicEndpointPattern.MatchString(address) {
		return response, &ProtocolError{HTTP: 400, Code: "invalid_request"}
	}
	u := httpsURL(address, true)
	host := u.Hostname()
	if net.ParseIP(host) == nil {
		host, err = idna.Lookup.ToASCII(host)
		if err != nil {
			return response, err
		}
	}
	ctx, cancel := context.WithTimeout(ctx, 25*time.Second)
	defer cancel()
	records, err := clientConfig.lookupNetIP(ctx, "ip", host)
	if err != nil {
		return response, err
	}
	if len(records) == 0 {
		fail(503, "service_unavailable")
	}
	for _, ip := range records {
		if !publicAddress(ip.String()) {
			fail(503, "service_unavailable")
		}
	}
	port := u.Port()
	if port == "" {
		port = "443"
	}
	u.Host = net.JoinHostPort(host, port)
	transport := &http.Transport{Proxy: nil, DisableCompression: true, DisableKeepAlives: true, TLSClientConfig: &tls.Config{ServerName: host, RootCAs: clientConfig.rootCAs, MinVersion: tls.VersionTLS12}, TLSHandshakeTimeout: 10 * time.Second, ResponseHeaderTimeout: 15 * time.Second, MaxResponseHeaderBytes: 16384, DialContext: func(ctx context.Context, network, authority string) (net.Conn, error) {
		if network != "tcp" || authority != u.Host {
			return nil, &ProtocolError{HTTP: 503, Code: "service_unavailable"}
		}
		var last error
		for _, ip := range records {
			connection, e := clientConfig.dialContext(ctx, network, net.JoinHostPort(ip.String(), port))
			if e == nil {
				return connection, nil
			}
			last = e
		}
		return nil, last
	}}
	defer transport.CloseIdleConnections()
	client := &http.Client{Transport: transport, Timeout: 25 * time.Second, CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }}
	request, e := http.NewRequestWithContext(ctx, method, u.String(), bytes.NewReader(body))
	if e != nil {
		return response, e
	}
	request.Header = headers.Clone()
	result, e := client.Do(request)
	if e != nil {
		return response, e
	}
	defer result.Body.Close()
	if result.StatusCode >= 300 && result.StatusCode < 400 {
		fail(503, "service_unavailable")
	}
	raw, e := io.ReadAll(io.LimitReader(result.Body, BodyLimit+1))
	if e != nil {
		return response, e
	}
	if len(raw) > BodyLimit {
		fail(503, "service_unavailable")
	}
	return Response{result.StatusCode, result.Header.Clone(), raw}, nil
}
