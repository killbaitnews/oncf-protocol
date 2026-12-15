package org.oncf;

import static org.junit.jupiter.api.Assertions.*;
import static org.mockito.Mockito.*;
import static org.springframework.test.web.servlet.request.MockMvcRequestBuilders.*;

import com.fasterxml.jackson.databind.*;
import com.fasterxml.jackson.databind.node.*;
import java.nio.charset.StandardCharsets;
import java.nio.file.*;
import java.security.*;
import java.time.*;
import java.util.*;
import java.util.stream.*;
import org.junit.jupiter.api.*;
import org.junit.jupiter.params.ParameterizedTest;
import org.junit.jupiter.params.provider.*;
import org.springframework.beans.factory.annotation.Autowired;
import org.springframework.boot.test.autoconfigure.web.servlet.AutoConfigureMockMvc;
import org.springframework.boot.test.context.*;
import org.springframework.context.annotation.*;
import org.springframework.jdbc.core.JdbcTemplate;
import org.springframework.test.context.bean.override.mockito.MockitoBean;
import org.springframework.test.web.servlet.*;
import org.springframework.test.web.servlet.request.MockHttpServletRequestBuilder;

@SpringBootTest(
    properties = {
      "spring.datasource.url=jdbc:h2:mem:oncf;DB_CLOSE_DELAY=-1",
      "oncf.domain=receiver.example",
      "oncf.admin-token=test-secret",
      "oncf.worker-delay=3600000"
    })
@AutoConfigureMockMvc
class ProtocolTest {
  @TestConfiguration
  static class Config {
    @Bean
    @Primary
    MutableClock testClock() {
      return new MutableClock();
    }
  }

  @Autowired Store store;
  @Autowired OperationProcessor processor;
  @Autowired Peers peers;
  @Autowired Negotiations negotiations;
  @Autowired MutableClock clock;
  @Autowired OncfProperties p;
  @Autowired JdbcTemplate db;
  @Autowired Gateway gateway;
  @Autowired MockMvc mvc;
  @Autowired Identity identity;
  @Autowired FederationClient client;
  @MockitoBean Discovery discovery;
  static final String ORIGIN = "origin.example",
      CID = "c@origin.example",
      AGREEMENT = "550e8400-e29b-41d4-a716-446655440070",
      REL = "550e8400-e29b-41d4-a716-446655440071";
  KeyPair originKey;

  @BeforeEach
  void setup() throws Exception {
    db.update("UPDATE oncf_state SET document='{}' WHERE id=1");
    clock.reset();
    p.setAutomaticFederation(true);
    p.getCapabilities().replaceAll((k, v) -> !k.equals("links_to_original_author_profile"));
    p.setRequestsPerMinute(600);
    originKey = KeyPairGenerator.getInstance("Ed25519").generateKeyPair();
    when(discovery.key(eq(ORIGIN), anyString())).thenReturn(originKey.getPublic());
    store.transaction(
        s -> {
          ObjectNode rules = Json.object().put("agreement_id", AGREEMENT);
          ObjectNode links = rules.putObject("links");
          Peers.LINKS.forEach(c -> links.put(c, false));
          peers.rules(s, ORIGIN, rules);
          peers.activate(s, ORIGIN, REL, AGREEMENT, true);
          return null;
        });
  }

  ObjectNode op(String type, long seq) {
    return Json.object()
        .put("protocol_version", OncfProperties.VERSION)
        .put("operation", type)
        .put("operation_id", UUID.randomUUID().toString())
        .put("comment_id", CID)
        .put("sequence", seq);
  }

  ObjectNode create() {
    ObjectNode o = op("create", 1);
    o.set(
        "comment",
        Json.object()
            .put("id", CID)
            .put("original_domain", ORIGIN)
            .put("news_url", "https://NEWS.example/a?utm_source=x&x=1#part")
            .put("author_id", "opaque")
            .put("author_name", "Author")
            .put("content", "Hello\nworld")
            .put("published_at", "2026-12-15T09:00:00Z")
            .put("language", "es"));
    return o;
  }

