package org.oncf;

import com.fasterxml.jackson.databind.*;
import com.fasterxml.jackson.databind.node.*;
import java.time.*;
import java.util.*;
import java.util.concurrent.atomic.AtomicBoolean;
import org.springframework.scheduling.annotation.Scheduled;
import org.springframework.stereotype.Component;

@Component
public class Outbox {
  private final Store store;
  private final Peers peers;
  private final FederationClient client;
  private final Discovery discovery;
  private final OncfProperties p;
  private final Clock clock;
  private final AtomicBoolean running = new AtomicBoolean();

  public Outbox(
      Store s, Peers peers, FederationClient c, Discovery d, OncfProperties p, Clock clock) {
    store = s;
    this.peers = peers;
    client = c;
    discovery = d;
    this.p = p;
    this.clock = clock;
  }

  public String enqueue(ObjectNode s, String domain, ObjectNode body, String endpoint) {
    String id = Json.uuid(body, "operation_id");
    String key = domain + "|" + id;
    if (Store.section(s, "outbox").has(key))
      throw new ProtocolException(409, "duplicate_operation_conflict");
    ObjectNode item =
        Json.object()
            .put("domain", domain)
            .put("endpoint", endpoint)
            .put("created_at", clock.instant().toString())
            .put("next_at", 0)
            .put("attempts", 0)
            .put("state", "queued");
    item.set("body", body.deepCopy());
    Store.section(s, "outbox").set(key, item);
    return id;
  }

  @Scheduled(fixedDelayString = "${oncf.worker-delay:5000}")
  public void work() {
    if (!running.compareAndSet(false, true)) return;
    try {
      List<String> keys =
          store.transaction(
              s -> {
                List<String> k = new ArrayList<>();
                Store.section(s, "outbox")
                    .fields()
                    .forEachRemaining(
                        e -> {
                          JsonNode i = e.getValue();
                          if (Set.of("queued", "pending").contains(i.path("state").asText())
                              && i.path("next_at").asLong() <= clock.instant().getEpochSecond())
                            k.add(e.getKey());
                        });
                return k;
              });
      for (String key : keys) attempt(key);
    } finally {
      running.set(false);
    }
  }

