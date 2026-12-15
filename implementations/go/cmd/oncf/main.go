// Command oncf serves the federation API, delivers queued operations and manages keys.
package main

import (
	"context"
	"crypto/ed25519"
	"crypto/rand"
	"crypto/x509"
	"encoding/base64"
	"encoding/json"
	"errors"
	"flag"
	"fmt"
	"io"
	"net"
	"net/http"
	"os"
	"os/signal"
	"strconv"
	"syscall"
	"time"

	"oncf.local/go/oncf"
)

func main() {
	ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt, syscall.SIGTERM)
	defer stop()
	if err := run(ctx, os.Args[1:], os.Stdout, os.Stderr); err != nil {
		fmt.Fprintln(os.Stderr, "ONCF:", err)
		os.Exit(1)
	}
}
func run(ctx context.Context, args []string, output, errorsOutput io.Writer) error {
	if len(args) == 0 {
		return fmt.Errorf("usage: oncf serve [--host HOST] [--port PORT] | worker | worker-once | expire | keygen | key-transition DOMAIN OLD_KEY_ID NEW_KEY_ID NEW_PUBLIC_KEY")
	}
	command := args[0]
	if command == "keygen" {
		if len(args) != 1 {
			return fmt.Errorf("keygen takes no arguments")
		}
		public, secret, err := ed25519.GenerateKey(rand.Reader)
		if err != nil {
			return err
		}
		der, err := x509.MarshalPKCS8PrivateKey(secret)
		if err != nil {
			return err
		}
		return json.NewEncoder(output).Encode(map[string]string{"secret_key": base64.RawURLEncoding.EncodeToString(der), "public_key": base64.RawURLEncoding.EncodeToString(public)})
	}
	if command == "key-transition" {
		if len(args) != 5 {
			return fmt.Errorf("usage: oncf key-transition DOMAIN OLD_KEY_ID NEW_KEY_ID NEW_PUBLIC_KEY")
		}
		record, err := oncf.KeyTransition(args[1], args[2], args[3], args[4], os.Getenv("ONCF_SECRET_KEY"))
		if err != nil {
			return err
		}
		return json.NewEncoder(output).Encode(record)
	}
	if command != "serve" && command != "worker" && command != "worker-once" && command != "expire" {
		return fmt.Errorf("unknown command %q", command)
	}
	flags := flag.NewFlagSet(command, flag.ContinueOnError)
	flags.SetOutput(errorsOutput)
	host := flags.String("host", "127.0.0.1", "HTTP listening address")
	port := flags.Int("port", 8080, "HTTP listening port")
	if command != "serve" && len(args) != 1 {
		return fmt.Errorf("%s takes no arguments", command)
	}
	if err := flags.Parse(args[1:]); err != nil {
		return err
	}
	if flags.NArg() != 0 || *port < 0 || *port > 65535 {
		return fmt.Errorf("invalid arguments or port")
	}
	config, err := oncf.ConfigFromEnv()
	if err != nil {
		return err
	}
	app, err := oncf.New(config, nil, nil)
	if err != nil {
		return err
	}
	defer app.Close()
	switch command {
	case "expire":
		return app.Expire()
	case "worker-once":
		return app.Tick(ctx)
	case "worker":
		for {
			if err := app.Tick(ctx); err != nil {
				if ctx.Err() != nil {
					return nil
				}
				return err
			}
			timer := time.NewTimer(5 * time.Second)
			select {
			case <-ctx.Done():
				timer.Stop()
				return nil
			case <-timer.C:
			}
		}
	case "serve":
		listener, err := net.Listen("tcp", net.JoinHostPort(*host, strconv.Itoa(*port)))
		if err != nil {
			return err
		}
		server := app.HTTPServer(listener.Addr().String())
		fmt.Fprintln(output, "ONCF listening on http://"+listener.Addr().String())
		finished := make(chan error, 1)
		go func() { finished <- server.Serve(listener) }()
		select {
		case err := <-finished:
			if errors.Is(err, http.ErrServerClosed) {
				return nil
			}
			return err
		case <-ctx.Done():
			shutdown, cancel := context.WithTimeout(context.Background(), 60*time.Second)
			defer cancel()
			if err := server.Shutdown(shutdown); err != nil {
				server.Close()
				return err
			}
			return nil
		}
	}
	return nil
}
