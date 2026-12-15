package org.oncf;

import static org.junit.jupiter.api.Assertions.*;
import static org.mockito.Mockito.*;

import com.fasterxml.jackson.databind.*;
import com.fasterxml.jackson.databind.node.*;
import java.time.*;
import java.util.*;
import org.junit.jupiter.api.*;
import org.mockito.ArgumentCaptor;
import org.springframework.jdbc.core.JdbcTemplate;
import org.springframework.jdbc.datasource.*;

class OutboxTest {
  Store store;
  Peers peers;
  Outbox outbox;
  FederationClient client;
  Discovery discovery;
  OncfProperties p;
  MutableClock clock;
  static final String REMOTE = "remote.example",
      CID = "c@sender.example",
      REL = "550e8400-e29b-41d4-a716-446655440070",
      AGR = "550e8400-e29b-41d4-a716-446655440071";

  @BeforeEach
  void setup() {
    var ds =
        new DriverManagerDataSource(
            "jdbc:h2:mem:" + UUID.randomUUID() + ";DB_CLOSE_DELAY=-1", "sa", "");
    var jdbc = new JdbcTemplate(ds);
    jdbc.execute("CREATE TABLE oncf_state(id INTEGER PRIMARY KEY,document CLOB NOT NULL)");
    jdbc.update("INSERT INTO oncf_state VALUES(1,'{}')");
    store = new Store(jdbc, new DataSourceTransactionManager(ds));
    clock = new MutableClock();
    p = new OncfProperties();
    p.setDomain("sender.example");
    peers = new Peers(store, p, clock);
    client = mock(FederationClient.class);
    discovery = mock(Discovery.class);
    outbox = new Outbox(store, peers, client, discovery, p, clock);
    store.transaction(
        s -> {
          ObjectNode rules = Json.object().put("agreement_id", AGR);
          ObjectNode links = rules.putObject("links");
          Peers.LINKS.forEach(c -> links.put(c, false));
          peers.rules(s, REMOTE, rules);
          peers.activate(s, REMOTE, REL, AGR, true);
          return null;
        });
    when(client.send(eq(REMOTE), eq("health"), any()))
        .thenReturn(
            new Outcome(
                200,
                Json.object()
                    .put("protocol_version", OncfProperties.VERSION)
                    .put("authenticated", true)
                    .put("authorized", true)
                    .put("responding_domain", REMOTE)
                    .put("requesting_domain", p.getDomain())
                    .put("relationship_id", REL)
                    .put("agreement_id", AGR)
                    .put("accepting_operations", true)
                    .put("federation_status", "paused")
                    .set("capabilities", Json.MAPPER.valueToTree(p.getCapabilities()))));
    when(client.send(eq(REMOTE), eq("federation"), any()))
        .thenAnswer(
            a ->
                Outcome.of(
                    200,
                    "accepted",
                    "success",
                    ((JsonNode) a.getArgument(2)).path("operation_id").asText()));
  }

  ObjectNode body(String type) {
    return Json.object()
        .put("protocol_version", OncfProperties.VERSION)
        .put("operation", type)
        .put("operation_id", UUID.randomUUID().toString())
        .put("comment_id", CID);
  }

  String queue(ObjectNode b, String endpoint) {
    return store.transaction(s -> outbox.enqueue(s, REMOTE, b, endpoint));
  }

  JsonNode item(String id) {
    return store.transaction(s -> Store.section(s, "outbox").path(REMOTE + "|" + id).deepCopy());
  }

  @Test
  void firstTransmissionAssignsSequenceAndDropsFinalPayload() {
    ObjectNode b = body("create");
    String id = queue(b, "federation");
    assertFalse(item(id).path("body").has("sequence"));
    outbox.work();
    ArgumentCaptor<JsonNode> sent = ArgumentCaptor.forClass(JsonNode.class);
    verify(client).send(eq(REMOTE), eq("federation"), sent.capture());
    assertEquals(1, sent.getValue().path("sequence").asInt());
    assertEquals(id, sent.getValue().path("operation_id").asText());
    assertEquals("complete", item(id).path("state").asText());
    assertFalse(item(id).has("body"));
  }