  ObjectNode update(long seq) {
    ObjectNode o = op("update", seq).put("update_type", "content");
    o.set(
        "comment",
        Json.object()
            .put("id", CID)
            .put("content", "edit-" + seq)
            .put("updated_at", "2026-12-15T10:00:00Z"));
    return o;
  }

  Outcome run(JsonNode n) {
    return store.transaction(s -> processor.process(s, ORIGIN, n));
  }

  JsonNode state(String section) {
    return store.transaction(s -> Store.section(s, section).deepCopy());
  }

  String code(Outcome o) {
    return o.body().path("code").asText();
  }

  @Test
  void orderedDrainAndCurrentPendingRetry() {
    assertEquals("success", code(run(create())));
    ObjectNode third = update(3);
    assertEquals(202, run(third).http());
    assertEquals("success", code(run(update(2))));
    assertEquals(200, run(third).http());
    assertEquals("edit-3", state("comments").path(CID).path("content").asText());
  }

  @Test
  void deletionAcrossGapAndHistoricalResults() {
    ObjectNode first = create(), pending = update(9);
    run(first);
    run(pending);
    assertEquals("success", code(run(op("delete", 4))));
    assertTrue(state("comments").isEmpty());
    assertEquals("comment_deleted", code(run(pending)));
    assertEquals("success", code(run(first)));
    assertEquals("comment_deleted", code(run(update(2))));
    first.withObject("comment").put("content", "changed");
    assertEquals("duplicate_operation_conflict", code(run(first)));
    assertFalse(state("operations").toString().contains("Author"));
  }

  @Test
  void unknownDeletionIsPermanent() {
    run(op("delete", 20));
    assertEquals("comment_deleted", code(run(create())));
  }

  @Test
  void skipDoesNotChangeContent() {
    run(create());
    ObjectNode pending = update(4);
    run(pending);
    assertEquals("success", code(run(op("skip", 5))));
    assertEquals("sequence_skipped", code(run(pending)));
    assertEquals("Hello\nworld", state("comments").path(CID).path("content").asText());
    assertEquals("stale_operation", code(run(update(3))));
    assertEquals("success", code(run(update(6))));
  }

  @Test
  void skipRequiresConsumedCreate() {
    assertEquals("recovery_requires_create", code(run(op("skip", 5))));
    assertTrue(state("reservations").path(CID).isEmpty());
    run(create());
    assertEquals("success", code(run(op("skip", 5))));
  }

  @Test
  void collisionsPrecedeWatermark() {
    run(create());
    run(update(2));
    assertEquals("sequence_conflict", code(run(update(2))));
  }

  @Test
  void expiredPayloadRetainsReservationAndCanBeResupplied() {
    run(create());
    ObjectNode third = update(3);
    run(third);
    clock.advance(Duration.ofDays(7));
    processor.expire();
    assertTrue(state("payloads").isEmpty());
    assertEquals(
        "pending_expired",
        state("operations")
            .path(ORIGIN + "|" + third.path("operation_id").asText())
            .path("result")
            .path("body")
            .path("code")
            .asText());
    assertEquals("sequence_conflict", code(run(update(3))));
    run(update(2));
    assertEquals("success", code(run(third)));
  }

  @Test
  void retriesDoNotExtendBufferWindow() {
    run(create());
    ObjectNode third = update(3);
    run(third);
    clock.advance(Duration.ofDays(6));
    run(third);
    clock.advance(Duration.ofDays(1));
    processor.expire();
    assertTrue(state("payloads").isEmpty());
  }

  @Test
  void capabilityRejectionDoesNotReserveButAdmissionKeepsDecision() {
    run(create());
    p.getCapabilities().put("supports_edits", false);
    ObjectNode second = update(2);
    assertEquals("unsupported_capability", code(run(second)));
    p.getCapabilities().put("supports_edits", true);
    ObjectNode fourth = update(4);
    run(fourth);
    run(update(2));
    ObjectNode third = update(3);
    run(third);
    p.getCapabilities().put("supports_edits", false);
    assertEquals("success", code(run(fourth)));
    assertEquals("unsupported_capability", code(run(second)));
  }

