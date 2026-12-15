package org.oncf;

import static org.junit.jupiter.api.Assertions.*;
import static org.mockito.Mockito.*;

import com.fasterxml.jackson.databind.*;
import com.fasterxml.jackson.databind.node.*;
import java.net.URI;
import java.security.*;
import java.util.*;
import org.junit.jupiter.api.*;
import org.junit.jupiter.params.ParameterizedTest;
import org.junit.jupiter.params.provider.ValueSource;

class FederationClientTest {
  OncfProperties p;
  Identity local;
  KeyPair remote;
  Discovery discovery;
  PublicHttp http;
  FederationClient client;
  MutableClock clock;
  String domain = "origin.example",
      path = "/custom/comments",
      id = "550e8400-e29b-41d4-a716-446655440070";
  ObjectNode request;

  @BeforeEach
  void setup() throws Exception {
    p = new OncfProperties();
    p.setDomain("receiver.example");
    KeyPair pair = KeyPairGenerator.getInstance("Ed25519").generateKeyPair();
    p.setPrivateKey(Crypto.B64.encodeToString(pair.getPrivate().getEncoded()));
    p.setPublicKey(Crypto.rawPublic(pair.getPublic()));
    local = new Identity(p, null);
    remote = KeyPairGenerator.getInstance("Ed25519").generateKeyPair();
    discovery = mock(Discovery.class);
    http = mock(PublicHttp.class);
    clock = new MutableClock();
    client = new FederationClient(http, discovery, p, local, clock);
    when(discovery.key(domain, "remote-key")).thenReturn(remote.getPublic());
    request =
        Json.object()
            .put("protocol_version", OncfProperties.VERSION)
            .put("operation", "create")
            .put("operation_id", UUID.randomUUID().toString());
  }

  PublicHttp.Reply reply(String requestId) {
    byte[] body =
        Json.bytes(
            Outcome.of(200, "accepted", "success", request.path("operation_id").asText()).body());
    String hash = Json.hash(body), ts = clock.instant().toString();
    Map<String, List<String>> h = new TreeMap<>(String.CASE_INSENSITIVE_ORDER);
    h.put("Content-Type", List.of("application/json"));
    h.put("ONCF-Domain", List.of(domain));
    h.put("ONCF-Key-Id", List.of("remote-key"));
    h.put("ONCF-Request-Id", List.of(requestId));
    h.put("ONCF-Timestamp", List.of(ts));
    h.put("ONCF-Content-Hash", List.of(hash));
    h.put(
        "ONCF-Signature",
        List.of(
            Crypto.sign(
                remote.getPrivate(),
                Crypto.response(
                    OncfProperties.VERSION,
                    200,
                    "POST",
                    path,
                    domain,
                    p.getDomain(),
                    "remote-key",
                    ts,
                    requestId,
                    hash))));
    return new PublicHttp.Reply(200, h, body);
  }

  @Test
  void verifiesCorrelatedResponse() {
    assertEquals(
        "success",
        client.verify(reply(id), domain, path, id, request).body().path("code").asText());
  }

  @ParameterizedTest
  @ValueSource(
      strings = {"status", "path", "body", "request-id", "timestamp", "domain", "duplicate-header"})
  void tamperingCannotBecomeAnOutcome(String field) {
    PublicHttp.Reply r = reply(id);
    String verifyPath = path, verifyDomain = domain, verifyId = id;
    switch (field) {
      case "status" -> r = new PublicHttp.Reply(409, r.headers(), r.body());
      case "path" -> verifyPath = "/other";
      case "body" -> r = new PublicHttp.Reply(200, r.headers(), "{}".getBytes());
      case "request-id" -> verifyId = UUID.randomUUID().toString();
      case "timestamp" -> clock.advance(java.time.Duration.ofSeconds(301));
      case "domain" -> verifyDomain = "other.example";
      case "duplicate-header" ->
          r.headers().put("ONCF-Key-Id", List.of("remote-key", "remote-key"));
    }
    PublicHttp.Reply changed = r;
    String pp = verifyPath, dd = verifyDomain, ii = verifyId;
    assertThrows(ProtocolException.class, () -> client.verify(changed, dd, pp, ii, request));
  }

  @Test
  void everyAttemptHasFreshAuthenticationAndAdvertisedPath() {
    ObjectNode d = Json.object();
    d.putArray("protocol_versions").add(OncfProperties.VERSION);
    d.putObject("endpoints").put("federation", "https://origin.example" + path);
    when(discovery.remote(domain, false)).thenReturn(d);
    List<String> ids = new ArrayList<>(), nonces = new ArrayList<>();
    when(http.exchange(
            eq("POST"), eq(URI.create("https://origin.example" + path)), anyMap(), any()))
        .thenAnswer(
            a -> {
              Map<String, String> headers = a.getArgument(2);
              byte[] raw = a.getArgument(3);
              String rid = headers.get("ONCF-Request-Id"), nonce = headers.get("ONCF-Nonce");
              ids.add(rid);
              nonces.add(nonce);
              String canonical =
                  Crypto.request(
                      OncfProperties.VERSION,
                      "POST",
                      path,
                      p.getDomain(),
                      domain,
                      p.getKeyId(),
                      headers.get("ONCF-Timestamp"),
                      nonce,
                      Json.hash(raw),
                      rid);
              assertTrue(Crypto.verify(local.publicKey, canonical, headers.get("ONCF-Signature")));
              return reply(rid);
            });
    client.send(domain, "federation", request);
    client.send(domain, "federation", request);
    assertNotEquals(ids.get(0), ids.get(1));
    assertNotEquals(nonces.get(0), nonces.get(1));
  }
}