  private void attempt(String key) {
    ObjectNode item =
        store.transaction(
            s -> {
              JsonNode v = Store.section(s, "outbox").get(key);
              return v == null ? null : (ObjectNode) v.deepCopy();
            });
    if (item == null) return;
    String domain = item.path("domain").asText(), endpoint = item.path("endpoint").asText();
    boolean ordinary = !endpoint.equals("federation_requests") && !endpoint.equals("control");
    try {
      JsonNode health = null;
      if (ordinary) {
        health = health(domain);
        JsonNode h = health;
        String type = item.path("body").path("operation").asText();
        boolean allowed =
            store.transaction(
                s -> {
                  ObjectNode peer = peers.peer(s, domain);
                  boolean match = matches(peer, h);
                  if (!match) return false;
                  return peers.authorized(peer)
                      && (type.equals("delete")
                          || (peer.path("outgoing").asBoolean()
                              && h.path("accepting_operations").asBoolean()));
                });
        if (!allowed) {
          defer(key, "federation_paused", 60);
          return;
        }
      }
      if (ordinary
          && !item.path("body").has("sequence")
          && !Set.of("skip", "delete").contains(item.path("body").path("operation").asText())) {
        String comment = item.path("body").path("comment_id").asText();
        boolean unresolved =
            store.transaction(
                s -> {
                  for (var it = Store.section(s, "outbox").fields(); it.hasNext(); ) {
                    var entry = it.next();
                    JsonNode other = entry.getValue();
                    if (!entry.getKey().equals(key)
                        && other.path("domain").asText().equals(domain)
                        && other.path("body").path("comment_id").asText().equals(comment)
                        && other.has("first_sent")
                        && Set.of("pending", "recovery_required", "queued")
                            .contains(other.path("state").asText())) return true;
                  }
                  return false;
                });
        if (unresolved) {
          defer(key, "sequence_gap", 60);
          return;
        }
      }
      if (ordinary && !item.path("body").has("sequence")) {
        String type = item.path("body").path("operation").asText();
        if (type.equals("update")) {
          String cap =
              item.path("body").path("update_type").asText().equals("votes")
                  ? "supports_vote_updates"
                  : "supports_edits";
          if (!health.path("capabilities").path(cap).asBoolean()) {
            defer(key, "unsupported_capability", 900);
            return;
          }
        }
      }
      item =
          store.transaction(
              s -> {
                ObjectNode current = (ObjectNode) Store.section(s, "outbox").get(key);
                if (current == null
                    || !Set.of("queued", "pending").contains(current.path("state").asText()))
                  return null;
                if (!endpoint.equals("federation_requests")
                    && current.has("first_sent")
                    && Instant.parse(current.path("first_sent").asText())
                            .plus(Duration.ofDays(7))
                            .compareTo(clock.instant())
                        <= 0
                    && !current.path("explicit_recovery").asBoolean()) {
                  current.put("state", "recovery_required");
                  return null;
                }
                ObjectNode b = (ObjectNode) current.path("body");
                if (ordinary && !b.has("sequence")) {
                  String stream = domain + "|" + b.path("comment_id").asText();
                  ObjectNode seqs = Store.section(s, "outbound_sequences");
                  long next = seqs.path(stream).asLong() + 1;
                  if (b.path("operation").asText().equals("create") && next != 1)
                    throw ProtocolException.invalid();
                  if (Set.of("update", "skip").contains(b.path("operation").asText()) && next == 1)
                    throw new ProtocolException(409, "recovery_requires_create");
                  b.put("sequence", next);
                  seqs.put(stream, next);
                }
                if (ordinary) {
                  current.put("comment_id", b.path("comment_id").asText());
                  current.put("sequence", b.path("sequence").asLong());
                }
                if (!current.has("first_sent"))
                  current.put("first_sent", clock.instant().toString());
                current.put("attempts", current.path("attempts").asInt() + 1);
                return current.deepCopy();
              });
      if (item == null) return;
      Outcome response = client.send(domain, endpoint, item.path("body"));
      ObjectNode sent = item;
      store.transaction(
          s -> {
            ObjectNode current = (ObjectNode) Store.section(s, "outbox").get(key);
            if (current == null) return null;
            JsonNode b = response.body();
            String code = b.path("code").asText();
            if (response.http() == 202) {
              current
                  .put("state", "pending")
                  .put(
                      "next_at",
                      clock
                          .instant()
                          .plusSeconds(Json.positive(b, "retry_after"))
                          .getEpochSecond());
            } else if (response.http() >= 500
                || response.http() == 429
                || response.http() == 401
                || response.http() == 403) {
              current
                  .put("state", "pending")
                  .put(
                      "next_at",
                      clock
                          .instant()
                          .plusSeconds(
                              response.http() == 429
                                  ? Json.positive(b, "retry_after")
                                  : backoff(current))
                          .getEpochSecond());
            } else {
              current.put("state", response.http() < 300 ? "complete" : "failed");
              current.remove("body");
            }
            current.set("result", response.record());
            if (endpoint.equals("federation_requests"))
              administrativeResult(s, domain, sent.path("body"), response);
            if (ordinary
                && response.http() == 200
                && Set.of("success", "comment_deleted").contains(code)
                && sent.path("body").path("operation").asText().equals("delete"))
              finalizeCovered(s, domain, sent.path("body"), true);
            if (ordinary
                && response.http() == 200
                && code.equals("success")
                && sent.path("body").path("operation").asText().equals("skip"))
              finalizeCovered(s, domain, sent.path("body"), false);
            return null;
          });
    } catch (Exception e) {
      defer(
          key,
          e instanceof ProtocolException pe ? pe.code : "service_unavailable",
          item == null ? 60 : backoff(item));
    }
  }