  @Test
  void bufferedCapabilityDecisionSurvivesChange() {
    run(create());
    ObjectNode third = update(3);
    run(third);
    p.getCapabilities().put("supports_edits", false);
    run(op("skip", 2));
    assertEquals("success", code(run(third)));
  }

  @Test
  void postAdmissionRejectionConsumesSequence() {
    run(create());
    ObjectNode bad = update(2);
    bad.withObject("comment").put("updated_at", "2026-12-15T08:00:00Z");
    assertEquals("invalid_request", code(run(bad)));
    assertEquals("success", code(run(update(3))));
  }

  @Test
  void moderationIsSilentAndSuppressionSurvivesUnblock() {
    store.transaction(
        s -> {
          Store.section(s, "blocks").put(ORIGIN + "|opaque", true);
          return null;
        });
    assertEquals("success", code(run(create())));
    assertTrue(state("comments").isEmpty());
    store.transaction(
        s -> {
          Store.section(s, "blocks").removeAll();
          return null;
        });
    assertEquals("success", code(run(update(2))));
    assertTrue(state("comments").isEmpty());
    assertEquals("success", code(run(op("skip", 4))));
    assertEquals("success", code(run(op("delete", 6))));
  }

  @Test
  void unknownParentSuppressesStream() {
    ObjectNode c = create();
    c.withObject("comment").put("in_reply_to", "unknown@origin.example");
    assertEquals("reply_target_unknown", code(run(c)));
    assertEquals("success", code(run(update(2))));
    assertTrue(state("comments").isEmpty());
  }

  @Test
  void deletedParentAllowsRepliesAndReplySurvivesDeletion() {
    ObjectNode parent = op("delete", 1).put("comment_id", "parent@origin.example");
    run(parent);
    ObjectNode child = create();
    child.withObject("comment").put("in_reply_to", "parent@origin.example");
    assertEquals("success", code(run(child)));
    run(parent);
    assertTrue(state("comments").has(CID));
  }

  @Test
  void pauseStillAllowsDeleteAndExactFinalRetry() {
    ObjectNode first = create();
    run(first);
    store.transaction(
        s -> {
          peers.peer(s, ORIGIN).put("accepting", false).put("outgoing", false);
          return null;
        });
    assertEquals("success", code(run(first)));
    assertEquals("federation_paused", code(run(update(2))));
    assertEquals("federation_paused", code(run(op("skip", 3))));
    assertEquals("success", code(run(op("delete", 5))));
  }

  @Test
  void outgoingPauseDoesNotPauseIncoming() {
    store.transaction(
        s -> {
          peers.peer(s, ORIGIN).put("outgoing", false);
          return null;
        });
    assertEquals("success", code(run(create())));
  }

  @Test
  void optionalRemovalAndOmission() {
    ObjectNode c = create();
    c.withObject("comment")
        .put("comment_url", "https://origin.example/c")
        .put("upvotes", 3)
        .putArray("images")
        .add(Json.object().put("url", "https://media.example/i").put("mime_type", "image/png"));
    run(c);
    ObjectNode u = update(2);
    u.withObject("comment").putNull("comment_url").putArray("images");
    run(u);
    JsonNode visible = state("comments").path(CID);
    assertFalse(visible.has("comment_url"));
    assertTrue(visible.path("images").isEmpty());
    assertEquals(3, visible.path("upvotes").asInt());
    assertEquals("https://news.example/a?x=1", visible.path("news_url").asText());
  }

  @Test
  void immutableFieldRejectedBeforeAdmission() {
    run(create());
    ObjectNode bad = update(2);
    bad.withObject("comment").put("author_name", "Author");
    assertEquals("invalid_request", code(run(bad)));
    assertEquals("success", code(run(update(2))));
  }

