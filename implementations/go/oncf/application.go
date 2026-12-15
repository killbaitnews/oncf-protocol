package oncf

import (
	"context"
	"io"
	"net"
	"net/http"
	"net/netip"
	"strconv"
	"strings"
	"sync"
	"time"
)

// Application composes the protocol, integration API and durable delivery worker.
type Application struct {
	Config    Config
	Clock     Clock
	Transport Transport
	Store     *Store
	Identity  Identity
	tickMu    sync.Mutex
}

func New(config Config, clock Clock, transport Transport) (app *Application, err error) {
	defer func() {
		if value := recover(); value != nil {
			if app != nil && app.Store != nil {
				app.Close()
			}
			if e, ok := value.(error); ok {
				err = e
				app = nil
			} else {
				panic(value)
			}
		}
	}()
	if err = config.Validate(); err != nil {
		return nil, err
	}
	if clock == nil {
		clock = SystemClock{}
	}
	if transport == nil {
		transport = PublicHTTPS{}
	}
	store, err := OpenStore(config.Database)
	if err != nil {
		return nil, err
	}
	app = &Application{Config: clone(config), Clock: clock, Transport: transport, Store: store}
	if err = app.initializeIdentity(); err != nil {
		app.Close()
		return nil, err
	}
	if _, err = app.LocalDiscovery(); err != nil {
		app.Close()
		return nil, err
	}
	return app, nil
}
func (a *Application) Close() error { return a.Store.Close() }
func (a *Application) source(remote, forwarded string) string {
	trusted := func(ip string) bool {
		for _, cidr := range a.Config.TrustedProxies {
			if inNetwork(ip, cidr) {
				return true
			}
		}
		return false
	}
	if forwarded == "" || !trusted(remote) {
		return remote
	}
	chain := strings.Split(forwarded, ",")
	for i, item := range chain {
		chain[i] = strings.TrimSpace(item)
		ip, e := netip.ParseAddr(chain[i])
		if e != nil || ip.Zone() != "" {
			invalid()
		}
	}
	chain = append(chain, remote)
	i := len(chain) - 1
	for i > 0 && trusted(chain[i]) {
		i--
	}
	return chain[i]
}

// ServeHTTP preserves RequestURI, repeated headers and exact request body bytes.
func (a *Application) ServeHTTP(writer http.ResponseWriter, incoming *http.Request) {
	raw, err := io.ReadAll(io.LimitReader(incoming.Body, BodyLimit+1))
	if err != nil {
		return
	}
	remote, _, e := net.SplitHostPort(incoming.RemoteAddr)
	if e != nil {
		remote = incoming.RemoteAddr
	}
	request := Request{incoming.Method, incoming.RequestURI, incoming.Header.Clone(), raw, remote}
	var response Response
	func() {
		defer func() {
			if value := recover(); value != nil {
				result := rejected(500, "internal_error", nil)
				if e, ok := value.(*ProtocolError); ok {
					result = rejected(e.HTTP, e.Code, nil)
				}
				response = a.signed(request, "unknown", result)
			}
		}()
		request.Source = a.source(remote, strings.Join(headerValues(incoming.Header, "X-Forwarded-For"), ","))
		response = a.Handle(incoming.Context(), request)
	}()
	for name, values := range response.Headers {
		for _, value := range values {
			writer.Header().Add(name, value)
		}
	}
	if len(raw) > BodyLimit {
		writer.Header().Set("Connection", "close")
	}
	writer.Header().Set("Content-Length", strconv.Itoa(len(response.Body)))
	writer.WriteHeader(response.Status)
	_, _ = writer.Write(response.Body)
}
func (a *Application) HTTPServer(address string) *http.Server {
	return &http.Server{Addr: address, Handler: a, ReadHeaderTimeout: 15 * time.Second, ReadTimeout: 30 * time.Second, WriteTimeout: 60 * time.Second, IdleTimeout: 30 * time.Second, MaxHeaderBytes: 16384}
}
func checkContext(ctx context.Context) {
	if err := ctx.Err(); err != nil {
		panic(err)
	}
}