  private void finalizeCovered(ObjectNode s, String domain, JsonNode sent, boolean deletion) {
    for (JsonNode v : Store.section(s, "outbox")) {
      ObjectNode i = (ObjectNode) v;
      JsonNode b = i.path("body");
      if (i.path("domain").asText().equals(domain)
          && b.path("comment_id").asText().equals(sent.path("comment_id").asText())
          && (deletion
              || b.path("sequence").asLong(Long.MAX_VALUE) < sent.path("sequence").asLong())) {
        i.remove("body");
        i.put("state", "superseded");
      }
    }
  }

  private long backoff(JsonNode item) {
    return Math.min(3600, 60L << Math.min(6, item.path("attempts").asInt()));
  }

  private void defer(String key, String code, long delay) {
    store.transaction(
        s -> {
          ObjectNode i = (ObjectNode) Store.section(s, "outbox").get(key);
          if (i != null)
            i.put("last_error", code)
                .put("next_at", clock.instant().plusSeconds(delay).getEpochSecond());
          return null;
        });
  }

  public JsonNode health(String domain) {
    ObjectNode b =
        Json.object()
            .put("protocol_version", OncfProperties.VERSION)
            .put("requesting_domain", p.getDomain());
    Outcome out = client.send(domain, "health", b);
    if (out.http() != 200
        || !out.body().path("authenticated").asBoolean()
        || !out.body().path("requesting_domain").asText().equals(p.getDomain())
        || !out.body().path("responding_domain").asText().equals(domain))
      throw new ProtocolException(503, "service_unavailable");
    return out.body();
  }

  public boolean matches(JsonNode peer, JsonNode health) {
    return health.path("authorized").asBoolean()
        && peer.path("relationship_id").asText().equals(health.path("relationship_id").asText())
        && peer.path("agreement_id").asText().equals(health.path("agreement_id").asText());
  }

  private void administrativeResult(
      ObjectNode s, String domain, JsonNode request, Outcome response) {
    ObjectNode intents = Store.section(s, "outgoing_intents");
    ObjectNode intent = (ObjectNode) intents.get(domain);
    if (intent == null) return;
    String ref =
        request.path("operation").asText().equals("federation.request")
            ? request.path("operation_id").asText()
            : request.path("request_operation_id").asText();
    if (!intent.path("request_id").asText().equals(ref)) return;
    ObjectNode b = response.body();
    if (b.has("requesting_domain")
        && (!p.getDomain().equals(b.path("requesting_domain").asText())
            || !domain.equals(b.path("responding_domain").asText())))
      throw ProtocolException.invalid();
    if (response.http() == 202) {
      for (String field : List.of("request_state", "agreement_id", "approved_at", "expires_at"))
        if (b.has(field)) intent.set(field, b.get(field));
    } else if (response.http() == 200) {
      String state = b.path("request_state").asText();
      intent.put("request_state", state);
      if (state.equals("confirmed")) {
        ObjectNode peer = peers.peer(s, domain);
        if (peer.path("authorized").asBoolean()
            && peer.path("relationship_id").asText().equals(ref)
            && peer.path("agreement_id").asText().equals(b.path("agreement_id").asText())
            && Store.section(s, "rules").path(domain).path("valid").asBoolean()) {
          peer.remove("prepared_until");
          peer.put("confirmation_verified", true);
        }
      } else if (Set.of("rejected", "expired", "cancelled").contains(state)) {
        ObjectNode peer = peers.peer(s, domain);
        if (peer.path("relationship_id").asText().equals(ref) && peer.has("prepared_until"))
          peer.put("authorized", false).put("outgoing", false);
        intents.remove(domain);
      }
    }
  }
}