  @Test
  void batchIsolationAndFinalSnapshots() {
    ObjectNode big = create();
    big.withObject("comment").put("content", "x".repeat(20001));
    ObjectNode good = create();
    ObjectNode batch = Json.object().put("protocol_version", OncfProperties.VERSION);
    batch.putArray("operations").add(big).add(good).add(Json.object());
    Outcome result =
        store.transaction(s -> gateway.dispatch(s, ORIGIN, "/oncf/v1/batch", "127.0.0.1", batch));
    assertEquals(200, result.http());
    assertEquals(413, result.body().path("results").get(0).path("http_status").asInt());
    assertEquals(200, result.body().path("results").get(1).path("http_status").asInt());
    assertEquals(400, result.body().path("results").get(2).path("http_status").asInt());
  }

  @Test
  void batchForbiddenTypeRejectsWholeWrapper() {
    ObjectNode batch = Json.object().put("protocol_version", OncfProperties.VERSION);
    batch
        .putArray("operations")
        .add(create())
        .add(Json.object().put("operation", "federation.confirm"));
    assertThrows(
        ProtocolException.class,
        () ->
            store.transaction(
                s -> gateway.dispatch(s, ORIGIN, "/oncf/v1/batch", "127.0.0.1", batch)));
    assertTrue(state("operations").isEmpty());
  }

  @Test
  void sourceIpDenialConsumesNothing() {
    store.transaction(
        s -> {
          peers.peer(s, ORIGIN).putArray("source_ips").add("192.0.2.0/24");
          return null;
        });
    ProtocolException e =
        assertThrows(
            ProtocolException.class,
            () ->
                store.transaction(
                    s ->
                        gateway.dispatch(
                            s, ORIGIN, "/oncf/v1/comments", "198.51.100.1", create())));
    assertEquals("source_ip_not_allowed", e.code);
    assertTrue(state("operations").isEmpty());
    assertTrue(Peers.inCidr("::ffff:192.0.2.2", "192.0.2.0/24"));
    assertTrue(Peers.inCidr("2001:db8::1", "2001:db8::/32"));
  }

  @Test
  void controlMonotonicAndIndependent() {
    ObjectNode resume = control(3, false), pause = control(2, true);
    assertEquals("success", code(store.transaction(s -> processor.control(s, ORIGIN, resume))));
    assertEquals(
        "stale_operation", code(store.transaction(s -> processor.control(s, ORIGIN, pause))));
    assertTrue(state("peers").path(ORIGIN).path("remote_outgoing").asBoolean());
  }

  ObjectNode control(long seq, boolean pause) {
    return Json.object()
        .put("protocol_version", OncfProperties.VERSION)
        .put("operation", pause ? "federation.pause" : "federation.resume")
        .put("operation_id", UUID.randomUUID().toString())
        .put("control_sequence", seq)
        .put("reason", "maintenance")
        .put("timestamp", clock.instant().toString());
  }

  @ParameterizedTest
  @ValueSource(
      strings = {
        "{\"a\":1,\"a\":2}",
        "{\"x\":-1}",
        "{\"x\":1.0}",
        "{\"x\":9007199254740992}",
        "{\"x\":\"\\ud800\"}",
        "{} {}"
      })
  void strictJson(String invalid) {
    assertThrows(
        ProtocolException.class, () -> Json.parse(invalid.getBytes(StandardCharsets.UTF_8)));
  }

  @Test
  void canonicalScalarOrderingAndControlEscapes() {
    JsonNode n =
        Json.parse(
            "{\"\\ud800\\udc00\":1,\"\\ue000\":2,\"x\":\"\\n\\t\"}"
                .getBytes(StandardCharsets.UTF_8));
    assertEquals("{\"x\":\"\\u000a\\u0009\",\"\ue000\":2,\"\ud800\udc00\":1}", Json.canonical(n));
  }

  static Stream<Arguments> fingerprints() throws Exception {
    JsonNode v =
        Json.MAPPER.readTree(
            Files.readString(
                Path.of(System.getProperty("oncf.spec-root", "../.."), "TEST_VECTORS.json")));
    return StreamSupport.stream(v.path("fingerprints").spliterator(), false)
        .map(n -> Arguments.of(n));
  }