  @Test
  void localPauseLeavesUnsentChangesUnsequenced() {
    store.transaction(
        s -> {
          peers.peer(s, REMOTE).put("outgoing", false);
          return null;
        });
    String id = queue(body("create"), "federation");
    outbox.work();
    assertFalse(item(id).path("body").has("sequence"));
    verify(client, never()).send(eq(REMOTE), eq("federation"), any());
  }

  @Test
  void remoteOutgoingPauseDoesNotStopOurSending() {
    String id = queue(body("create"), "federation");
    outbox.work();
    assertEquals("complete", item(id).path("state").asText());
  }

  @Test
  void lostResponseRetainsExactIdentity() {
    when(client.send(eq(REMOTE), eq("federation"), any()))
        .thenThrow(new ProtocolException(503, "service_unavailable"));
    String id = queue(body("create"), "federation");
    outbox.work();
    JsonNode original = item(id).path("body");
    clock.advance(Duration.ofSeconds(120));
    outbox.work();
    ArgumentCaptor<JsonNode> sent = ArgumentCaptor.forClass(JsonNode.class);
    verify(client, times(2)).send(eq(REMOTE), eq("federation"), sent.capture());
    assertEquals(Json.canonical(original), Json.canonical(sent.getAllValues().get(0)));
    assertEquals(Json.canonical(original), Json.canonical(sent.getAllValues().get(1)));
  }

  @Test
  void gapStopsNewTransmissionsAndSevenDaysRequireRecovery() {
    when(client.send(eq(REMOTE), eq("federation"), any()))
        .thenAnswer(
            a -> {
              Outcome o =
                  Outcome.of(
                      202,
                      "pending",
                      "sequence_gap",
                      ((JsonNode) a.getArgument(2)).path("operation_id").asText());
              o.body().put("retry_after", 60);
              return o;
            });
    String id = queue(body("create"), "federation");
    outbox.work();
    String next = queue(body("update").put("update_type", "content"), "updates");
    outbox.work();
    verify(client, never()).send(eq(REMOTE), eq("updates"), any());
    assertFalse(item(next).path("body").has("sequence"));
    clock.advance(Duration.ofDays(7).plusSeconds(1));
    outbox.work();
    assertEquals("recovery_required", item(id).path("state").asText());
    assertTrue(item(id).has("body"));
  }

  @Test
  void deletionIsEligibleDuringBothPauses() {
    store.transaction(
        s -> {
          peers.peer(s, REMOTE).put("outgoing", false);
          return null;
        });
    when(client.send(eq(REMOTE), eq("deletions"), any()))
        .thenAnswer(
            a ->
                Outcome.of(
                    200,
                    "processed",
                    "success",
                    ((JsonNode) a.getArgument(2)).path("operation_id").asText()));
    String id = queue(body("delete"), "deletions");
    outbox.work();
    assertEquals("complete", item(id).path("state").asText());
  }

  @Test
  void mismatchedHealthNeverReauthorizes() {
    store.transaction(
        s -> {
          peers.peer(s, REMOTE).put("relationship_id", UUID.randomUUID().toString());
          return null;
        });
    String id = queue(body("create"), "federation");
    outbox.work();
    assertFalse(item(id).path("body").has("sequence"));
    verify(client, never()).send(eq(REMOTE), eq("federation"), any());
  }

  @Test
  void unsignedTransportFailuresNeverBecomeFinal() {
    when(client.send(eq(REMOTE), eq("federation"), any()))
        .thenThrow(new ProtocolException(401, "invalid_signature"));
    String id = queue(body("create"), "federation");
    outbox.work();
    assertEquals("queued", item(id).path("state").asText());
    assertTrue(item(id).has("body"));
    assertFalse(item(id).has("result"));
  }
}
