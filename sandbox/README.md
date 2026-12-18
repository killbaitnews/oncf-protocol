# ONCF sandbox

The browser sandbox replays the repository's [signed test vectors](../TEST_VECTORS.json), including comment creation, health and federation negotiation. Edit an exchange or paste your own capture to compare exact UTF-8 body hashes, canonical inputs and Ed25519 signatures. Verification checks the timestamp window and matches the response domain and request ID to the authenticated request.

The browser uses the public keys in the capture as trust inputs. Supply keys you obtained through trusted discovery. Captured requests should include the HTTP method, the exact percent-encoded path, the receiver's discovery domain, the ONCF headers and the original body string. Responses add the HTTP status, ONCF headers and original body string. The bundled examples show the JSON format. Leave the verification time blank to use the current time or set it to the capture time for historical traffic.

The sandbox performs offline verification of authenticated exchanges. Replay protection, key discovery and rotation, bilateral consent, and operation processing are exercised against a live peer. GitHub Pages serves the static files. The browser sends no captures and saves no state.

## Run the browser sandbox locally

From the repository root, with Node.js 24 and Python 3:

```sh
node --test sandbox/verify.test.mjs
node sandbox/build.mjs
python -m http.server 8000 --bind 127.0.0.1 --directory sandbox/dist
```

Open [localhost:8000](http://localhost:8000/) in a browser with Web Crypto Ed25519 support.

## Publish on GitHub Pages

In the repository, open **Settings → Pages** and select **GitHub Actions** as the source. Push these files to `main` or run **ONCF sandbox** from the **Actions** tab once the workflow is on `main`. The [Pages workflow](../.github/workflows/sandbox-pages.yml) tests the verifier and publishes the contents of `sandbox/dist`. The expected project URL is [rafapedroche.github.io/oncf-protocol](https://rafapedroche.github.io/oncf-protocol/).

## Live federation

The test peer runs the [TypeScript reference implementation](../implementations/typescript/README.md), including the HTTP server and delivery worker. SQLite runs in memory by default, so the generated signing identity, agreements and comments are reset at every restart. Set `ONCF_DATABASE` to a test SQLite file to retain them. Keep the peer running for the duration of a session.

Build the reference implementation with Node.js 24.14 or newer:

```sh
npm --prefix implementations/typescript ci
npm --prefix implementations/typescript run build
```

From the repository root, set `ONCF_DOMAIN` to the hostname you control for the test peer and `ONCF_ADMIN_TOKEN` to a randomly generated secret. For a local discovery check, `sandbox.example` is suitable as the configured domain.

```sh
ONCF_DOMAIN=sandbox.example ONCF_ADMIN_TOKEN='<random-test-secret>' node sandbox/peer.mjs
curl http://127.0.0.1:8080/.well-known/oncf.json
```

In PowerShell, set the same values with `$env:ONCF_DOMAIN = 'sandbox.example'` and `$env:ONCF_ADMIN_TOKEN = '<random-test-secret>'`, then run `node sandbox/peer.mjs` and use `curl.exe` to check discovery. The peer binds to loopback. `ONCF_SANDBOX_PORT` defaults to 8080.

For testing from another website:

1. Use a test domain and a reverse proxy with publicly reachable HTTPS. Forward `/.well-known/oncf.json` and `/oncf/v1/*` to the loopback server, preserving the original path, headers and body. Keep `/admin/oncf/*` accessible locally. The reference peer discovers the other site's keys over its public HTTPS discovery URL.
2. Send signed health before authorization. Expect a signed response with `authorized: false`. Then save and activate the agreed bilateral rules on both sides, using the same `agreement_id` and `relationship_id`. Follow the [reference implementation's manual setup](../implementations/typescript/README.md#local-integration-api).
3. Check signed health again, then create a test comment from your site and verify that the sandbox received it through the local admin API. Queue a comment for the other direction with the reference implementation's outbox endpoint. Use disposable comment IDs and fictional authors.