  @ParameterizedTest
  @MethodSource("fingerprints")
  void officialFingerprints(JsonNode fixture) {
    for (JsonNode body : fixture.path("bodies_utf8")) {
      JsonNode n = Json.parse(body.asText().getBytes(StandardCharsets.UTF_8));
      assertEquals(fixture.path("canonical_utf8").asText(), Json.canonical(n));
      assertEquals(fixture.path("sha256").asText(), Json.fingerprint(n));
    }
  }

  static Stream<Arguments> signedVectors() throws Exception {
    JsonNode v =
        Json.MAPPER.readTree(
            Files.readString(
                Path.of(System.getProperty("oncf.spec-root", "../.."), "TEST_VECTORS.json")));
    List<Arguments> entries = new ArrayList<>();
    entries.add(Arguments.of(v, v.path("request"), v.path("response")));
    for (JsonNode pair : v.path("federation_exchanges"))
      entries.add(Arguments.of(v, pair.path("request"), pair.path("response")));
    return entries.stream();
  }

  @ParameterizedTest
  @MethodSource("signedVectors")
  void officialSignatures(JsonNode root, JsonNode request, JsonNode response) {
    for (JsonNode msg : List.of(request, response)) {
      JsonNode h = msg.path("headers");
      String domain = h.path("ONCF-Domain").asText();
      String pub = "";
      for (JsonNode k : root.path("keys"))
        if (k.path("domain").asText().equals(domain)) pub = k.path("public_key").asText();
      assertFalse(pub.isEmpty());
      String canonical = msg.path("canonical_utf8").asText();
      assertEquals(
          h.path("ONCF-Content-Hash").asText(),
          Json.hash(msg.path("body_utf8").asText().getBytes(StandardCharsets.UTF_8)));
      assertTrue(
          Crypto.verify(Crypto.publicKey(pub), canonical, h.path("ONCF-Signature").asText()));
      assertFalse(
          Crypto.verify(Crypto.publicKey(pub), canonical + "x", h.path("ONCF-Signature").asText()));
      String expected =
          msg == request
              ? Crypto.request(
                  OncfProperties.VERSION,
                  request.path("method").asText(),
                  request.path("path").asText(),
                  domain,
                  request.path("receiver_domain").asText(),
                  h.path("ONCF-Key-Id").asText(),
                  h.path("ONCF-Timestamp").asText(),
                  h.path("ONCF-Nonce").asText(),
                  h.path("ONCF-Content-Hash").asText(),
                  h.path("ONCF-Request-Id").asText())
              : "";
      if (msg == response)
        expected =
            Crypto.response(
                OncfProperties.VERSION,
                response.path("http_status").asInt(),
                request.path("method").asText(),
                request.path("path").asText(),
                domain,
                request.path("headers").path("ONCF-Domain").asText(),
                h.path("ONCF-Key-Id").asText(),
                h.path("ONCF-Timestamp").asText(),
                h.path("ONCF-Request-Id").asText(),
                h.path("ONCF-Content-Hash").asText());
      assertEquals(canonical, expected);
    }
  }

  MockHttpServletRequestBuilder signed(String path, JsonNode body, String nonce) {
    byte[] raw = Json.bytes(body);
    String id = UUID.randomUUID().toString(),
        ts = clock.instant().toString(),
        hash = Json.hash(raw);
    String sig =
        Crypto.sign(
            originKey.getPrivate(),
            Crypto.request(
                OncfProperties.VERSION,
                "POST",
                path,
                ORIGIN,
                p.getDomain(),
                "test",
                ts,
                nonce,
                hash,
                id));
    return post(path)
        .contentType("application/json")
        .content(raw)
        .header("ONCF-Domain", ORIGIN)
        .header("ONCF-Key-Id", "test")
        .header("ONCF-Request-Id", id)
        .header("ONCF-Timestamp", ts)
        .header("ONCF-Nonce", nonce)
        .header("ONCF-Content-Hash", hash)
        .header("ONCF-Signature", sig);
  }

  String nonce() {
    return Crypto.B64.encodeToString(UUID.randomUUID().toString().getBytes(StandardCharsets.UTF_8));
  }

  @Test
  void signedHttpAndReplayProtection() throws Exception {
    String nonce = nonce();
    MvcResult r = mvc.perform(signed("/oncf/v1/comments", create(), nonce)).andReturn();
    assertEquals(200, r.getResponse().getStatus());
    String canonical =
        Crypto.response(
            OncfProperties.VERSION,
            200,
            "POST",
            "/oncf/v1/comments",
            p.getDomain(),
            ORIGIN,
            p.getKeyId(),
            r.getResponse().getHeader("ONCF-Timestamp"),
            r.getResponse().getHeader("ONCF-Request-Id"),
            Json.hash(r.getResponse().getContentAsByteArray()));
    assertTrue(
        Crypto.verify(identity.publicKey, canonical, r.getResponse().getHeader("ONCF-Signature")));
    MvcResult replay = mvc.perform(signed("/oncf/v1/comments", create(), nonce)).andReturn();
    assertEquals(401, replay.getResponse().getStatus());
    assertTrue(replay.getResponse().getContentAsString().contains("replay_detected"));
  }

  @Test
  void healthWithoutAuthorization() throws Exception {
    store.transaction(
        s -> {
          peers.revoke(s, ORIGIN);
          return null;
        });
    ObjectNode b =
        Json.object()
            .put("protocol_version", OncfProperties.VERSION)
            .put("requesting_domain", ORIGIN);
    MvcResult result = mvc.perform(signed("/oncf/v1/health", b, nonce())).andReturn();
    assertEquals(200, result.getResponse().getStatus());
    JsonNode h = Json.parse(result.getResponse().getContentAsByteArray());
    assertFalse(h.path("authorized").asBoolean());
    assertTrue(h.path("relationship_id").isNull());
    Peers.LINKS.forEach(c -> assertFalse(h.path("capabilities").path(c).asBoolean()));
  }

  @Test
  void malformedRequestStillHasValidErrorSignature() throws Exception {
    MvcResult result =
        mvc.perform(post("/oncf/v1/comments").contentType("application/json").content("{"))
            .andReturn();
    assertEquals(400, result.getResponse().getStatus());
    assertEquals("invalid", result.getResponse().getHeader("ONCF-Request-Id"));
    String canonical =
        Crypto.response(
            OncfProperties.VERSION,
            400,
            "POST",
            "/oncf/v1/comments",
            p.getDomain(),
            "unknown",
            p.getKeyId(),
            result.getResponse().getHeader("ONCF-Timestamp"),
            "invalid",
            Json.hash(result.getResponse().getContentAsByteArray()));
    assertTrue(
        Crypto.verify(
            identity.publicKey, canonical, result.getResponse().getHeader("ONCF-Signature")));
  }

  @Test
  void duplicateHeaderRejected() throws Exception {
    MvcResult result =
        mvc.perform(signed("/oncf/v1/comments", create(), nonce()).header("ONCF-Domain", ORIGIN))
            .andReturn();
    assertEquals(401, result.getResponse().getStatus());
  }

  @Test
  void signedRateLimit() throws Exception {
    p.setRequestsPerMinute(0);
    MvcResult r = mvc.perform(signed("/oncf/v1/comments", create(), nonce())).andReturn();
    assertEquals(429, r.getResponse().getStatus());
    assertEquals(
        Json.parse(r.getResponse().getContentAsByteArray()).path("retry_after").asText(),
        r.getResponse().getHeader("Retry-After"));
  }

  @Test
  void adminRequiresToken() throws Exception {
    assertEquals(403, mvc.perform(get("/admin/oncf/peers")).andReturn().getResponse().getStatus());
    assertEquals(
        200,
        mvc.perform(get("/admin/oncf/peers").header("Authorization", "Bearer test-secret"))
            .andReturn()
            .getResponse()
            .getStatus());
  }

  @ParameterizedTest
  @ValueSource(
      strings = {
        "127.0.0.1",
        "10.1.1.1",
        "169.254.169.254",
        "100.64.1.1",
        "::1",
        "fc00::1",
        "fe80::1",
        "2001:db8::1"
      })
  void ssrf(String address) throws Exception {
    assertFalse(PublicHttp.publicAddress(java.net.InetAddress.getByName(address)));
  }

  @Test
  void storageRoundTripSurvivesNewProcessor() {
    ObjectNode c = create();
    run(c);
    OperationProcessor restarted = new OperationProcessor(store, peers, p, clock);
    assertEquals("success", code(store.transaction(s -> restarted.process(s, ORIGIN, c))));
    assertTrue(state("comments").has(CID));
  }

  ObjectNode adminOp(String type) {
    return Json.object()
        .put("protocol_version", OncfProperties.VERSION)
        .put("operation", type)
        .put("operation_id", UUID.randomUUID().toString())
        .put("requesting_domain", ORIGIN)
        .put("target_domain", p.getDomain());
  }

  Outcome negotiate(JsonNode op) {
    return store.transaction(s -> negotiations.handle(s, ORIGIN, op));
  }

  void unauthorize() {
    store.transaction(
        s -> {
          peers.peer(s, ORIGIN).put("authorized", false).put("outgoing", false);
          return null;
        });
  }

  static Stream<Arguments> scenarios() throws Exception {
    JsonNode v =
        Json.MAPPER.readTree(
            Files.readString(
                Path.of(
                    System.getProperty("oncf.spec-root", "../.."), "FEDERATION_SCENARIOS.json")));
    return StreamSupport.stream(v.path("cases").spliterator(), false)
        .map(n -> Arguments.of(n.path("name").asText(), n));
  }

  @ParameterizedTest(name = "{0}")
  @MethodSource("scenarios")
  void officialStateScenarios(String name, JsonNode scenario) {
    unauthorize();
    ObjectNode request = adminOp("federation.request");
    String ref = request.path("operation_id").asText();
    assertEquals(202, negotiate(request).http());
    ObjectNode lastConfirm = null;
    for (int i = 0; i < scenario.path("events").size(); i++) {
      String event = scenario.path("events").get(i).asText();
      Outcome response;
      switch (event) {
        case "manual_accept" -> {
          store.transaction(
              s -> {
                negotiations.decide(s, ORIGIN, ref, true, AGREEMENT);
                return null;
              });
          response = negotiate(request);
        }
        case "manual_reject" -> {
          store.transaction(
              s -> {
                negotiations.decide(s, ORIGIN, ref, false, "");
                return null;
              });
          response = negotiate(request);
        }
        case "deadline" -> {
          clock.advance(Duration.ofDays(30));
          response = negotiate(request);
        }
        case "poll" -> response = negotiate(request);
        case "revoke_local" -> {
          store.transaction(
              s -> {
                peers.revoke(s, ORIGIN);
                return null;
              });
          response = null;
        }
        case "retry_confirm" -> response = negotiate(lastConfirm);
        case "confirm", "confirm_wrong_agreement", "confirm_at_deadline" -> {
          if (event.endsWith("at_deadline")) clock.advance(Duration.ofDays(30));
          lastConfirm =
              adminOp("federation.confirm")
                  .put("request_operation_id", ref)
                  .put(
                      "agreement_id",
                      event.equals("confirm_wrong_agreement")
                          ? UUID.randomUUID().toString()
                          : AGREEMENT);
          response = negotiate(lastConfirm);
        }
        case "cancel", "cancel_at_deadline" -> {
          if (event.endsWith("at_deadline")) clock.advance(Duration.ofDays(30));
          response = negotiate(adminOp("federation.cancel").put("request_operation_id", ref));
        }
        default -> throw new AssertionError(event);
      }
      if (response != null) {
        assertEquals(scenario.path("codes").get(i).asText(), code(response), event);
        assertEquals(scenario.path("http").get(i).asInt(), response.http(), event);
      }
      assertEquals(
          scenario.path("states").get(i).asText(),
          state("negotiations").path(ORIGIN + "|" + ref).path("state").asText(),
          event);
      assertEquals(
          scenario.path("grants").get(i).asBoolean(),
          state("peers").path(ORIGIN).path("authorized").asBoolean(),
          event);
    }
  }

  @Test
  void featureDisabledOnlyBlocksNewRequests() {
    unauthorize();
    ObjectNode request = adminOp("federation.request");
    negotiate(request);
    p.setAutomaticFederation(false);
    assertEquals(202, negotiate(request).http());
    assertEquals("federation_requests_disabled", code(negotiate(adminOp("federation.request"))));
    assertEquals(
        "federation_cancelled",
        code(
            negotiate(
                adminOp("federation.cancel")
                    .put("request_operation_id", request.path("operation_id").asText()))));
  }

  @Test
  void crossedRequestsConflictAndChangedContactsConflict() {
    unauthorize();
    ObjectNode request = adminOp("federation.request");
    request.putArray("contact_emails").add("admin@origin.example");
    negotiate(request);
    assertEquals("federation_request_conflict", code(negotiate(adminOp("federation.request"))));
    request.putArray("contact_emails").add("other@origin.example");
    assertEquals("duplicate_operation_conflict", code(negotiate(request)));
    assertFalse(state("operations").toString().contains("admin@origin.example"));
  }

  @Test
  void batchReportsOutcomesAfterGapClosure() {
    run(create());
    ObjectNode batch = Json.object().put("protocol_version", OncfProperties.VERSION);
    batch.putArray("operations").add(update(3)).add(update(2));
    Outcome out =
        store.transaction(s -> gateway.dispatch(s, ORIGIN, "/oncf/v1/batch", "127.0.0.1", batch));
    assertEquals(200, out.body().path("results").get(0).path("http_status").asInt());
  }

  @Test
  void manualReplacementKeepsUnreservedSequence() throws Exception {
    String id = UUID.randomUUID().toString();
    store.transaction(
        s -> {
          ObjectNode item =
              Store.entry(s, "outbox", ORIGIN + "|" + id)
                  .put("domain", ORIGIN)
                  .put("state", "failed")
                  .put("sequence", 1)
                  .put("comment_id", "x@receiver.example");
          item.set("result", Outcome.error(413, "payload_too_large", id).record());
          return null;
        });
    ObjectNode input = Json.object().put("pre_admission_rejection", true);
    ObjectNode operation = create().put("comment_id", "x@receiver.example");
    operation.remove("sequence");
    operation
        .withObject("comment")
        .put("id", "x@receiver.example")
        .put("original_domain", "receiver.example");
    input.set("operation", operation);
    MvcResult result =
        mvc.perform(
                post("/admin/oncf/outbox/" + ORIGIN + "/" + id + "/replace")
                    .header("Authorization", "Bearer test-secret")
                    .contentType("application/json")
                    .content(Json.bytes(input)))
            .andReturn();
    assertEquals(200, result.getResponse().getStatus());
    String newId =
        Json.parse(result.getResponse().getContentAsByteArray()).path("operation_id").asText();
    assertNotEquals(id, newId);
    assertEquals(
        1, state("outbox").path(ORIGIN + "|" + newId).path("body").path("sequence").asInt());
    assertEquals("replaced", state("outbox").path(ORIGIN + "|" + id).path("state").asText());
  }

  @Test
  void concurrentSequenceClaimsHaveOneOwner() throws Exception {
    run(create());
    try (var executor = java.util.concurrent.Executors.newFixedThreadPool(4)) {
      List<java.util.concurrent.Future<Outcome>> results = new ArrayList<>();
      for (int i = 0; i < 8; i++) results.add(executor.submit(() -> run(update(2))));
      int successes = 0;
      for (var result : results) if (code(result.get()).equals("success")) successes++;
      assertEquals(1, successes);
    }
  }

  @Test
  void sharedOperationIdScope() {
    ObjectNode c = create();
    run(c);
    ObjectNode control = control(1, true).put("operation_id", c.path("operation_id").asText());
    assertEquals(
        "duplicate_operation_conflict",
        code(store.transaction(s -> processor.control(s, ORIGIN, control))));
  }
}
